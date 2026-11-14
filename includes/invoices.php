<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/email-recipients.php';
require_once __DIR__ . '/invoice-text.php';
require_once __DIR__ . '/invoice-billing.php';
require_once __DIR__ . '/invoice-delete.php';

const RUMBLE_INVOICE_POST_TYPE = 'rumble_invoice';
require_once __DIR__ . '/invoice-payments.php';
require_once __DIR__ . '/invoice-payment-sync.php';
require_once __DIR__ . '/invoice-payment-logging.php';

add_action('wp_ajax_rumble_send_invoice', 'rumble_handle_send_invoice');
add_action('wp_ajax_rumble_add_invoice_note', 'rumble_handle_add_invoice_note');

function rumble_invoices_current_user_can_access(): bool {
  return is_user_logged_in() && function_exists('rumble_current_user_has_setting')
    && rumble_current_user_has_setting('invoice_users', ['eric', 'juan']);
}

function rumble_invoices_use_freshbooks(): bool {
  return (bool) rumble_admin_setting('freshbooks_enabled', true);
}

function rumble_register_invoice_post_type(): void {
  register_post_type(RUMBLE_INVOICE_POST_TYPE, [
    'labels' => ['name' => 'Rumble Invoices', 'singular_name' => 'Rumble Invoice'],
    'public' => false, 'show_ui' => false, 'show_in_menu' => false, 'supports' => ['title'],
  ]);
}
add_action('init', 'rumble_register_invoice_post_type', 15);

function rumble_invoice_meta(int $invoice_id, string $key, $default = '') {
  $value = get_post_meta($invoice_id, '_rumble_invoice_' . $key, true);
  return $value === '' ? $default : $value;
}

function rumble_invoice_filters(array $query): array {
  $today = current_datetime();
  $defaults = ['from' => $today->modify('-29 days')->format('Y-m-d'), 'to' => $today->format('Y-m-d')];
  foreach ($defaults as $key => $default) {
    $value = $query[$key] ?? $default;
    $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone()) : false;
    $defaults[$key] = $date && $date->format('Y-m-d') === $value ? $value : $default;
  }
  if ($defaults['from'] > $defaults['to']) [$defaults['from'], $defaults['to']] = [$defaults['to'], $defaults['from']];
  $defaults['statuses'] = isset($query['invoice_filters']) ? array_values(array_intersect(['paid', 'not-paid'], (array) ($query['payment_status'] ?? []))) : ['paid', 'not-paid'];
  return $defaults;
}

function rumble_invoice_rows(?array $filters = null): array {
  $args = ['post_type' => RUMBLE_INVOICE_POST_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'date', 'order' => 'DESC'];
  if ($filters !== null) $args['date_query'] = [['column' => 'post_date', 'after' => $filters['from'] . ' 00:00:00', 'before' => $filters['to'] . ' 23:59:59', 'inclusive' => true]];
  $rows = get_posts($args);
  return $filters === null ? $rows : array_values(array_filter($rows, function($invoice) use ($filters){return in_array(rumble_invoice_is_paid((int) $invoice->ID) ? 'paid' : 'not-paid', $filters['statuses'], true);}));
}

/** Search only invoice fields and invoice notes, never production orders. */
function rumble_invoice_search_rows(string $term, ?array $filters = null): array {
  global $wpdb;
  if (strlen($term) < 2) return [];
  $like = '%' . $wpdb->esc_like($term) . '%';
  $number_like = '%' . $wpdb->esc_like(ltrim($term, '#') ?: $term) . '%';
  $ids = $wpdb->get_col($wpdb->prepare(
    "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND (
      CAST(p.ID AS CHAR) LIKE %s OR p.post_title LIKE %s OR EXISTS (
        SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND (
          (m.meta_key IN ('_rumble_invoice_customer_name', '_rumble_invoice_customer_email',
            '_rumble_invoice_line_name', '_rumble_invoice_customer_notes', '_rumble_invoice_private_notes') AND m.meta_value LIKE %s)
          OR (m.meta_key = '_rumble_invoice_order_id' AND m.meta_value LIKE %s)
        )
      ) OR EXISTS (
        SELECT 1 FROM {$wpdb->comments} c WHERE c.comment_post_ID = p.ID
          AND c.comment_type = 'rumble_invoice_note' AND c.comment_approved = '1' AND c.comment_content LIKE %s
      )
    )", RUMBLE_INVOICE_POST_TYPE, $number_like, $like, $like, $number_like, $like
  ));
  $matches = array_fill_keys(array_map('intval', $ids), true);
  return array_values(array_filter(rumble_invoice_rows($filters), function($invoice) use ($matches){
    return isset($matches[(int) $invoice->ID]);
  }));
}

function rumble_handle_invoice_search(): void {
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access() || !rumble_invoices_current_user_can_access()) wp_send_json_error(['message' => 'Unauthorized'], 403);
  $query = wp_unslash($_GET);
  $term = sanitize_text_field($query['term'] ?? '');
  $filters = isset($query['invoice_filters']) ? rumble_invoice_filters($query) : null;
  $rows = array_slice(rumble_invoice_search_rows($term, $filters), 0, 12);
  $results = array_map(function($invoice){
    $id = (int) $invoice->ID;
    return [
      'order_number' => $id,
      'customer' => (string) rumble_invoice_meta($id, 'customer_name'),
      'job_name' => rumble_invoice_plain_money(rumble_invoice_meta($id, 'total', 0)),
      'status' => rumble_invoice_is_paid($id) ? 'Paid' : 'Not Paid',
      'due_date' => get_the_date('M j, Y', $invoice),
      'url' => add_query_arg('invoice_id', $id, home_url('/rumble/invoice/')),
    ];
  }, $rows);
  wp_send_json_success(['results' => $results]);
}
add_action('wp_ajax_rumble_invoice_search', 'rumble_handle_invoice_search');

function rumble_invoice_for_order(int $order_id): int {
  $matches = get_posts(['post_type' => RUMBLE_INVOICE_POST_TYPE, 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_rumble_invoice_order_id', 'meta_value' => $order_id]);
  return $matches ? (int) $matches[0] : 0;
}

function rumble_invoice_sync_from_order(int $invoice_id, WC_Order $order): void {
  $customer = trim($order->get_billing_company()) ?: trim($order->get_formatted_billing_full_name());
  $lines = [];
  foreach ($order->get_items('line_item') as $item) $lines[] = $item->get_name() . ' x ' . $item->get_quantity();
  wp_update_post(['ID' => $invoice_id, 'post_title' => 'Invoice for ' . $customer]);
  foreach (['order_id' => $order->get_id(), 'customer_name' => $customer, 'customer_email' => $order->get_billing_email(), 'line_name' => implode("\n", $lines), 'total' => $order->get_total()] as $key => $value) update_post_meta($invoice_id, '_rumble_invoice_' . $key, $value);
  $order->update_meta_data('_rumble_invoice_id', $invoice_id);
  // Invoicing may advance Needs Invoicing, but must never rewind production.
  if ($order->get_status() === 'pending' && !rumble_invoice_is_paid($invoice_id)) $order->set_status('waiting-payment');
  $order->save();
}

function rumble_invoice_money($amount): string { return function_exists('wc_price') ? wc_price((float) $amount) : '$' . number_format((float) $amount, 2); }
function rumble_invoice_plain_money($amount): string { return '$' . number_format((float) $amount, 2); }
function rumble_invoice_terms(float $total): string { return $total < 200 ? 'Payment is due in full before work begins.' : 'A 50% deposit is required before work begins. The remaining balance is due upon completion.'; }
function rumble_invoice_item_total($value): float { return (float) preg_replace('/[^0-9.\-]/', '', html_entity_decode(wp_strip_all_tags((string) $value))); }

function rumble_invoice_notes(int $invoice_id): array {
  return get_comments(['post_id' => $invoice_id, 'type' => 'rumble_invoice_note', 'status' => 'approve', 'orderby' => 'comment_date_gmt', 'order' => 'DESC']);
}

function rumble_invoice_add_note(int $invoice_id, string $content, bool $customer_note = false): int {
  $entered_by = $customer_note ? '' : (function_exists('rumble_current_user_first_name') ? rumble_current_user_first_name() : 'Rumble');
  $note_id = (int) wp_insert_comment([
    'comment_post_ID' => $invoice_id,
    'comment_content' => $content,
    'comment_type' => 'rumble_invoice_note',
    'comment_approved' => 1,
    'comment_author' => $entered_by ?: 'Rumble',
    'comment_author_email' => '',
    'user_id' => get_current_user_id(),
  ]);
  if ($note_id && $customer_note) update_comment_meta($note_id, 'rumble_customer_note', '1');
  return $note_id;
}

function rumble_render_invoice_note(WP_Comment $note): void {
  $is_customer = (bool) get_comment_meta($note->comment_ID, 'rumble_customer_note', true);
  $type = $is_customer ? 'Customer note' : 'Private note';
  $entered_by = rumble_clean((string) $note->comment_author);
  if (!$is_customer && $entered_by !== '' && $entered_by !== 'Rumble') $type .= ' - Entered by ' . $entered_by;
  ?>
  <article class="rumble-note <?php echo $is_customer ? 'is-customer' : 'is-private'; ?>"><header><strong><?php echo esc_html($type); ?></strong><span><?php echo esc_html(mysql2date('M j, Y g:i a', $note->comment_date)); ?></span></header><p><?php echo nl2br(esc_html(wp_strip_all_tags($note->comment_content))); ?></p></article>
  <?php
}

function rumble_invoice_add_system_note(int $invoice_id, string $content): void {
  $note_id = rumble_invoice_add_note($invoice_id, $content, false);
  if ($note_id) update_comment_meta($note_id, 'rumble_system_note', '1');
}

function rumble_invoice_note_linked_order(int $invoice_id, string $event): void {
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order) return;

  $meta_key = '_rumble_invoice_' . $event . '_order_noted';
  if ($event !== 'sent' && get_post_meta($invoice_id, $meta_key, true)) return;
  $message = $event === 'viewed' ? 'Client viewed Rumble invoice #' . $invoice_id . '.' : ($event === 'sent' ? 'Rumble invoice #' . $invoice_id . ' was sent to the client.' : ($event === 'payment' ? 'Payment received for Rumble invoice #' . $invoice_id . '.' : 'Rumble invoice #' . $invoice_id . ' created.'));
  $order->add_order_note($message, false, true);
  if ($event !== 'sent') update_post_meta($invoice_id, $meta_key, current_time('mysql'));
}

function rumble_invoice_record_view(int $invoice_id): void {
  if (rumble_invoice_meta($invoice_id, 'viewed_at', '') !== '') return;
  $viewed_at = current_time('mysql');
  update_post_meta($invoice_id, '_rumble_invoice_viewed_at', $viewed_at);
  rumble_invoice_add_system_note($invoice_id, 'Client viewed this invoice.');
  rumble_invoice_note_linked_order($invoice_id, 'viewed');
}

function rumble_handle_add_invoice_note(): void {
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_invoices_current_user_can_access()) wp_send_json_error(['message' => 'Unauthorized'], 403);
  $invoice_id = absint($_POST['invoice_id'] ?? 0);
  if (get_post_type($invoice_id) !== RUMBLE_INVOICE_POST_TYPE) wp_send_json_error(['message' => 'Invoice not found.'], 404);
  $content = trim(wp_strip_all_tags((string) wp_unslash($_POST['note'] ?? '')));
  if ($content === '') wp_send_json_error(['message' => 'Note is required.'], 400);
  $is_customer = ($_POST['note_type'] ?? 'private') === 'customer';
  $note_id = rumble_invoice_add_note($invoice_id, $content, $is_customer);
  if (!$note_id) wp_send_json_error(['message' => 'Unable to add note.'], 500);
  $note = get_comment($note_id);
  wp_send_json_success(['message' => 'Note added.', 'note' => ['type' => $is_customer ? 'Customer note' : 'Private note', 'entered_by' => $is_customer ? '' : rumble_current_user_first_name(), 'date' => $note ? mysql2date('M j, Y g:i a', $note->comment_date) : current_time('M j, Y g:i a'), 'content' => $content, 'customer_note' => $is_customer]]);
}

function rumble_handle_send_invoice(): void {
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) wp_send_json_error(['message' => 'Unauthorized'], 403);
  $invoice_id = absint($_POST['invoice_id'] ?? 0);
  if (get_post_type($invoice_id) !== RUMBLE_INVOICE_POST_TYPE) wp_send_json_error(['message' => 'Invoice not found.'], 404);
  $result = rumble_invoice_send($invoice_id);
  if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message()], 500);
  wp_send_json_success(['message' => $result]);
}

/** Shared by staff sending and token-authorized quote acceptance. */
function rumble_invoice_send(int $invoice_id) {
  $email = rumble_invoice_email_recipients($invoice_id);
  if (get_post_status($invoice_id) !== 'publish') return new WP_Error('missing_invoice', 'Invoice is no longer active.');
  $token = (string) rumble_invoice_meta($invoice_id, 'token');
  if ($token === '') { $token = wp_generate_password(40, false, false); update_post_meta($invoice_id, '_rumble_invoice_token', $token); }
  $view_url = add_query_arg('rumble_invoice_view', rawurlencode($token), home_url('/'));
  $result = !$email ? ['sent'=>false, 'error'=>'The invoice needs a valid customer email.'] : (function_exists('rumble_mail_send_result') ? rumble_mail_send_result(function() use ($email, $invoice_id, $view_url) { return rumble_wp_mail($email, 'Your Bear Traxs invoice is ready', rumble_invoice_email_html($invoice_id, $view_url), ['Content-Type: text/html; charset=UTF-8']); }) : ['sent' => rumble_wp_mail($email, 'Your Bear Traxs invoice is ready', rumble_invoice_email_html($invoice_id, $view_url), ['Content-Type: text/html; charset=UTF-8']), 'error' => '']);
  $sms = rumble_invoice_send_text($invoice_id, $view_url);
  if (empty($result['sent'])) {
    $error = 'Invoice email could not be sent. '.($result['error'] ?? '');
    if ($sms['attempted']) $error .= $sms['sent'] ? ' The invoice text was accepted by Twilio.' : ' Invoice text also failed: '.$sms['error'];
    rumble_invoice_add_system_note($invoice_id, $error);
    return new WP_Error('invoice_send', $error);
  }
  $sent_at = current_time('mysql');
  update_post_meta($invoice_id, '_rumble_invoice_sent_at', $sent_at);
  update_post_meta($invoice_id, '_rumble_invoice_status', 'Sent');
  rumble_invoice_add_system_note($invoice_id, 'Invoice sent to ' . $email . '.');
  rumble_invoice_note_linked_order($invoice_id, 'sent');
  rumble_log_event('send_invoice', 'Invoice #' . $invoice_id . ' sent to ' . $email . '.', [
    'object_type' => 'invoice', 'object_id' => $invoice_id, 'allow_system' => true,
    'details' => ['order_id' => (int) rumble_invoice_meta($invoice_id, 'order_id'), 'email' => $email],
  ]);
  if ($sms['attempted'] && !$sms['sent']) return new WP_Error('invoice_sms', 'Invoice emailed to '.$email.', but the text failed: '.$sms['error']);
  return 'Invoice emailed to '.$email.'.'.($sms['attempted'] ? ' Invoice text accepted by Twilio.' : '');
}

function rumble_invoice_email_html(int $invoice_id, string $view_url): string {
  $name = (string) rumble_invoice_meta($invoice_id, 'customer_name');
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  $first_name = $order instanceof WC_Order ? (string) $order->get_billing_first_name() : '';
  return rumble_client_notification_email_html(
    $first_name ?: $name,
    'Your Bear Traxs invoice is ready',
    'Your invoice #'.$invoice_id.' is ready. Please click below to review the details and payment options in Rumble.',
    'View Invoice',
    $view_url,
    'Please use Rumble for invoice questions rather than replying to this email.'
  );
}

function rumble_render_public_invoice_view(string $token): void {
  $matches = get_posts(['post_type' => RUMBLE_INVOICE_POST_TYPE, 'post_status' => 'publish', 'numberposts' => 1, 'meta_key' => '_rumble_invoice_token', 'meta_value' => $token]);
  if (!$matches) { status_header(404); echo 'Invoice not found.'; return; }
  $invoice_id = (int) $matches[0]->ID;
  rumble_invoice_record_view($invoice_id);
  rumble_render_public_invoice_document($invoice_id, $token);
  return;
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  ?><!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Invoice #<?php echo esc_html((string) $invoice_id); ?></title><?php rumble_print_busy_assets(); ?><style>body{margin:0;background:#eef2f6;color:#18212f;font:16px Arial,sans-serif}.invoice{max-width:760px;margin:32px auto;background:#fff;border:1px solid #d9e0e8;border-radius:10px;overflow:hidden}.head{background:#0e243c;color:#fff;padding:26px}.head h1{margin:6px 0 0}.body{padding:26px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:12px;border-bottom:1px solid #d9e0e8}th:last-child,td:last-child{text-align:right}.total{font-size:22px;font-weight:900;text-align:right;margin-top:18px}button{padding:12px 16px;border:0;border-radius:7px;background:#174ea6;color:#fff;font-weight:800;cursor:pointer}@media print{button{display:none}.invoice{margin:0;border:0}}</style></head><body><main class="invoice"><header class="head"><small>INVOICE #<?php echo esc_html((string) $invoice_id); ?></small><h1>The Bear Traxs</h1></header><div class="body"><p><strong>Bill To:</strong><br><?php echo esc_html((string) rumble_invoice_meta($invoice_id, 'customer_name')); ?><br><?php echo esc_html((string) rumble_invoice_meta($invoice_id, 'customer_email')); ?></p><table><thead><tr><th>Description</th><th>Qty</th><th>Total</th></tr></thead><tbody><?php if ($order instanceof WC_Order): foreach ($order->get_items('line_item') as $item): if (rumble_is_separator($item)): ?><tr><td colspan="3"><strong><?php echo esc_html($item->get_name()); ?></strong></td></tr><?php continue; endif; ?><tr><td><?php echo esc_html($item->get_name()); ?></td><td><?php echo esc_html((string) $item->get_quantity()); ?></td><td><?php echo wp_kses_post(rumble_invoice_money($item->get_total())); ?></td></tr><?php endforeach; else: ?><tr><td><?php echo nl2br(esc_html((string) rumble_invoice_meta($invoice_id, 'line_name'))); ?></td><td>1</td><td><?php echo wp_kses_post(rumble_invoice_money(rumble_invoice_meta($invoice_id, 'total', 0))); ?></td></tr><?php endif; ?></tbody></table><p class="total">Total: <?php echo wp_kses_post(rumble_invoice_money(rumble_invoice_meta($invoice_id, 'total', 0))); ?></p><button type="button" onclick="window.print()">View Invoice PDF</button></div></main></body></html><?php
}

function rumble_invoice_public_items(int $invoice_id): array {
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order) return [];
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  return function_exists('rumble_job_detail_items') ? rumble_job_detail_items($order, is_array($payload) ? $payload : []) : [];
}

function rumble_invoice_public_art_urls(int $invoice_id): array {
  $urls = [];
  foreach (rumble_invoice_public_items($invoice_id) as $item) foreach ((array) ($item['art_links'] ?? []) as $link) {
    $url = esc_url_raw((string) ($link['url'] ?? ''));
    if (!empty($link['drive_id'])) $url = 'https://drive.google.com/thumbnail?id=' . rawurlencode((string) $link['drive_id']) . '&sz=w1600';
    if ($url !== '') $urls[$url] = $url;
  }
  if (!$urls) {
    $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0)); $order = $order_id ? wc_get_order($order_id) : false;
    if ($order instanceof WC_Order && function_exists('rumble_workorders_art_links_from_item')) foreach ($order->get_items('line_item') as $item) foreach (rumble_workorders_art_links_from_item($item) as $link) {
      $url = !empty($link['drive_id']) ? 'https://drive.google.com/thumbnail?id=' . rawurlencode((string) $link['drive_id']) . '&sz=w1600' : esc_url_raw((string) ($link['url'] ?? ''));
      if ($url !== '') $urls[$url] = $url;
    }
  }
  return array_values($urls);
}

function rumble_invoice_pending_payment(int $invoice_id): bool {
  $payments = wc_get_orders(['limit' => -1, 'meta_key' => '_rumble_invoice_payment_for', 'meta_value' => $invoice_id]);
  foreach ($payments as $payment) {
    if ($payment->has_status('on-hold') && $payment->get_transaction_id() && $payment->get_meta('_authnet_charge_captured') !== 'yes') return true;
  }
  return false;
}

function rumble_invoice_payment_total(int $invoice_id): float {
  $payments = wc_get_orders(['limit' => -1, 'meta_key' => '_rumble_invoice_payment_for', 'meta_value' => $invoice_id]);
  $received = array_sum(array_column(rumble_invoice_manual_payments($invoice_id), 'amount'));
  foreach ($payments as $payment) {
    if ($payment->has_status(['cancelled', 'failed', 'refunded'])) continue;
    if ($payment->get_meta('_authnet_charge_captured') === 'no') continue;
    if ($payment->get_date_paid() || ($payment->is_paid() && $payment->get_transaction_id())) $received += (float) $payment->get_total();
  }
  if ($payments || rumble_invoice_manual_payments($invoice_id)) return $received;
  $order = wc_get_order(absint(rumble_invoice_meta($invoice_id, 'order_id', 0)));
  // A production status or cached invoice label is not evidence of payment.
  if ($order instanceof WC_Order && $order->get_transaction_id() && $order->get_date_paid() && $order->get_meta('_authnet_charge_captured') !== 'no' && !$order->has_status(['cancelled', 'failed', 'refunded'])) return (float) $order->get_total();
  return 0;
}

function rumble_invoice_payment_label(int $id): string {
  if (rumble_invoice_is_paid($id)) return 'Paid';
  if (rumble_invoice_pending_payment($id)) return 'Payment under review';
  if (rumble_invoice_payment_total($id) > 0) return 'Partially Paid';
  return rumble_invoice_meta($id, 'sent_at', '') !== '' ? 'Sent' : 'Draft';
}

function rumble_invoice_mark_paid(int $invoice_id, string $reason = ''): void {
  if (rumble_invoice_meta($invoice_id, 'status') === 'Paid') return;
  update_post_meta($invoice_id, '_rumble_invoice_status', 'Paid');
  update_post_meta($invoice_id, '_rumble_invoice_paid_at', current_time('mysql'));
  if ($reason !== '') rumble_invoice_add_system_note($invoice_id, $reason);
}

function rumble_invoice_is_paid(int $invoice_id): bool {
  $total = (float) rumble_invoice_meta($invoice_id, 'total', 0);
  return $total > 0 && round(rumble_invoice_payment_total($invoice_id), wc_get_price_decimals()) >= round($total, wc_get_price_decimals());
}

function rumble_invoice_advance_paid_order(int $invoice_id): void {
  $total = (float) rumble_invoice_meta($invoice_id, 'total', 0);
  $required = $total < 200 ? $total : round($total * .5, wc_get_price_decimals());
  if ($total <= 0 || round(rumble_invoice_payment_total($invoice_id), wc_get_price_decimals()) < $required) return;
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order || !in_array($order->get_status(), ['waiting-payment', 'pending'], true)) return;
  $order->set_status('on-hold');
  $order->save();
}

function rumble_invoice_sync_linked_order_paid_status(int $order_id): void {
  $order = wc_get_order($order_id);
  if (!$order instanceof WC_Order || (!$order->is_paid() && !$order->get_date_paid())) return;
  $invoice_id = absint($order->get_meta('_rumble_invoice_id')) ?: rumble_invoice_for_order($order->get_id());
  if (!$invoice_id) return;
  if (rumble_invoice_is_paid($invoice_id)) rumble_invoice_mark_paid($invoice_id, 'Payment confirmed by the associated WooCommerce order.');
  rumble_invoice_advance_paid_order($invoice_id);
}

function rumble_render_public_invoice_document(int $invoice_id, string $token): void {
  $total = (float) rumble_invoice_meta($invoice_id, 'total', 0);
  $paid = rumble_invoice_payment_total($invoice_id);
  $balance = max(0, $total - $paid);
  $items = rumble_invoice_public_items($invoice_id);
  $art_urls = rumble_invoice_public_art_urls($invoice_id);
  $pdf_url = add_query_arg('rumble_invoice_pdf', rawurlencode($token), home_url('/'));
  ?>
  <!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Invoice #<?php echo esc_html((string) $invoice_id); ?></title><?php rumble_print_busy_assets(); ?><style>body{margin:0;background:#eef2f6;color:#18212f;font:16px Arial,sans-serif}.invoice{max-width:760px;margin:32px auto;background:#fff;border:1px solid #d9e0e8;border-radius:10px;overflow:hidden}.head{background:#0e243c;color:#fff;padding:26px}.head h1{margin:6px 0 0}.body{padding:26px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:12px;border-bottom:1px solid #d9e0e8}th:last-child,td:last-child{text-align:right}.total{font-size:22px;font-weight:900;text-align:right;margin-top:18px}.actions{display:flex;gap:12px;flex-wrap:wrap;margin-top:24px}.button{display:inline-block;padding:12px 16px;border:0;border-radius:7px;background:#174ea6;color:#fff;font-weight:800;text-decoration:none;cursor:pointer}.payment{margin-top:22px;padding:18px;border:1px solid #cbd7e5;border-radius:8px;background:#f8fafc}.payment label{display:block;margin:10px 0}.art{display:flex;gap:12px;flex-wrap:wrap;margin-top:24px}.art button{padding:0;border:1px solid #d9e0e8;background:#fff;border-radius:7px;overflow:hidden;cursor:pointer}.art img{display:block;width:120px;height:120px;object-fit:contain}.art-dialog{position:fixed;inset:0;background:rgba(10,20,35,.9);display:grid;place-items:center;padding:20px;z-index:9}.art-dialog img{max-width:95vw;max-height:90vh;object-fit:contain}.art-dialog button{position:absolute;top:16px;right:16px;background:#fff;color:#18212f;border:0;border-radius:5px;padding:10px;font-weight:800}@media(max-width:700px){.invoice{margin:0;border:0;border-radius:0}.body{padding:18px}}</style></head><body><main class="invoice"><header class="head"><small>INVOICE #<?php echo esc_html((string) $invoice_id); ?></small><h1>The Bear Traxs</h1></header><div class="body"><p><strong>Bill To:</strong><br><?php echo esc_html((string) rumble_invoice_meta($invoice_id, 'customer_name')); ?><br><?php echo esc_html((string) rumble_invoice_meta($invoice_id, 'customer_email')); ?></p><table><thead><tr><th>Description</th><th>Qty</th><th>Total</th></tr></thead><tbody><?php if ($items): foreach ($items as $item): if (rumble_is_separator($item)): ?><tr><td colspan="3"><strong><?php echo esc_html($item['name']); ?></strong></td></tr><?php continue; endif; ?><tr><td><?php echo esc_html((string) $item['name']); ?></td><td><?php echo esc_html((string) ($item['qty'] ?? 0)); ?></td><td><?php echo wp_kses_post($item['total'] ?? ''); ?></td></tr><?php endforeach; else: ?><tr><td><?php echo nl2br(esc_html((string) rumble_invoice_meta($invoice_id, 'line_name'))); ?></td><td>1</td><td><?php echo wp_kses_post(rumble_invoice_money($total)); ?></td></tr><?php endif; ?></tbody></table><p class="total">Balance Due: <?php echo wp_kses_post(rumble_invoice_money($balance)); ?></p><p><strong>Terms:</strong> Payment is due upon receipt. Production begins after the required payment is received.</p><div class="actions"><a class="button" href="<?php echo esc_url($pdf_url); ?>" target="_blank">View PDF</a></div><?php if (rumble_invoice_pending_payment($invoice_id)): ?><p class="payment">Your card payment is under review. Please contact The Bear Traxs before making another payment.</p><?php elseif ($balance > 0): ?><form class="payment" method="post" action="<?php echo esc_url(home_url('/')); ?>"><input type="hidden" name="rumble_invoice_pay" value="<?php echo esc_attr($token); ?>"><h2>Pay Now</h2><?php if ($total < 200): ?><p>Invoices under $200 must be paid in full.</p><input type="hidden" name="amount_choice" value="full"><button class="button" type="submit">Pay <?php echo wp_kses_post(rumble_invoice_money($balance)); ?></button><?php else: $deposit = min($balance, round($total * .5, 2)); ?><label><input type="radio" name="amount_choice" value="deposit" checked> Pay 50% deposit: <?php echo wp_kses_post(rumble_invoice_money($deposit)); ?></label><label><input type="radio" name="amount_choice" value="full"> Pay balance in full: <?php echo wp_kses_post(rumble_invoice_money($balance)); ?></label><button class="button" type="submit">Continue to Secure Payment</button><?php endif; ?></form><?php else: ?><p class="payment"><strong>Paid in full.</strong></p><?php endif; ?><?php if ($art_urls): ?><h2>Design</h2><div class="art"><?php foreach ($art_urls as $url): ?><button type="button" data-art-url="<?php echo esc_url($url); ?>"><img src="<?php echo esc_url($url); ?>" alt="View design"></button><?php endforeach; ?></div><?php endif; ?></div></main><script>document.querySelectorAll('[data-art-url]').forEach(function(b){b.onclick=function(){var d=document.createElement('div');d.className='art-dialog';d.innerHTML='<button>Close</button><img alt="Design">';d.querySelector('img').src=b.dataset.artUrl;d.onclick=function(e){if(e.target.tagName==='BUTTON')d.remove()};document.body.appendChild(d)}});</script></body></html>
  <?php
  echo '<script>(function(){var terms=' . wp_json_encode('Terms: ' . rumble_invoice_terms($total)) . ';document.querySelectorAll("p").forEach(function(p){if(p.textContent.indexOf("Terms:")===0)p.textContent=terms});document.querySelectorAll("h2").forEach(function(h){if(h.textContent.trim()==="Design")h.textContent="Designs"});document.querySelectorAll("img[alt=\"View design\"]").forEach(function(i){i.alt="View design"})})();</script>';
}

function rumble_invoice_id_from_token(string $token): int {
  $matches = get_posts(['post_type' => RUMBLE_INVOICE_POST_TYPE, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_rumble_invoice_token', 'meta_value' => $token]);
  return $matches ? (int) $matches[0] : 0;
}

function rumble_invoice_output_pdf(string $token): void {
  $invoice_id = rumble_invoice_id_from_token($token);
  if (!$invoice_id || !function_exists('rumble_workorders_load_pdf') || !rumble_workorders_load_pdf()) { status_header(404); echo 'Invoice PDF is unavailable.'; return; }
  $items = rumble_invoice_public_items($invoice_id);
  $pdf = new TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
  $pdf->SetCreator('Rumble'); $pdf->SetAuthor('The Bear Traxs'); $pdf->SetTitle('Invoice #' . $invoice_id);
  $pdf->SetMargins(12, 12, 12); $pdf->setPrintHeader(false); $pdf->setPrintFooter(false); $pdf->AddPage();
  $pdf->SetFont('helvetica', 'B', 18); $pdf->Cell(0, 8, 'The Bear Traxs', 0, 1, 'L');
  $pdf->SetFont('helvetica', '', 10); $pdf->Cell(0, 6, implode(' | ', rumble_store_address_lines()) . ' | ' . rumble_store_phone(), 0, 1, 'L');
  $logo = function_exists('rumble_logo_url') ? rumble_logo_url() : '';
  if ($logo !== '') { try { @$pdf->Image($logo, $pdf->getPageWidth() - 42, 12, 30, 30); } catch (Throwable $e) {} }
  $pdf->SetXY(120, 48); $pdf->SetFont('helvetica', 'B', 16); $pdf->Cell(56, 8, 'INVOICE #' . $invoice_id, 0, 1, 'R');
  $pdf->SetY(42);
  $pdf->SetFont('helvetica', '', 10); $pdf->MultiCell(0, 6, 'Bill To: ' . rumble_workorders_pdf_text((string) rumble_invoice_meta($invoice_id, 'customer_name')) . "\n" . rumble_workorders_pdf_text((string) rumble_invoice_meta($invoice_id, 'customer_email')), 0, 'L');
  $pdf->Ln(4); $pdf->SetFont('helvetica', 'B', 9); $pdf->Cell(105, 7, 'Description', 1, 0, 'L'); $pdf->Cell(25, 7, 'Qty', 1, 0, 'C'); $pdf->Cell(46, 7, 'Total', 1, 1, 'R'); $pdf->SetFont('helvetica', '', 9);
  if ($items) foreach ($items as $item) { if (rumble_is_separator($item)) { rumble_workorders_render_separator($pdf, 176, $item['name']); $pdf->SetFont('helvetica', '', 10); continue; } $pdf->Cell(105, 7, rumble_workorders_pdf_text((string) $item['name']), 1, 0, 'L'); $pdf->Cell(25, 7, (string) ($item['qty'] ?? ''), 1, 0, 'C'); $pdf->Cell(46, 7, rumble_invoice_plain_money(rumble_invoice_item_total($item['total'] ?? 0)), 1, 1, 'R'); }
  else { $pdf->Cell(130, 7, rumble_workorders_pdf_text((string) rumble_invoice_meta($invoice_id, 'line_name')), 1, 0, 'L'); $pdf->Cell(46, 7, rumble_invoice_plain_money(rumble_invoice_meta($invoice_id, 'total', 0)), 1, 1, 'R'); }
  $total = (float) rumble_invoice_meta($invoice_id, 'total', 0); $pdf->SetFont('helvetica', 'B', 11); $pdf->Cell(130, 9, 'Total', 1, 0, 'R'); $pdf->Cell(46, 9, rumble_invoice_plain_money($total), 1, 1, 'R');
  $pdf->Ln(5); $pdf->SetFont('helvetica', '', 9); $pdf->MultiCell(0, 5, 'Terms: ' . rumble_invoice_terms($total), 0, 'L');
  $art_urls = rumble_invoice_public_art_urls($invoice_id); if ($art_urls) { $pdf->Ln(4); $pdf->SetFont('helvetica', 'B', 11); $pdf->Cell(0, 7, 'Designs', 0, 1, 'L'); foreach ($art_urls as $url) { if ($pdf->GetY() > 220) $pdf->AddPage(); try { $image = function_exists('rumble_workorders_fetch_art_image_result') ? rumble_workorders_fetch_art_image_result(['url' => $url]) : ['path' => $url]; if (!empty($image['path'])) { @$pdf->Image($image['path'], 20, $pdf->GetY(), 70, 70, '', '', '', true); if (strpos($image['path'], sys_get_temp_dir()) === 0) @unlink($image['path']); $pdf->Ln(74); } } catch (Throwable $e) {} } }
  $pdf->Output('rumble-invoice-' . $invoice_id . '.pdf', 'I'); exit;
}

function rumble_invoice_begin_payment(string $token, string $choice): void {
  $invoice_id = rumble_invoice_id_from_token($token); if (!$invoice_id || !function_exists('wc_create_order')) { status_header(404); echo 'Invoice not found.'; return; }
  if (rumble_invoice_pending_payment($invoice_id)) wp_die('A card payment is under review. Please contact The Bear Traxs before paying again.');
  $total = (float) rumble_invoice_meta($invoice_id, 'total', 0); $balance = max(0, $total - rumble_invoice_payment_total($invoice_id));
  if ($balance <= 0) { wp_safe_redirect(add_query_arg('rumble_invoice_view', rawurlencode($token), home_url('/'))); exit; }
  $amount = $total < 200 || $choice !== 'deposit' ? $balance : min($balance, round($total * .5, 2));
  $existing = wc_get_orders(['limit' => 1, 'status' => 'pending', 'meta_key' => '_rumble_invoice_payment_signature', 'meta_value' => $invoice_id . ':' . number_format($amount, 2, '.', '')]);
  if ($existing) { wp_safe_redirect($existing[0]->get_checkout_payment_url()); exit; }
  $payment = rumble_invoice_create_payment_order($invoice_id, $amount, $choice);
  if (is_wp_error($payment)) { wp_die('Unable to start payment. Please try again.'); }
  wp_safe_redirect($payment->get_checkout_payment_url()); exit;
}

function rumble_invoice_create_payment_order(int $invoice_id, float $amount, string $choice) {
  $payment = wc_create_order(); if (is_wp_error($payment)) return $payment; $fee = new WC_Order_Item_Fee(); $fee->set_name('Rumble Invoice #' . $invoice_id . ($choice === 'deposit' ? ' 50% Deposit' : ' Payment')); $fee->set_total($amount); $fee->set_tax_status('none'); $payment->add_item($fee);
  $source_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0)); $source = $source_id ? wc_get_order($source_id) : false;
  if ($source instanceof WC_Order) $payment->set_address($source->get_address('billing'), 'billing'); else $payment->set_billing_email((string) rumble_invoice_meta($invoice_id, 'customer_email'));
  $payment->update_meta_data('_rumble_invoice_payment_for', $invoice_id); $payment->update_meta_data('_rumble_invoice_payment_choice', $choice); $payment->update_meta_data('_rumble_invoice_payment_signature', ($choice === 'staff' ? 'staff:' : '') . $invoice_id . ':' . number_format($amount, 2, '.', '')); $payment->calculate_totals(false); $payment->save();
  return $payment;
}

function rumble_invoice_record_payment(int $payment_order_id): void {
  $payment = wc_get_order($payment_order_id); if (!$payment instanceof WC_Order) return; $invoice_id = absint($payment->get_meta('_rumble_invoice_payment_for')); if (!$invoice_id || $payment->get_meta('_rumble_invoice_payment_noted')) return;
  $message = 'Payment of ' . wp_strip_all_tags($payment->get_formatted_order_total()) . ' received through Rumble.';
  if ($payment->get_meta('_rumble_invoice_received_by')) {
    $message = 'Debit/Credit Card payment of ' . rumble_invoice_plain_money($payment->get_total()) . ' received on ' . current_time('Y-m-d') . ' by ' . $payment->get_meta('_rumble_invoice_received_by_name') . '. Transaction ID: ' . $payment->get_transaction_id() . '.';
    $private_note = (string) $payment->get_meta('_rumble_invoice_payment_private_note');
    if ($private_note !== '') $message .= ' ' . $private_note;
    $note_id = rumble_invoice_add_note($invoice_id, $message, false);
    if ($note_id) wp_update_comment(['comment_ID' => $note_id, 'user_id' => (int) $payment->get_meta('_rumble_invoice_received_by'), 'comment_author' => (string) $payment->get_meta('_rumble_invoice_received_by_name')]);
  } else {
    rumble_invoice_add_system_note($invoice_id, $message);
  }
  if (rumble_invoice_is_paid($invoice_id)) {
    rumble_invoice_mark_paid($invoice_id);
  } else {
    update_post_meta($invoice_id, '_rumble_invoice_status', 'Partially Paid');
    delete_post_meta($invoice_id, '_rumble_invoice_paid_at');
  }
  rumble_invoice_advance_paid_order($invoice_id);
  rumble_invoice_note_linked_order($invoice_id, 'payment'); $payment->update_meta_data('_rumble_invoice_payment_noted', current_time('mysql')); $payment->save();
}
add_action('woocommerce_payment_complete', 'rumble_invoice_record_payment');
add_action('woocommerce_order_status_processing', 'rumble_invoice_record_payment');
add_action('woocommerce_order_status_completed', 'rumble_invoice_record_payment');
add_action('woocommerce_payment_complete', 'rumble_invoice_sync_linked_order_paid_status');
add_action('woocommerce_order_status_processing', 'rumble_invoice_sync_linked_order_paid_status');
add_action('woocommerce_order_status_completed', 'rumble_invoice_sync_linked_order_paid_status');

add_filter('body_class', function(array $classes): array {
  if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-received')) return $classes;
  $order_id = absint(get_query_var('order-received')); $order = $order_id ? wc_get_order($order_id) : false;
  if ($order instanceof WC_Order && absint($order->get_meta('_rumble_invoice_payment_for'))) $classes[] = 'rumble-invoice-payment-received';
  return $classes;
});

function rumble_invoice_render_payment_confirmation($payment_order_id): void {
  $payment = wc_get_order($payment_order_id); if (!$payment instanceof WC_Order) return;
  $invoice_id = absint($payment->get_meta('_rumble_invoice_payment_for')); if (!$invoice_id) return;
  $token = (string) rumble_invoice_meta($invoice_id, 'token');
  $invoice_url = $token !== '' ? add_query_arg('rumble_invoice_view', rawurlencode($token), home_url('/')) : home_url('/');
  $paid = $payment->is_paid() && $payment->get_meta('_authnet_charge_captured') !== 'no';
  $deposit = $payment->get_meta('_rumble_invoice_payment_choice') === 'deposit';
  $closed = $payment->has_status(['failed', 'cancelled', 'refunded']);
  $heading = $paid ? ($deposit ? 'Deposit Received' : 'Payment Received') : ($closed ? 'Payment Not Completed' : 'Payment Awaiting Confirmation');
  ?><section class="rumble-payment-success" role="status"><p class="rumble-payment-success__eyebrow">Rumble Invoice #<?php echo esc_html((string) $invoice_id); ?></p><h1><?php echo esc_html($heading); ?></h1>
  <?php if ($paid):
    $balance = max(0, (float) rumble_invoice_meta($invoice_id, 'total', 0) - rumble_invoice_payment_total($invoice_id)); ?>
    <p>Your <?php echo $deposit ? 'deposit' : 'payment'; ?> of <strong><?php echo wp_kses_post($payment->get_formatted_order_total()); ?></strong> was received successfully.</p>
    <p><strong><?php echo $balance > 0 ? 'Remaining balance: ' . esc_html(rumble_invoice_plain_money($balance)) : 'Your invoice is paid in full.'; ?></strong></p>
    <p>Thank you. We will continue processing your order. You do not need to submit this payment again.</p>
    <?php if ($payment->get_meta('_rumble_receipt_sent_at')): ?><p>A payment receipt has been emailed to you.</p><?php else: ?><p>Your payment is confirmed even if your receipt email has not arrived. Please keep this confirmation for your records.</p><?php endif; ?>
  <?php else: ?>
    <p><?php echo $closed ? 'This payment is not recorded as successful. Please contact The Bear Traxs for help before trying again.' : 'We have not yet received confirmation of your payment. Please do not pay again while it is being checked. Refresh this page to check the status, or contact The Bear Traxs for help.'; ?></p>
  <?php endif; ?>
  <a href="<?php echo esc_url($invoice_url); ?>">View Invoice</a></section><?php
}
add_action('woocommerce_thankyou', 'rumble_invoice_render_payment_confirmation', 5);

add_action('wp_head', function(){
  if (!function_exists('is_wc_endpoint_url') || (!is_wc_endpoint_url('order-pay') && !is_wc_endpoint_url('order-received'))) return;
  echo '<style>#wpadminbar,.btx-site-header,.checkout-page-title,.checkout-breadcrumbs,.masthead,.top-bar{display:none!important}html{margin-top:0!important}body.woocommerce-order-pay,body.rumble-invoice-payment-received{background:#eef2f6!important;color:#18212f;padding-top:0!important}.woocommerce-order-pay #page,.woocommerce-order-pay .wf-wrap,.woocommerce-order-pay #main,.rumble-invoice-payment-received #page,.rumble-invoice-payment-received .wf-wrap,.rumble-invoice-payment-received #main{padding-top:0!important;margin-top:0!important}.woocommerce-order-pay .woocommerce,.rumble-invoice-payment-received .woocommerce{max-width:760px;margin:32px auto;padding:26px;background:#fff;border:1px solid #d9e0e8;border-radius:10px;box-shadow:0 12px 30px rgba(15,23,42,.1)}.woocommerce-order-pay .woocommerce form:before{content:"Rumble Secure Payment";display:block;margin:0 0 24px;padding:18px 20px;background:#0e243c;color:#fff;font-size:24px;font-weight:800;border-radius:8px}.woocommerce-order-pay .woocommerce a,.rumble-payment-success a{color:#174ea6}.rumble-payment-success{padding:28px;background:#fff;border-radius:8px}.rumble-payment-success__eyebrow{margin:0 0 8px;color:#607086;font-weight:800;text-transform:uppercase}.rumble-payment-success h1{margin:0 0 14px;font-size:30px}.rumble-payment-success a{display:inline-block;margin-top:14px;padding:12px 16px;background:#174ea6;color:#fff!important;border-radius:7px;text-decoration:none;font-weight:800}@media(max-width:700px){.woocommerce-order-pay .woocommerce,.rumble-invoice-payment-received .woocommerce{margin:0;border:0;border-radius:0;padding:18px}.woocommerce-order-pay .woocommerce form:before{margin:0 0 18px;border-radius:0}.rumble-payment-success{padding:8px 0}}</style>';
});

function rumble_render_invoices_screen(): void {
  if (rumble_invoices_use_freshbooks()) {
    echo '<section class="rumble-hero"><div><h1>Invoices</h1><p>FreshBooks is enabled. Rumble invoice accounting is disabled.</p></div></section>';
    return;
  }
  $sync_errors = rumble_invoice_check_pending_payments();
  if ($sync_errors) echo '<p class="rumble-panel" role="status">Could not confirm Authorize.Net status for invoice(s) ' . esc_html(implode(', ', $sync_errors)) . '. Saved payment statuses were kept. Reopen Invoices to retry.</p>';
  $invoice_id = absint($_GET['invoice_id'] ?? 0);
  if ($invoice_id) {
    rumble_render_invoice_detail_screen($invoice_id);
    return;
  }
  $filters = rumble_invoice_filters(wp_unslash($_GET));
  $search_term = sanitize_text_field(wp_unslash($_GET['q'] ?? ''));
  $show_results = $search_term !== '';
  $search_filters = isset($_GET['invoice_filters']) ? $filters : null;
  $rows = $show_results ? rumble_invoice_search_rows($search_term, $search_filters) : rumble_invoice_rows($filters);
  $result_count = count($rows);
  $page = min(max(1, absint($_GET['search_page'] ?? 1)), max(1, (int) ceil($result_count / 30)));
  if ($show_results) $rows = array_slice($rows, ($page - 1) * 30, 30);
  ?>
  <section class="rumble-hero"><div><h1>Invoices</h1></div></section>
  <section class="rumble-panel rumble-repeats-screen">
    <div class="rumble-section-head"><h2>Search Invoices</h2></div>
    <div class="rumble-repeat-search">
      <label><span class="screen-reader-text">Search invoices</span><input class="rumble-filter-input" type="search" value="<?php echo esc_attr($search_term); ?>" placeholder="Search invoices: number, customer, email, descriptions, notes..." autocomplete="off" data-rumble-search data-rumble-search-action="rumble_invoice_search" aria-expanded="false" aria-controls="rumble-invoice-search-results"></label>
      <div class="rumble-repeat-results rumble-search-results" id="rumble-invoice-search-results" hidden><table><thead><tr><th>Invoice</th><th>Customer</th><th>Total</th><th>Status</th><th>Created</th></tr></thead><tbody></tbody></table></div>
    </div>
    <p>Enter at least 2 characters. Searches all invoice dates and payment statuses unless you apply the filters below.</p>
    <?php if ($show_results): ?><p><?php echo esc_html($result_count . ' invoices matching “' . $search_term . '”'); ?></p><?php endif; ?>
  </section>
  <form class="rumble-report-filter rumble-invoice-filters" method="get" action="<?php echo esc_url(home_url('/rumble/invoice/')); ?>">
    <?php if ($show_results): ?><input type="hidden" name="q" value="<?php echo esc_attr($search_term); ?>"><?php endif; ?>
    <input type="hidden" name="invoice_filters" value="1">
    <div class="rumble-invoice-filter-field"><span class="rumble-invoice-filter-label">Status</span><details class="rumble-status-dropdown"><summary class="rumble-filter-input"><?php echo esc_html(implode(', ', array_map(function($status){return $status === 'paid' ? 'Paid' : 'Not Paid';}, $filters['statuses'])) ?: 'None selected'); ?></summary><div>
      <?php foreach (['paid' => 'Paid', 'not-paid' => 'Not Paid'] as $value => $label): ?><label><input type="checkbox" name="payment_status[]" value="<?php echo esc_attr($value); ?>" <?php checked(in_array($value, $filters['statuses'], true)); ?>> <?php echo esc_html($label); ?></label><?php endforeach; ?>
    </div></details></div>
    <label class="rumble-invoice-filter-field"><span class="rumble-invoice-filter-label">Invoice date from</span><input class="rumble-filter-input" type="date" name="from" value="<?php echo esc_attr($filters['from']); ?>" required></label>
    <label class="rumble-invoice-filter-field"><span class="rumble-invoice-filter-label">To</span><input class="rumble-filter-input" type="date" name="to" value="<?php echo esc_attr($filters['to']); ?>" required></label>
    <div class="rumble-invoice-filter-actions"><button class="rumble-filter-button" type="submit">Apply</button><a class="rumble-filter-button" href="<?php echo esc_url(home_url('/rumble/invoice/')); ?>">Reset</a></div>
  </form>
  <section class="rumble-panel rumble-status-detail-screen"><div class="rumble-section-head"><div><p class="rumble-eyebrow">Accounts receivable</p><h2><?php echo esc_html((string) $result_count); ?> <?php echo $result_count === 1 ? 'invoice' : 'invoices'; ?></h2></div><?php if (rumble_invoices_current_user_can_access()): ?><a class="rumble-edit-order-link" href="<?php echo esc_url(add_query_arg('invoice_new', '1', home_url('/rumble/invoice/'))); ?>">New Invoice</a><?php endif; ?></div>
  <?php if (rumble_invoices_current_user_can_access() && !empty($_GET['invoice_new'])): rumble_render_invoice_form(); endif; ?>
  <div class="rumble-status-table-wrap"><table class="rumble-status-table"><thead><tr><th>Customer</th><th>Invoice</th><th>Created</th><th>Sent</th><th>Viewed</th><th>Status</th></tr></thead><tbody>
  <?php if (!$rows): ?><tr><td colspan="6">No invoices match your search or filters.</td></tr><?php endif; ?>
  <?php foreach ($rows as $invoice): $id = (int) $invoice->ID; $url = add_query_arg('invoice_id', $id, home_url('/rumble/invoice/')); $total = (float) rumble_invoice_meta($id, 'total', 0); $paid = rumble_invoice_is_paid($id); ?>
    <tr class="<?php echo $paid ? 'is-paid' : 'is-waiting'; ?>" data-rumble-row-url="<?php echo esc_url($url); ?>" tabindex="0"><td><strong><?php echo esc_html((string) rumble_invoice_meta($id, 'customer_name')); ?></strong><span>Invoice #<?php echo esc_html((string) $id); ?></span></td><td><strong><?php echo esc_html(rumble_invoice_plain_money($total)); ?></strong><span><?php echo esc_html(rumble_invoice_payment_label($id)); ?><?php if (rumble_invoice_meta($id, 'order_id', '')): ?> · Order #<?php echo esc_html((string) rumble_invoice_meta($id, 'order_id')); ?><?php endif; ?></span></td><td><?php echo esc_html(get_the_date('M j', $invoice)); ?></td><td><?php echo esc_html((string) rumble_invoice_meta($id, 'sent_at', 'Not sent')); ?></td><td><?php echo esc_html((string) rumble_invoice_meta($id, 'viewed_at', 'Not viewed')); ?></td><td><strong><?php echo $paid ? 'Paid' : 'Not Paid'; ?></strong></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php if ($show_results && $result_count > 30): ?>
    <nav aria-label="Invoice search result pages"><?php echo paginate_links([
      'base' => str_replace('999999999', '%#%', add_query_arg(array_merge($search_filters === null ? [] : ['invoice_filters' => 1, 'from' => $filters['from'], 'to' => $filters['to'], 'payment_status' => $filters['statuses']], ['q' => $search_term, 'search_page' => 999999999]), home_url('/rumble/invoice/'))),
      'format' => '', 'current' => $page, 'total' => (int) ceil($result_count / 30),
    ]); ?></nav>
  <?php endif; ?></section>
  <?php
}

function rumble_render_invoice_detail_screen(int $invoice_id): void {
  $invoice = get_post($invoice_id);
  if (!$invoice || $invoice->post_type !== RUMBLE_INVOICE_POST_TYPE || $invoice->post_status === 'trash') { echo '<section class="rumble-panel"><p>Invoice not found.</p></section>'; return; }
  $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
  $order = $order_id ? wc_get_order($order_id) : false;
  $locked = $order_id > 0;
  $can_edit = rumble_invoices_current_user_can_access();
  if (rumble_invoices_current_user_can_access() && $order instanceof WC_Order && !empty($_GET['edit_billing'])) {
    rumble_render_invoice_billing_form($invoice_id, $order);
    return;
  }
  $created = get_the_date('m/d/Y', $invoice);
  $payload = $order instanceof WC_Order ? json_decode((string) $order->get_meta('_rumble_new_order_payload'), true) : [];
  $payload = is_array($payload) ? $payload : [];
  $items = $order instanceof WC_Order ? rumble_job_detail_items($order, $payload) : [];
  $sales_tax_total = $order instanceof WC_Order ? rumble_job_detail_sales_tax_total($order, $payload) : 0;
  $subtotal_minus_tax = $order instanceof WC_Order ? max(0, (float) $order->get_total() - $sales_tax_total) : 0;
  $shipping_total = $order instanceof WC_Order ? (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() : 0;
  $total_garments = array_sum(array_map(function($item){ return absint($item['qty'] ?? 0); }, $items));
  $company = $order instanceof WC_Order ? rumble_clean($order->get_billing_company() ?: ($payload['company'] ?? '')) : '';
  $first_name = $order instanceof WC_Order ? rumble_clean($order->get_billing_first_name() ?: ($payload['buyer_first'] ?? '')) : '';
  $last_name = $order instanceof WC_Order ? rumble_clean($order->get_billing_last_name() ?: ($payload['buyer_last'] ?? '')) : '';
  $job_name = $order instanceof WC_Order ? rumble_job_detail_job_name($order, $payload) : '';
  ?>
  <section class="rumble-hero"><div><h1><?php echo esc_html((string) rumble_invoice_meta($invoice_id, 'customer_name')); ?></h1><?php if ($job_name !== ''): ?><p class="rumble-hero-job-name"><?php echo esc_html($job_name); ?></p><?php endif; ?></div></section>
  <section class="rumble-panel rumble-job-detail-screen"><div class="rumble-section-head"><div><p class="rumble-eyebrow">Invoice #<?php echo esc_html((string) $invoice_id); ?></p></div><div class="rumble-status-form"><?php if ($can_edit && !rumble_invoice_pending_payment($invoice_id) && !rumble_invoice_is_paid($invoice_id) && (float) rumble_invoice_meta($invoice_id, 'total', 0) > 0): ?><button type="button" data-rumble-receive-payment>Receive Payment</button><?php endif; ?><?php if ($order instanceof WC_Order): ?><a class="rumble-edit-order-link" href="<?php echo esc_url(rumble_job_details_url($order->get_id())); ?>">Go to Order</a><?php endif; ?><button type="button" <?php disabled(!$can_edit); ?> data-rumble-send-invoice data-rumble-invoice-id="<?php echo esc_attr((string) $invoice_id); ?>">Send Invoice</button><?php if (rumble_invoice_reporting_current_user_can_access()): ?><button type="button" data-rumble-delete-invoice data-rumble-invoice-id="<?php echo esc_attr((string) $invoice_id); ?>">Delete Invoice</button><?php endif; ?><?php if (!$locked && $can_edit): ?><a class="rumble-edit-order-link" href="<?php echo esc_url(add_query_arg(['invoice_id' => $invoice_id, 'edit' => 1], home_url('/rumble/invoice/'))); ?>">Edit</a><a class="rumble-edit-order-link" href="<?php echo esc_url(add_query_arg(['invoice_id' => $invoice_id, 'edit' => 1], home_url('/rumble/invoice/'))); ?>">Update</a><?php endif; ?></div></div>
  <?php if (rumble_invoices_current_user_can_access() && !$locked && !empty($_GET['edit'])) { rumble_render_invoice_form($invoice_id); return; } ?>
  <div class="rumble-detail-grid"><div class="rumble-detail-main"><div class="rumble-detail-quick"><div><span>Invoice Date</span><strong><?php echo esc_html($created); ?></strong></div><div><span>Terms</span><strong><?php echo esc_html(rumble_invoice_terms((float) rumble_invoice_meta($invoice_id, 'total', 0))); ?></strong></div><div class="rumble-invoice-amount"><span>Amount</span><strong><?php echo esc_html(rumble_invoice_plain_money(rumble_invoice_meta($invoice_id, 'total', 0))); ?></strong><?php $received = rumble_invoice_payment_total($invoice_id); $balance = max(0, round((float) rumble_invoice_meta($invoice_id, 'total', 0) - $received, wc_get_price_decimals())); ?><small>Paid: <?php echo esc_html(rumble_invoice_plain_money($received)); ?></small><small>Balance due: <?php echo esc_html(rumble_invoice_plain_money($balance)); ?></small></div></div><div class="rumble-detail-card"><h3>Items</h3><?php if ($order instanceof WC_Order): ?><div class="rumble-detail-items rumble-detail-items-grid"><div class="rumble-detail-items-row rumble-detail-items-head"><span>Vendor</span><span>Item Code</span><span>Description</span><span>Design</span><span>Color</span><span>XS</span><span>S</span><span>M</span><span>L</span><span>XL</span><span>Other</span><span>Decor Method</span><span>Price Each</span><span>Sales Tax</span><span>Total</span></div><?php foreach ($items as $item): if (rumble_is_separator($item)): ?><div class="rumble-detail-items-row rumble-separator-heading"><strong><?php echo esc_html($item['name']); ?></strong></div><?php continue; endif; ?><div class="rumble-detail-items-row"><span><?php echo esc_html($item['vendor'] ?: '-'); ?></span><span><?php echo esc_html($item['item_code'] ?: '-'); ?></span><span><?php echo esc_html($item['name']); ?></span><span><?php echo rumble_render_art_links($item['art_links'] ?? []); ?></span><span><?php echo esc_html($item['color'] ?: '-'); ?></span><span><?php echo esc_html($item['xs'] ?: '-'); ?></span><span><?php echo esc_html($item['s'] ?: '-'); ?></span><span><?php echo esc_html($item['m'] ?: '-'); ?></span><span><?php echo esc_html($item['l'] ?: '-'); ?></span><span><?php echo esc_html($item['xl'] ?: '-'); ?></span><span><?php echo esc_html($item['other'] ?: '-'); ?></span><span><?php echo esc_html($item['method'] ?: '-'); ?></span><span><?php echo esc_html(rumble_job_detail_plain_text_price($item['price_each'] ?? '')); ?></span><span><?php echo esc_html($item['sales_tax'] ?: 'N'); ?></span><span><?php echo wp_kses_post($item['total']); ?></span></div><?php endforeach; ?><div class="rumble-detail-items-summary-row is-subtotal"><span></span><span></span><span>Sub Total: <?php echo wp_kses_post(wc_price($subtotal_minus_tax, ['currency' => $order->get_currency()])); ?></span></div><?php if ($sales_tax_total > 0): ?><div class="rumble-detail-items-summary-row is-subtotal"><span></span><span></span><span>Tax: <?php echo wp_kses_post(wc_price($sales_tax_total, ['currency' => $order->get_currency()])); ?></span></div><?php endif; ?><?php if ($shipping_total > 0): ?><div class="rumble-detail-items-summary-row is-subtotal"><span></span><span></span><span>Shipping: <?php echo wp_kses_post(wc_price($shipping_total, ['currency' => $order->get_currency()])); ?></span></div><?php endif; ?><div class="rumble-detail-items-summary-row is-total"><span></span><span>Total Pieces: <?php echo esc_html((string) $total_garments); ?></span><span>Total: <?php echo wp_kses_post($order->get_formatted_order_total()); ?></span></div></div><?php else: ?><p><?php echo nl2br(esc_html((string) rumble_invoice_meta($invoice_id, 'line_name'))); ?>: <?php echo wp_kses_post(rumble_invoice_money(rumble_invoice_meta($invoice_id, 'total', 0))); ?></p><?php endif; ?></div><div class="rumble-detail-card"><h3>Notes</h3><p><strong>Customer Notes</strong><br><?php echo nl2br(esc_html((string) rumble_invoice_meta($invoice_id, 'customer_notes', 'None'))); ?></p><p><strong>Private Notes</strong><br><?php echo nl2br(esc_html((string) rumble_invoice_meta($invoice_id, 'private_notes', 'None'))); ?></p></div></div><div class="rumble-detail-side-stack"><aside class="rumble-detail-side"><h3>Customer</h3><dl><dt>Company</dt><dd><?php echo esc_html($company ?: '-'); ?></dd><dt>Job Name</dt><dd><?php echo esc_html($job_name ?: '-'); ?></dd><dt>First Name</dt><dd><?php echo esc_html($first_name ?: '-'); ?></dd><dt>Last Name</dt><dd><?php echo esc_html($last_name ?: '-'); ?></dd><dt>Phone</dt><dd><?php echo rumble_customer_phone_html($order instanceof WC_Order ? $order->get_billing_phone() : ''); ?></dd><dt>Opted to receive text updates</dt><dd><?php echo rumble_order_has_sms_consent($order) ? 'Yes' : 'No'; ?></dd><dt>Email</dt><dd><?php echo esc_html((string) rumble_invoice_meta($invoice_id, 'customer_email')); ?></dd><?php if ($order instanceof WC_Order): ?><dt>Billing</dt><dd><?php echo esc_html(rumble_order_address_one_line($order, 'billing') ?: '-'); ?></dd><dt>Shipping</dt><dd><?php echo esc_html(rumble_order_address_one_line($order, 'shipping') ?: '-'); ?></dd><?php endif; ?><dt>Total</dt><dd><?php echo wp_kses_post(rumble_invoice_money(rumble_invoice_meta($invoice_id, 'total', 0))); ?></dd></dl><?php if ($order instanceof WC_Order && $can_edit): ?>
  <a class="rumble-edit-order-link" href="<?php echo esc_url(add_query_arg(['invoice_id' => $invoice_id, 'edit_billing' => 1], home_url('/rumble/invoice/'))); ?>">Edit Customer Info</a>
  <?php endif; ?></aside></div></div></section>
  <?php
  rumble_render_invoice_payments($invoice_id);
  rumble_render_invoice_notes_panel($invoice_id);
}

function rumble_render_invoice_notes_panel(int $invoice_id): void {
  $notes = rumble_invoice_notes($invoice_id);
  ?>
  <section class="rumble-panel rumble-invoice-notes-panel"><div class="rumble-detail-card"><h3>Notes</h3><?php if (rumble_invoices_current_user_can_access()): ?><form class="rumble-note-form" data-rumble-invoice-id="<?php echo esc_attr((string) $invoice_id); ?>"><textarea name="note" rows="3" placeholder="Add a note"></textarea><div><select name="note_type" aria-label="Note type"><option value="private" selected>Private note</option><option value="customer">Customer note</option></select><button type="submit">Add Note</button></div></form><?php endif; ?><div class="rumble-note-list" data-rumble-note-list><?php foreach ($notes as $note): rumble_render_invoice_note($note); endforeach; ?><?php if (!$notes): ?><p class="rumble-note-empty">No notes yet.</p><?php endif; ?></div></div></section>
  <?php
}

function rumble_render_invoice_form(int $invoice_id = 0): void {
  $editing = $invoice_id > 0;
  ?>
  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="rumble-panel" style="margin-bottom:20px">
    <?php wp_nonce_field('rumble_invoice_save'); ?><input type="hidden" name="action" value="rumble_invoice_save"><input type="hidden" name="invoice_id" value="<?php echo esc_attr((string) $invoice_id); ?>">
    <h2><?php echo $editing ? 'Edit Invoice' : 'New Invoice'; ?></h2><p>Standalone invoices can be edited. An invoice linked to an order is generated from that order and is read-only.</p>
    <p><label>Customer name <input required name="customer_name" type="text" value="<?php echo esc_attr((string) rumble_invoice_meta($invoice_id, 'customer_name')); ?>"></label></p><?php rumble_render_email_fields((string) (rumble_invoice_meta($invoice_id, 'customer_emails') ?: rumble_invoice_meta($invoice_id, 'customer_email')), 'customer_email', true); ?>
    <p><label>Line description <input required name="line_name" type="text" value="<?php echo esc_attr((string) rumble_invoice_meta($invoice_id, 'line_name')); ?>"></label> <label>Amount <input required name="amount" type="number" min="0" step="0.01" value="<?php echo esc_attr((string) rumble_invoice_meta($invoice_id, 'total')); ?>"></label></p>
    <p><label>Customer notes <textarea name="customer_notes"><?php echo esc_textarea((string) rumble_invoice_meta($invoice_id, 'customer_notes')); ?></textarea></label></p><p><label>Private notes <textarea name="private_notes"><?php echo esc_textarea((string) rumble_invoice_meta($invoice_id, 'private_notes')); ?></textarea></label></p>
    <button type="submit"><?php echo $editing ? 'Save Invoice' : 'Create Invoice'; ?></button>
  </form>
  <?php
}

function rumble_invoice_save(): void {
  if (!rumble_invoices_current_user_can_access()) wp_die('Unauthorized.', '', ['response' => 403]);
  check_admin_referer('rumble_invoice_save');
  $name = sanitize_text_field($_POST['customer_name'] ?? ''); 
  $email_fields = array_merge([wp_unslash($_POST['customer_email'] ?? '')], (array) wp_unslash($_POST['email_extra'] ?? []));
  foreach ($email_fields as $field) {
    if (!is_string($field)) wp_die('Enter a valid address in each email box.');
  }
  $emails = rumble_email_addresses(implode(', ', array_filter(array_map('trim', $email_fields), 'strlen')));
  if (!$emails) wp_die('Enter a valid address in each email box.');
  $email = $emails[0];
  $amount = (float) ($_POST['amount'] ?? 0); $line = sanitize_text_field($_POST['line_name'] ?? '');
  if ($name === '' || !is_email($email) || $amount <= 0 || $line === '') wp_die('Customer, email, line item, and amount are required.');
  $id = absint($_POST['invoice_id'] ?? 0);
  if ($id && absint(rumble_invoice_meta($id, 'order_id', 0))) wp_die('Invoices linked to orders are read-only.');
  if (!$id) $id = wp_insert_post(['post_type' => RUMBLE_INVOICE_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Invoice for ' . $name]);
  else wp_update_post(['ID' => $id, 'post_title' => 'Invoice for ' . $name]);
  foreach (['customer_name' => $name, 'customer_email' => $email, 'customer_emails' => implode(', ', $emails), 'line_name' => $line, 'total' => $amount, 'status' => 'Draft', 'customer_notes' => sanitize_textarea_field($_POST['customer_notes'] ?? ''), 'private_notes' => sanitize_textarea_field($_POST['private_notes'] ?? '')] as $key => $value) update_post_meta($id, '_rumble_invoice_' . $key, $value);
  if (!get_post_meta($id, '_rumble_invoice_token', true)) update_post_meta($id, '_rumble_invoice_token', wp_generate_password(40, false, false));
  wp_safe_redirect(add_query_arg('invoice_id', $id, home_url('/rumble/invoice/'))); exit;
}
add_action('admin_post_rumble_invoice_save', 'rumble_invoice_save');

/** Reuse an existing invoice; serialize creation across manual and automatic calls. */
function rumble_invoice_ensure_for_order(WC_Order $order) {
  return rumble_invoice_with_lock('create-' . $order->get_id(), function() use ($order) {
    $existing = rumble_invoice_for_order($order->get_id());
    if ($existing) return $existing;
    $customer = trim($order->get_billing_company()) ?: trim($order->get_formatted_billing_full_name());
    $id = wp_insert_post(['post_type' => RUMBLE_INVOICE_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Invoice for ' . $customer,
      'meta_input' => ['_rumble_invoice_order_id' => $order->get_id(), '_rumble_invoice_status' => 'Draft', '_rumble_invoice_token' => wp_generate_password(40, false, false)]], true);
    if (is_wp_error($id)) return $id;
    if (!$id) return new WP_Error('invoice_create', 'Unable to create invoice.');
    rumble_invoice_sync_from_order((int) $id, $order);
    rumble_invoice_add_system_note((int) $id, 'Invoice created from order #' . $order->get_order_number() . '.');
    rumble_invoice_note_linked_order((int) $id, 'created');
    rumble_log_event('create_invoice', 'Invoice #' . $id . ' created for order #' . $order->get_order_number() . '.', [
      'object_type' => 'invoice', 'object_id' => $id, 'allow_system' => true, 'details' => ['order_id' => $order->get_id()],
    ]);
    return (int) $id;
  });
}

/** Connection-scoped locks are released even if a PHP request terminates. */
function rumble_invoice_with_lock(string $key, callable $callback) {
  global $wpdb;
  $name = 'rumble-' . md5($wpdb->prefix . $key);
  if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name)) !== 1) {
    return new WP_Error('invoice_busy', 'This request is already being processed. Please try again shortly.');
  }
  try { return $callback(); }
  finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)); }
}

function rumble_invoice_create_from_order(): void {
  if (!rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) wp_die('Unauthorized.', '', ['response' => 403]);
  check_admin_referer('rumble_invoice_from_order');
  $order = wc_get_order(absint($_POST['order_id'] ?? 0));
  if (!$order instanceof WC_Order || !($order->get_status() === 'pending' || ($order->get_status() === 'waiting-payment' && $order->get_meta('_rumble_quote_accepted_at')))) wp_die('Only orders needing an invoice can create a Rumble invoice.');

  $id = rumble_invoice_ensure_for_order($order);
  if (is_wp_error($id)) wp_die(esc_html($id->get_error_message()));
  rumble_invoice_sync_from_order((int) $id, $order);
  wp_safe_redirect(add_query_arg('invoice_id', $id, home_url('/rumble/invoice/'))); exit;
}
add_action('admin_post_rumble_invoice_from_order', 'rumble_invoice_create_from_order');

function rumble_invoice_update_from_order(): void {
  if (!rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) wp_die('Unauthorized.', '', ['response' => 403]);
  check_admin_referer('rumble_invoice_from_order');
  $order = wc_get_order(absint($_POST['order_id'] ?? 0));
  if (!$order instanceof WC_Order) wp_die('Order not found.', '', ['response' => 404]);
  $invoice_id = rumble_invoice_for_order($order->get_id());
  if (!$invoice_id) wp_die('No Rumble invoice is associated with this order.', '', ['response' => 404]);
  rumble_invoice_sync_from_order($invoice_id, $order);
  rumble_invoice_add_system_note($invoice_id, 'Invoice updated from Order #' . $order->get_order_number() . '.');
  wp_safe_redirect(add_query_arg('invoice_id', $invoice_id, home_url('/rumble/invoice/'))); exit;
}
add_action('admin_post_rumble_invoice_update_from_order', 'rumble_invoice_update_from_order');

// One-time repair for the live order that was invoiced before native invoice
// updates existed. Future linked invoices use the normal update action above.
add_action('init', function(): void {
  if (get_option('rumble_invoice_repair_44574_complete')) return;
  $order = function_exists('wc_get_order') ? wc_get_order(44574) : false;
  $invoice_id = $order instanceof WC_Order ? rumble_invoice_for_order($order->get_id()) : 0;
  if (!$order instanceof WC_Order || !$invoice_id) return;
  rumble_invoice_sync_from_order($invoice_id, $order);
  rumble_invoice_add_system_note($invoice_id, 'Invoice synchronized from Order #44574 during native invoice update repair.');
  update_option('rumble_invoice_repair_44574_complete', '1', false);
}, 99);
