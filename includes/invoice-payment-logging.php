<?php
if (!defined('ABSPATH')) exit;

/** Only log controlled summaries, never submitted card data or raw gateway responses. */
function rumble_invoice_log_payment_problem(int $invoice_id, string $message, int $payment_id = 0): void {
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $summary = 'Payment problem for invoice #' . $invoice_id . ($payment_id ? ' (payment order #' . $payment_id . ')' : '') . ': ' . $message;
  rumble_invoice_add_system_note($invoice_id, $summary);
  $order = $order_id ? wc_get_order($order_id) : false;
  if ($order instanceof WC_Order) {
    rumble_accept_append_private_note($order, '[' . current_time('mysql') . '] ' . $summary);
    $order->save();
    $order->add_order_note($summary, false, true);
  }
  rumble_log_event('invoice_payment_problem', $summary, [
    'allow_system' => true, 'object_type' => 'order', 'object_id' => $order_id,
    'details' => ['invoice_id' => $invoice_id, 'payment_order_id' => $payment_id],
  ]);
}

function rumble_invoice_payment_failure(int $payment_id, string $reason): void {
  static $recorded = [];
  if (isset($recorded[$payment_id])) return;
  $payment = wc_get_order($payment_id);
  if (!$payment instanceof WC_Order || $payment->is_paid()) return;
  $invoice_id = absint($payment->get_meta('_rumble_invoice_payment_for'));
  // Staff requests already report their final result through the staff payment handler.
  if (!$invoice_id || $payment->get_meta('_rumble_invoice_staff_request')) return;
  $recorded[$payment_id] = true;
  rumble_invoice_log_payment_problem($invoice_id, $reason, $payment_id);
}

add_action('woocommerce_order_status_failed', function($payment_id){
  rumble_invoice_payment_failure((int) $payment_id, 'Payment failed. WooCommerce marked the payment attempt Failed.');
}, 30);
add_action('wc_gateway_authnet_process_payment_error', function($error, $payment){
  if ($payment instanceof WC_Order) rumble_invoice_payment_failure($payment->get_id(), 'Authorize.Net could not complete the payment. Check the gateway transaction before retrying.');
}, 30, 2);

// Observe validated order-pay requests before WooCommerce processes them. This also
// catches rejected terms/expired sessions, which do not change the order status.
add_action('wp', function(){
  if (!isset($_POST['woocommerce_pay'], $_GET['key']) || !is_wc_endpoint_url('order-pay')) return;
  $payment_id = absint(get_query_var('order-pay'));
  $payment = wc_get_order($payment_id);
  $key = sanitize_text_field(wp_unslash($_GET['key']));
  if (!$payment instanceof WC_Order || !$payment->get_meta('_rumble_invoice_payment_for') || !$payment->needs_payment() || !hash_equals($payment->get_order_key(), $key)) return;
  $nonce = sanitize_text_field(wp_unslash($_POST['woocommerce-pay-nonce'] ?? $_POST['_wpnonce'] ?? ''));
  $valid_nonce = wp_verify_nonce($nonce, 'woocommerce-pay');
  add_action('shutdown', function() use ($payment_id, $valid_nonce){
    $payment = wc_get_order($payment_id);
    if (!$payment instanceof WC_Order || $payment->is_paid()) return;
    if (!$valid_nonce) $reason = 'Payment was not submitted: the payment session expired or could not be verified. Reload the payment page.';
    elseif (wc_notice_count('error')) $reason = 'Payment was not completed: checkout reported a validation or payment error. Review the checkout message before retrying.';
    elseif ($payment->has_status('on-hold')) $reason = 'Payment is awaiting confirmation or review; it is not confirmed as paid. Check the gateway before retrying.';
    else $reason = 'Payment submission ended without confirmation. Check the gateway before retrying.';
    rumble_invoice_payment_failure($payment_id, $reason);
  }, 5);
}, 19);

add_action('wp_enqueue_scripts', function(){
  if (!is_wc_endpoint_url('order-pay')) return;
  $payment_id = absint(get_query_var('order-pay'));
  $payment = wc_get_order($payment_id);
  $key = sanitize_text_field(wp_unslash($_GET['key'] ?? ''));
  if (!$payment instanceof WC_Order || !$payment->get_meta('_rumble_invoice_payment_for') || !$payment->needs_payment() || !hash_equals($payment->get_order_key(), $key)) return;
  if (!wp_script_is('woocommerce_authnet', 'enqueued')) return;
  rumble_enqueue_busy_assets();
  wp_enqueue_script('rumble-payment-errors', RUMBLE_URL . 'assets/payment-errors.js', ['jquery', 'woocommerce_authnet', 'rumble-busy'], filemtime(RUMBLE_PATH . 'assets/payment-errors.js'), true);
  wp_localize_script('rumble-payment-errors', 'rumblePaymentErrors', [
    'url' => admin_url('admin-ajax.php'), 'payment_id' => $payment_id, 'key' => $key,
    'nonce' => wp_create_nonce('rumble_payment_error_' . $payment_id),
  ]);
}, 100);

function rumble_invoice_browser_payment_error(): void {
  $payment_id = absint($_POST['payment_id'] ?? 0);
  check_ajax_referer('rumble_payment_error_' . $payment_id, 'nonce');
  $payment = wc_get_order($payment_id);
  $key = sanitize_text_field(wp_unslash($_POST['key'] ?? ''));
  if (!$payment instanceof WC_Order || !$payment->get_meta('_rumble_invoice_payment_for') || !hash_equals($payment->get_order_key(), $key)) wp_send_json_error([], 403);
  $code = sanitize_text_field(wp_unslash($_POST['code'] ?? ''));
  if (!preg_match('/^E_WC_[0-9]{2}$/D', $code)) wp_send_json_error([], 400);
  // Accept.js can emit several identical events for a single submission.
  $lock = 'rumble_browser_payment_error_' . $payment_id . '_' . $code;
  if (!$payment->is_paid() && !get_transient($lock)) {
    rumble_invoice_payment_failure($payment_id, 'Card verification failed before payment submission. Authorize.Net code: ' . $code . '.');
    set_transient($lock, 1, MINUTE_IN_SECONDS);
  }
  wp_send_json_success();
}
add_action('wp_ajax_rumble_payment_error', 'rumble_invoice_browser_payment_error');
add_action('wp_ajax_nopriv_rumble_payment_error', 'rumble_invoice_browser_payment_error');
