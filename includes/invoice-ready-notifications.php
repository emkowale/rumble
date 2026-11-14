<?php
if (!defined('ABSPATH')) exit;

/** Resolve only an existing invoice with a verified relationship and unpaid balance. */
function rumble_ready_invoice_balance($order, string $from, string $to): array {
  if (!$order instanceof WC_Order || $from !== 'processing' || !in_array($to, ['ready-pickup','ready-ship','ready-delivery'], true)) return [];
  // A combined popup order must not send the entire store's invoice to one buyer.
  if ($order->get_meta('_rumble_popup_master_source_order_ids')) return [];
  $invoice_id = absint($order->get_meta('_rumble_invoice_id')) ?: rumble_invoice_for_order($order->get_id());
  if (!$invoice_id || get_post_status($invoice_id) !== 'publish' || get_post_type($invoice_id) !== RUMBLE_INVOICE_POST_TYPE || (int) rumble_invoice_meta($invoice_id, 'order_id', 0) !== $order->get_id()) return [];
  $balance = round((float) rumble_invoice_meta($invoice_id, 'total', 0) - rumble_invoice_payment_total($invoice_id), wc_get_price_decimals());
  return $balance > 0 ? ['invoice_id'=>$invoice_id, 'balance'=>$balance] : [];
}

function rumble_ready_invoice_customer_url(int $invoice_id): string {
  $token = (string) rumble_invoice_meta($invoice_id, 'token');
  if ($token === '') {
    $token = wp_generate_password(40, false, false);
    update_post_meta($invoice_id, '_rumble_invoice_token', $token);
  }
  return add_query_arg('rumble_invoice_view', rawurlencode($token), home_url('/'));
}

function rumble_send_ready_balance_invoice($id, $from, $to, $order): void {
  $invoice = rumble_ready_invoice_balance($order, (string)$from, (string)$to);
  if (!$invoice) return;
  $lock = 'rumble_ready_invoice_notice_'.absint($id);
  if (!add_option($lock, time(), '', false)) return;
  try {
    // Invoice delivery is transactional, independent of optional status-update consent.
    $result = rumble_invoice_send($invoice['invoice_id']);
    $status = rumble_order_update_statuses()[$to] ?? $to;
    $note = is_wp_error($result)
      ? 'Ready-status invoice delivery needs attention for invoice #'.$invoice['invoice_id'].': '.$result->get_error_message()
      : 'Outstanding-balance invoice #'.$invoice['invoice_id'].' automatically sent when the job moved from Processing to '.$status.'. '.$result;
    $order->add_order_note($note, false, false);
    if (is_wp_error($result)) rumble_invoice_add_system_note($invoice['invoice_id'], $note);
  } finally {
    delete_option($lock);
  }
}
add_action('woocommerce_order_status_changed', 'rumble_send_ready_balance_invoice', 35, 4);
