<?php
if (!defined('ABSPATH')) exit;

/** Shared by every invoice send; consent is always checked against the linked order's current phone. */
function rumble_invoice_send_text(int $invoice_id, string $url): array {
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order || !function_exists('rumble_order_has_sms_consent') || !rumble_order_has_sms_consent($order) || $order->get_meta('_rumble_popup_master_source_order_ids')) return ['attempted'=>false, 'sent'=>false, 'error'=>''];
  $balance = round((float)rumble_invoice_meta($invoice_id, 'total', 0) - rumble_invoice_payment_total($invoice_id), wc_get_price_decimals());
  $amount = $balance > 0 ? ' Balance due: '.html_entity_decode(wp_strip_all_tags(wc_price($balance, ['currency'=>$order->get_currency()])), ENT_QUOTES, 'UTF-8').'.' : '';
  $body = 'The Bear Traxs: Invoice #'.$invoice_id.' for order #'.$order->get_order_number().'.'.$amount.' View/pay invoice: '.$url.' Reply STOP to cancel.';
  $result = rumble_twilio_send_order_update($order, $body);
  if ($result['sent']) {
    update_post_meta($invoice_id, '_rumble_invoice_sms_sent_at', current_time('mysql'));
    update_post_meta($invoice_id, '_rumble_invoice_sms_sid', $result['sid']);
    $note = 'Invoice #'.$invoice_id.' text accepted by Twilio. Message SID: '.$result['sid'].'.';
  } else {
    $note = 'Invoice #'.$invoice_id.' text not sent: '.$result['error'];
  }
  rumble_invoice_add_system_note($invoice_id, $note);
  $order->add_order_note($note, false, false);
  return array_merge($result, ['attempted'=>true]);
}
