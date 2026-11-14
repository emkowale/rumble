<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/invoice-receipts.php';

add_action('wp_enqueue_scripts', function(){
  if (!rumble_is_kiosk_page() || empty($_GET['invoice_id']) || !rumble_invoices_current_user_can_access()) return;
  $settings = get_option('woocommerce_authnet_settings', []);
  if (($settings['enabled'] ?? '') !== 'yes' || empty($settings['client_key']) || empty($settings['login_id'])) return;
  wp_enqueue_script('rumble-accept', ($settings['testmode'] ?? 'no') === 'yes' ? 'https://jstest.authorize.net/v1/Accept.js' : 'https://js.authorize.net/v1/Accept.js', [], null, true);
  wp_localize_script('rumble-front', 'rumbleCard', ['login' => $settings['login_id'], 'client' => $settings['client_key']]);
}, 30);

function rumble_invoice_card_failure_note(int $invoice_id, string $message): void {
  $user = wp_get_current_user();
  rumble_invoice_log_payment_problem($invoice_id, 'Staff card payment was not completed — received by ' . ($user->display_name ?: $user->user_login) . '. ' . $message);
}

function rumble_invoice_charge_result($payment): array {
  if ($payment->is_paid() && $payment->get_transaction_id()) {
    rumble_invoice_record_payment($payment->get_id());
    $receipt = rumble_invoice_send_card_receipt($payment->get_id());
    return ['success' => true, 'transaction_id' => $payment->get_transaction_id(), 'message' => 'Payment successful.', 'receipt_sent' => $receipt];
  }
  $saved = $payment->get_meta('_rumble_card_result');
  return is_array($saved) ? $saved : ['success' => false, 'retry' => false, 'message' => 'Payment confirmation is pending. Check this transaction before starting another payment.'];
}

function rumble_invoice_charge_card(int $invoice_id, string $request_id, array $input): array {
  $existing = wc_get_orders(['limit' => 1, 'meta_key' => '_rumble_invoice_staff_request', 'meta_value' => $invoice_id . ':' . $request_id]);
  if ($existing) return rumble_invoice_charge_result($existing[0]);
  // Do not submit another charge while an earlier request has an uncertain result.
  $unresolved = (int) rumble_invoice_meta($invoice_id, 'card_pending', 0);
  if ($unresolved) {
    $previous = wc_get_order($unresolved);
    if ($previous && $previous->is_paid()) delete_post_meta($invoice_id, '_rumble_invoice_card_pending');
    else return ['success' => false, 'retry' => false, 'message' => 'An earlier card payment needs confirmation. Check payment order #' . $unresolved . ' before charging again.'];
  }
  if (rumble_invoice_pending_payment($invoice_id)) return ['success' => false, 'retry' => false, 'message' => 'A card payment is under review. Check Authorize.Net before charging again.'];
  $input['method'] = 'charge';
  $input['date'] = current_time('Y-m-d');
  $balance = max(0, (float) rumble_invoice_meta($invoice_id, 'total', 0) - rumble_invoice_payment_total($invoice_id));
  $data = rumble_invoice_validate_received_payment($input, $balance);
  if (is_wp_error($data)) return ['success' => false, 'retry' => true, 'message' => $data->get_error_message()];
  if (empty($input['authnet_nonce']) || ($input['authnet_data_descriptor'] ?? '') !== 'COMMON.ACCEPT.INAPP.PAYMENT') return ['success' => false, 'retry' => true, 'message' => 'Card verification failed. Re-enter the card details.'];
  $zip = sanitize_text_field($input['billing_zip'] ?? '');
  if (strlen($zip) > 20) return ['success' => false, 'retry' => true, 'message' => 'Enter the billing ZIP/postal code.'];
  $gateways = WC()->payment_gateways()->payment_gateways();
  $gateway = $gateways['authnet'] ?? null;
  if (!$gateway || $gateway->enabled !== 'yes' || !method_exists($gateway, 'javascript_params')) return ['success' => false, 'retry' => true, 'message' => 'Authorize.Net card processing is unavailable.'];
  $user = wp_get_current_user();
  $payment = rumble_invoice_create_payment_order($invoice_id, $data['amount'], 'staff');
  if (is_wp_error($payment)) return ['success' => false, 'retry' => true, 'message' => 'Unable to create the payment.'];
  $payment->set_payment_method('authnet');
  $payment->set_payment_method_title('Debit/Credit Card');
  $payment->set_billing_postcode($zip);
  $payment->update_meta_data('_rumble_invoice_staff_request', $invoice_id . ':' . $request_id);
  $payment->update_meta_data('_rumble_invoice_received_by', get_current_user_id());
  $payment->update_meta_data('_rumble_invoice_received_by_name', $user->display_name ?: $user->user_login);
  $payment->update_meta_data('_rumble_invoice_payment_private_note', $data['note']);
  $payment->save();
  update_post_meta($invoice_id, '_rumble_invoice_card_pending', $payment->get_id());
  $gateway_error = null;
  $capture_error = function($error, $order) use (&$gateway_error, $payment){
    if ($order->get_id() === $payment->get_id()) $gateway_error = $error;
  };
  $decline_confirmed = false;
  $diagnostics = '';
  $capture_http = function($response, $context, $transport, $args, $url) use (&$decline_confirmed, &$diagnostics){
    if ($context !== 'response' || !in_array(parse_url($url, PHP_URL_HOST), ['api.authorize.net', 'apitest.authorize.net'], true) || is_wp_error($response)) return;
    $body = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', wp_remote_retrieve_body($response)), true);
    $code = (string) ($body['transactionResponse']['responseCode'] ?? '');
    $id = (string) ($body['transactionResponse']['transId'] ?? '');
    // Declines with no transaction are safe to retry; timeouts/held/duplicate responses are not.
    $error = (string) ($body['transactionResponse']['errors'][0]['errorCode'] ?? '');
    $details = [];
    foreach (['errorCode' => $error, 'AVS' => $body['transactionResponse']['avsResultCode'] ?? '', 'CVV2 result' => $body['transactionResponse']['cvvResultCode'] ?? ''] as $label => $value) {
      if (preg_match('/^[A-Z0-9]{1,8}$/D', (string) $value)) $details[] = $label . ': ' . $value;
    }
    $diagnostics = implode('; ', $details);
    $decline_confirmed = in_array($code, ['2', '3'], true) && ($id === '' || $id === '0') && $error !== '11';
  };
  add_action('wc_gateway_authnet_process_payment_error', $capture_error, 10, 2);
  add_action('http_api_debug', $capture_http, 10, 5);
  $old_post = $_POST;
  // Only the short-lived Accept.js token reaches the installed gateway.
  $_POST = ['authnet_nonce' => $input['authnet_nonce'], 'authnet_data_descriptor' => $input['authnet_data_descriptor']];
  $message = '';
  try {
    if (!WC()->cart) wc_load_cart();
    WC_Authnet_API::set_logging(false);
    WC_Authnet_API::set_debugging(false);
    $gateway->process_payment($payment->get_id());
    if ($gateway_error) $message = sanitize_text_field(wp_strip_all_tags($gateway_error->getMessage()));
  } catch (Throwable $error) {
    $message = 'The gateway response could not be confirmed. Check the transaction before trying again.';
  } finally {
    $_POST = $old_post;
    remove_action('wc_gateway_authnet_process_payment_error', $capture_error, 10);
    remove_action('http_api_debug', $capture_http, 10);
    wc_clear_notices();
  }
  $payment = wc_get_order($payment->get_id());
  if ($payment->is_paid() && $payment->get_transaction_id()) {
    delete_post_meta($invoice_id, '_rumble_invoice_card_pending');
    return rumble_invoice_charge_result($payment);
  }
  $transaction_id = $payment->get_transaction_id();
  if ($transaction_id) $message = 'Payment is authorized or held for review, not confirmed as paid. Transaction ID: ' . $transaction_id . '.';
  elseif ($message === '') $message = 'Payment was not confirmed. Check Authorize.Net before trying again.';
  if ($diagnostics !== '') $message .= ' ' . $diagnostics . '.';
  // Never store a long numeric value echoed by a gateway in a failure note.
  $message = preg_replace('/\b\d{12,19}\b/', '[redacted]', $message);
  if (!$decline_confirmed) $message .= ' Review payment order #' . $payment->get_id() . ' before submitting another charge.';
  $result = ['success' => false, 'retry' => $decline_confirmed, 'message' => $message, 'note_logged' => true];
  $payment->update_meta_data('_rumble_card_result', $result);
  $payment->save();
  if ($decline_confirmed) delete_post_meta($invoice_id, '_rumble_invoice_card_pending');
  rumble_invoice_card_failure_note($invoice_id, $message);
  return $result;
}

function rumble_handle_invoice_card(): void {
  check_ajax_referer('rumble_receive_invoice_payment', '_wpnonce');
  if (!rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) wp_send_json_error(['message' => 'Unauthorized.'], 403);
  $invoice_id = absint($_POST['invoice_id'] ?? 0);
  if (get_post_type($invoice_id) !== RUMBLE_INVOICE_POST_TYPE) wp_send_json_error(['message' => 'Invoice not found.'], 404);
  $request_id = sanitize_text_field(wp_unslash($_POST['request_id'] ?? ''));
  if (!preg_match('/^[a-f0-9-]{36}$/D', $request_id)) wp_send_json_error(['message' => 'Invalid payment request.'], 400);
  $lock = 'rumble_receive_payment_lock_' . $invoice_id;
  if (!add_option($lock, time(), '', false)) wp_send_json_error(['message' => 'A payment is already processing. Wait before trying again.', 'retry' => false], 409);
  try {
    $input = wp_unslash($_POST);
    if (!empty($input['verification_failed'])) {
      // Browser sends codes only, never arbitrary card-related text or card values.
      $codes = preg_replace('/[^A-Z0-9,]/', '', substr((string) ($input['codes'] ?? ''), 0, 200));
      $message = 'Card verification failed before charging. Authorize.Net code(s): ' . ($codes ?: 'unavailable') . '.';
      if (!get_transient('rumble_card_failure_' . $request_id)) {
        rumble_invoice_card_failure_note($invoice_id, $message);
        set_transient('rumble_card_failure_' . $request_id, 1, DAY_IN_SECONDS);
      }
      $result = ['success' => false, 'retry' => true, 'message' => $message];
    } else {
      $result = rumble_invoice_charge_card($invoice_id, $request_id, $input);
      if (!$result['success'] && empty($result['note_logged']) && !get_transient('rumble_card_failure_' . $request_id)) {
        rumble_invoice_card_failure_note($invoice_id, $result['message']);
        set_transient('rumble_card_failure_' . $request_id, 1, DAY_IN_SECONDS);
      }
    }
  } catch (Throwable $error) {
    $result = ['success' => false, 'retry' => false, 'message' => 'Payment could not be confirmed. Check Authorize.Net before retrying.'];
    rumble_invoice_card_failure_note($invoice_id, $result['message']);
  } finally {
    delete_option($lock);
  }
  if ($result['success']) wp_send_json_success($result);
  wp_send_json_error($result);
}
add_action('wp_ajax_rumble_invoice_card', 'rumble_handle_invoice_card');
