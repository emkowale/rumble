<?php
if (!defined('ABSPATH')) exit;

/** Receipts are deliberately sent through Rumble; generic WooCommerce mail remains disabled. */
function rumble_invoice_send_card_receipt(int $payment_id): bool {
  $payment = wc_get_order($payment_id);
  if (!$payment instanceof WC_Order || !$payment->is_paid() || !$payment->get_transaction_id() || $payment->get_meta('_authnet_charge_captured') === 'no') return false;
  $invoice_id = absint($payment->get_meta('_rumble_invoice_payment_for'));
  if (!$invoice_id) return false;
  if ($payment->get_meta('_rumble_receipt_sent_at')) return true;
  $lock = 'rumble_receipt_lock_' . $payment_id;
  if (!add_option($lock, time(), '', false)) return false;
  try {
    $payment = wc_get_order($payment_id);
    if ($payment->get_meta('_rumble_receipt_sent_at')) return true;
    $email = rumble_invoice_email_recipients($invoice_id, $payment->get_billing_email());
    $amount = rumble_invoice_plain_money($payment->get_total());
    $transaction = (string) $payment->get_transaction_id();
    $balance = max(0, (float) rumble_invoice_meta($invoice_id, 'total', 0) - rumble_invoice_payment_total($invoice_id));
    $payment_label = $payment->get_meta('_rumble_invoice_payment_choice') === 'deposit' ? 'Deposit received' : 'Payment received';
    $html = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#18212f"><h1>Payment Receipt</h1><p>Thank you. The Bear Traxs received your payment.</p><p><strong>' . esc_html($payment_label) . '</strong></p><p><strong>Invoice:</strong> #' . esc_html((string) $invoice_id) . '</p><p><strong>Payment:</strong> ' . esc_html($amount) . '</p><p><strong>Transaction ID:</strong> ' . esc_html($transaction) . '</p><p><strong>Balance due:</strong> ' . esc_html(rumble_invoice_plain_money($balance)) . '</p></div>';
    $result = $email !== '' ? rumble_mail_send_result(function() use ($email, $invoice_id, $html){
      return rumble_wp_mail($email, 'Payment receipt — The Bear Traxs invoice #' . $invoice_id, $html, ['Content-Type: text/html; charset=UTF-8']);
    }) : ['sent' => false, 'error' => 'The invoice has no valid customer email address.'];
    if ($result['sent']) {
      $payment->update_meta_data('_rumble_receipt_sent_at', current_time('mysql'));
      $payment->delete_meta_data('_rumble_receipt_error');
      $payment->save();
      rumble_invoice_add_system_note($invoice_id, 'Payment receipt emailed to ' . $email . '. Transaction ID: ' . $transaction . '.');
      return true;
    }
    $attempts = (int) $payment->get_meta('_rumble_receipt_attempts') + 1;
    $payment->update_meta_data('_rumble_receipt_attempts', $attempts);
    $payment->update_meta_data('_rumble_receipt_error', $result['error']);
    $payment->save();
    rumble_invoice_add_system_note($invoice_id, 'Payment succeeded (Transaction ID: ' . $transaction . '), but the receipt email failed. ' . $result['error']);
    if ($attempts < 3 && !wp_next_scheduled('rumble_retry_card_receipt', [$payment_id])) wp_schedule_single_event(time() + 300, 'rumble_retry_card_receipt', [$payment_id]);
    return false;
  } finally {
    delete_option($lock);
  }
}
add_action('rumble_retry_card_receipt', 'rumble_invoice_send_card_receipt');
add_action('woocommerce_payment_complete', 'rumble_invoice_send_card_receipt', 30);
add_action('woocommerce_order_status_processing', 'rumble_invoice_send_card_receipt', 30);
add_action('woocommerce_order_status_completed', 'rumble_invoice_send_card_receipt', 30);
