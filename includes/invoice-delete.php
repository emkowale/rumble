<?php
if (!defined('ABSPATH')) exit;

/** Reporting access grants invoice viewing/deletion without granting other invoice edits. */
function rumble_invoices_current_user_can_view(): bool {
  return rumble_invoices_current_user_can_access() || rumble_invoice_reporting_current_user_can_access();
}

function rumble_delete_invoice(int $invoice_id) {
  $invoice = get_post($invoice_id);
  if (!$invoice || $invoice->post_type !== RUMBLE_INVOICE_POST_TYPE) return new WP_Error('missing_invoice', 'Invoice not found.');
  if ($invoice->post_status === 'trash') return true;
  // Keep the record and all metadata/notes, including manual payments and order links.
  // No trash-expiry timestamp: financial history must not be purged automatically.
  $result = wp_update_post(['ID' => $invoice_id, 'post_status' => 'trash'], true);
  if (is_wp_error($result)) return $result;
  if (!$result) return new WP_Error('invoice_delete', 'The invoice could not be deleted.');
  $note = 'Invoice #' . $invoice_id . ' deleted from active invoices and reporting by ' . rumble_current_user_first_name() . '. Order and payment history retained.';
  rumble_invoice_add_system_note($invoice_id, $note);
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  if ($order instanceof WC_Order) $order->add_order_note($note, false, false);
  rumble_log_event('delete_invoice', $note, ['object_type' => 'invoice', 'object_id' => $invoice_id, 'details' => ['order_id' => $order_id]]);
  return true;
}

function rumble_handle_delete_invoice(): void {
  if (!is_user_logged_in() || !rumble_invoice_reporting_current_user_can_access() || rumble_invoices_use_freshbooks()) wp_send_json_error(['message' => 'Unauthorized.'], 403);
  check_ajax_referer('rumble', 'nonce');
  $invoice_id = absint($_POST['invoice_id'] ?? 0);
  $result = rumble_invoice_with_lock('delete-' . $invoice_id, function() use ($invoice_id) { return rumble_delete_invoice($invoice_id); });
  if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message()], 400);
  wp_send_json_success(['message' => 'Invoice deleted.', 'redirect_url' => home_url('/rumble/invoice/')]);
}
add_action('wp_ajax_rumble_delete_invoice', 'rumble_handle_delete_invoice');
