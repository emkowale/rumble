<?php
if (!defined('ABSPATH')) exit;

function rumble_invoice_apply_transaction_status(WC_Order $payment, array $transaction): bool {
  $id = absint($payment->get_meta('_rumble_invoice_payment_for'));
  $transaction_id = (string) $payment->get_transaction_id();
  if (!$id || $transaction_id === '' || (string) ($transaction['transId'] ?? '') !== $transaction_id) return false;
  $status = (string) ($transaction['transactionStatus'] ?? '');
  $paid = in_array($status, ['capturedPendingSettlement', 'settledSuccessfully'], true);
  $closed = in_array($status, ['voided', 'expired', 'declined', 'failedReview'], true);
  if (!$paid && !$closed) return false;
  if ($paid && (!isset($transaction['settleAmount']) || round((float) $transaction['settleAmount'], wc_get_price_decimals()) !== round((float) $payment->get_total(), wc_get_price_decimals()))) return false;
  if ($payment->get_meta('_rumble_gateway_synced_status') === $status) return false;
  $payment->update_meta_data('_rumble_gateway_synced_status', $status);
  $payment->update_meta_data('_authnet_charge_captured', $paid ? 'yes' : 'no');
  $payment->delete_meta_data('_authnet_fds_hold');
  $payment->delete_meta_data('_rumble_card_result');
  // Persist capture evidence before WooCommerce status hooks can attempt a capture.
  $payment->save();
  if ($paid) {
    $payment->payment_complete($transaction_id);
    rumble_invoice_record_payment($payment->get_id());
    if (rumble_invoice_is_paid($id)) rumble_invoice_mark_paid($id);
  } else {
    // Do not invoke gateway cancel/void hooks: the transaction is already closed remotely.
    $payment->set_status('failed');
    $payment->save();
    update_post_meta($id, '_rumble_invoice_status', rumble_invoice_payment_label($id));
  }
  if ((int) rumble_invoice_meta($id, 'card_pending', 0) === $payment->get_id()) delete_post_meta($id, '_rumble_invoice_card_pending');
  rumble_invoice_add_system_note($id, 'Authorize.Net status checked when opening Invoices: ' . $status . '. Transaction ID: ' . $transaction_id . '.');
  return true;
}

function rumble_invoice_check_pending_payments(): array {
  if (!rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) return [];
  $payments = wc_get_orders(['limit' => -1, 'status' => ['on-hold', 'pending', 'failed'], 'payment_method' => 'authnet', 'meta_key' => '_rumble_invoice_payment_for', 'meta_compare' => 'EXISTS']);
  $errors = [];
  foreach ($payments as $payment) {
    $transaction_id = (string) $payment->get_transaction_id();
    if ($transaction_id === '' || $payment->get_meta('_authnet_charge_captured') === 'yes' || in_array($payment->get_meta('_rumble_gateway_synced_status'), ['voided', 'expired', 'declined', 'failedReview'], true)) continue;
    $invoice_id = absint($payment->get_meta('_rumble_invoice_payment_for'));
    $lock = 'rumble_receive_payment_lock_' . $invoice_id;
    if (!add_option($lock, time(), '', false)) continue;
    try {
      WC()->payment_gateways()->payment_gateways();
      if (!class_exists('WC_Authnet_API')) throw new RuntimeException('Gateway unavailable');
      $logging = WC_Authnet_API::is_logging();
      $debugging = WC_Authnet_API::is_debugging();
      try {
        WC_Authnet_API::set_logging(false);
        WC_Authnet_API::set_debugging(false);
        $result = WC_Authnet_API::execute('getTransactionDetailsRequest', ['transId' => $transaction_id]);
      } finally {
        WC_Authnet_API::set_logging($logging);
        WC_Authnet_API::set_debugging($debugging);
      }
      if (is_wp_error($result) || empty($result['transaction'])) throw new RuntimeException('Status unavailable');
      $transaction = $result['transaction'];
      $paid = in_array($transaction['transactionStatus'] ?? '', ['capturedPendingSettlement', 'settledSuccessfully'], true);
      if ((string) ($transaction['transId'] ?? '') !== $transaction_id || ($paid && (!isset($transaction['settleAmount']) || round((float) $transaction['settleAmount'], wc_get_price_decimals()) !== round((float) $payment->get_total(), wc_get_price_decimals())))) throw new RuntimeException('Transaction does not match');
      rumble_invoice_apply_transaction_status($payment, $transaction);
    } catch (Throwable $error) {
      $errors[] = $invoice_id;
    } finally {
      delete_option($lock);
    }
  }
  return array_values(array_unique($errors));
}
