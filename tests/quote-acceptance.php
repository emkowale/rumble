<?php
// Standalone workflow regression tests; no database, live orders, or mail transport.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function current_time($format) { return '2026-09-23 12:00:00'; }
function rumble_clean($value) { return trim((string) $value); }
function wp_strip_all_tags($value) { return strip_tags($value); }
function wp_json_encode($value) { return json_encode($value); }
function absint($value) { return abs((int) $value); }
function sanitize_email($value) { return trim($value); }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function wp_generate_password(...$args) { return str_repeat('a', 40); }
function wp_generate_uuid4() { return uniqid('task', true); }
function home_url($path) { return 'https://example.test' . $path; }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }
function get_current_user_id() { return 0; }
function rumble_setting_employee_name($key, $fallback) { return $fallback; }
function rumble_order_todo_tasks($order) { return json_decode($order->get_meta('_rumble_todo_tasks'), true) ?: []; }
function rumble_log_event($action, $summary, $context) { $GLOBALS['logs'][] = compact('action', 'summary', 'context'); }
function rumble_client_notification_email_html(...$args) { return implode(' ', $args); }
function rumble_wp_mail(...$args) { $GLOBALS['mail'][] = $args; return !$GLOBALS['fail_mail']; }
class WP_Error {
  function __construct(public $code, public $message) {}
  function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
class WC_Order {
  public $meta = [], $notes = [], $status = 'quote', $email = 'customer@example.test';
  function __construct(public $id) {}
  function get_id() { return $this->id; }
  function get_order_number() { return $this->id; }
  function get_meta($key) { return $this->meta[$key] ?? ''; }
  function update_meta_data($key, $value) { $this->meta[$key] = $value; }
  function get_status() { return $this->status; }
  function set_status($status) { $this->status = $status; }
  function get_billing_company() { return 'Customer Company'; }
  function get_formatted_billing_full_name() { return 'Customer Name'; }
  function get_billing_first_name() { return 'Customer'; }
  function get_billing_email() { return $this->email; }
  function get_total() { return 345.67; }
  function get_items($type) { return [new class { function get_name(){return 'Shirt';} function get_quantity(){return 12;} }]; }
  function save() { $GLOBALS['orders'][$this->id] = clone $this; }
  function add_order_note($message, $customer = false, $user = false) {
    $GLOBALS['order_notes'][$this->id][] = compact('message', 'customer');
  }
}
function wc_get_order($id) { return isset($GLOBALS['orders'][$id]) ? clone $GLOBALS['orders'][$id] : false; }
function get_posts($args) {
  foreach ($GLOBALS['posts'] as $id => $post) if (($post['meta'][$args['meta_key']] ?? null) == $args['meta_value']) return [$id];
  return [];
}
function wp_insert_post($data, $error = false) {
  if ($GLOBALS['fail_create']) return new WP_Error('create_failed', 'Database insert failed');
  $id = 1000 + count($GLOBALS['posts']);
  $GLOBALS['posts'][$id] = ['meta' => $data['meta_input'] ?? []];
  return $id;
}
function wp_update_post($data) {}
function get_post_status($id) { return $GLOBALS['posts'][$id]['post_status'] ?? 'publish'; }
function get_post_meta($id, $key, $single) { return $GLOBALS['posts'][$id]['meta'][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['posts'][$id]['meta'][$key] = $value; }
function wp_insert_comment($data) { $GLOBALS['comments'][] = $data; return count($GLOBALS['comments']); }
function update_comment_meta($id, $key, $value) { $GLOBALS['comment_meta'][$id][$key] = $value; }
$wpdb = new class {
  public $prefix = 'test_', $busy = false, $held = 0;
  function prepare($sql, $name) { return $sql; }
  function get_var($sql) {
    if (str_contains($sql, 'GET_LOCK')) { if ($this->busy) return 0; $this->held++; return 1; }
    $this->held--; return 1;
  }
};
require __DIR__ . '/../includes/invoices.php';
require __DIR__ . '/../includes/accept.php';
require __DIR__ . '/../includes/product.php';
function reset_case() {
  foreach (['orders', 'posts', 'logs', 'mail', 'comments', 'comment_meta', 'order_notes'] as $key) $GLOBALS[$key] = [];
  $GLOBALS['fail_mail'] = $GLOBALS['fail_create'] = false;
  $order = new WC_Order(42); $order->save(); return $order;
}
$checks = 0;
function check($value, $message) { global $checks; $checks++; if (!$value) throw new RuntimeException($message); }
$order = reset_case();
check(rumble_accept_order_quote(42) === true, 'Approval succeeds');
$order = wc_get_order(42); $invoice = rumble_invoice_for_order(42);
check($order->status === 'waiting-payment', 'Waiting for Payment');
check($invoice > 0 && $order->get_meta('_rumble_invoice_id') === $invoice, 'Bidirectional invoice link');
check(rumble_invoice_meta($invoice, 'total') === 345.67, 'Invoice total copied');
check(rumble_invoice_meta($invoice, 'line_name') === 'Shirt x 12', 'Invoice items copied');
check(rumble_invoice_meta($invoice, 'status') === 'Sent', 'Successful send recorded');
check(count($GLOBALS['mail']) === 1 && $GLOBALS['mail'][0][0] === 'customer@example.test', 'Customer receives invoice');
check(count(rumble_order_todo_tasks($order)) === 0, 'No invoice or review task');
check(count($GLOBALS['logs']) === 3, 'Acceptance, creation, sending logged');
check(count($GLOBALS['comments']) === 3, 'Invoice creation, approval and send notes');
check(!array_filter($GLOBALS['order_notes'][42], fn($note) => $note['customer']), 'Order notes private');
check(!array_filter($GLOBALS['comment_meta'], fn($meta) => !empty($meta['rumble_customer_note'])), 'Invoice notes private');
$before = serialize([$GLOBALS['logs'], $GLOBALS['mail'], $GLOBALS['posts'], $GLOBALS['comments'], $GLOBALS['order_notes']]);
check(rumble_accept_order_quote(42) === true, 'Repeat approval succeeds');
check($before === serialize([$GLOBALS['logs'], $GLOBALS['mail'], $GLOBALS['posts'], $GLOBALS['comments'], $GLOBALS['order_notes']]), 'Repeat approval has no side effects');
check($wpdb->held === 0, 'Locks released');
$order = reset_case(); $GLOBALS['fail_mail'] = true;
rumble_accept_order_quote(42); $invoice = rumble_invoice_for_order(42);
check(rumble_invoice_meta($invoice, 'status') === 'Draft' && !rumble_invoice_meta($invoice, 'sent_at'), 'Failed send not marked sent');
check(wc_get_order(42)->get_status() === 'waiting-payment', 'Approval survives mail failure');
check(count(rumble_order_todo_tasks(wc_get_order(42))) === 1, 'Failure follow-up task');
check(end($GLOBALS['logs'])['action'] === 'quote_invoice_failed', 'Failure logged');
check(str_contains(end($GLOBALS['comments'])['comment_content'], 'could not be sent'), 'Failure noted on invoice');
$GLOBALS['fail_mail'] = false;
check(!is_wp_error(rumble_invoice_send($invoice)), 'Staff can retry sending existing invoice');
check(count($GLOBALS['posts']) === 1, 'Retry does not duplicate invoice');
$order = reset_case(); $order->email = ''; $order->save(); rumble_accept_order_quote(42);
check(count($GLOBALS['mail']) === 0 && count($GLOBALS['posts']) === 1, 'Missing email creates invoice but does not send');
check((bool) wc_get_order(42)->get_meta('_rumble_quote_invoice_error'), 'Missing email recorded');
$order = reset_case(); $GLOBALS['fail_create'] = true; rumble_accept_order_quote(42);
check(count($GLOBALS['posts']) === 0 && count($GLOBALS['mail']) === 0, 'Creation failure sends nothing');
check((bool) wc_get_order(42)->get_meta('_rumble_quote_accepted_at'), 'Acceptance retained on creation failure');
check(end($GLOBALS['logs'])['action'] === 'quote_invoice_failed', 'Creation failure logged');
$order = reset_case(); $wpdb->busy = true;
check(is_wp_error(rumble_accept_order_quote(42)), 'Concurrent request rejected');
check(wc_get_order(42)->status === 'quote' && !$GLOBALS['posts'], 'Busy request changes nothing');
$wpdb->busy = false;
$order = reset_case(); $order->status = 'completed'; $order->save();
check(is_wp_error(rumble_accept_order_quote(42)), 'Non-quote rejected');
check(wc_get_order(42)->status === 'completed', 'Completed status preserved');
$order = reset_case(); $order->update_meta_data('_rumble_outside_sales', 'Jay'); $order->save(); rumble_accept_order_quote(42);
$tasks = rumble_order_todo_tasks(wc_get_order(42));
check(count($tasks) === 1 && str_contains($tasks[0]['notes'], 'Google Drive'), 'Artwork task preserved');
$order = reset_case(); $invoice = rumble_invoice_ensure_for_order($order); $order->status = 'quote'; $order->save();
rumble_accept_order_quote(42);
check(count($GLOBALS['posts']) === 1 && count($GLOBALS['mail']) === 1, 'Existing draft invoice reused');
$order = reset_case(); $invoice = rumble_invoice_ensure_for_order($order); rumble_invoice_send($invoice); $order->status = 'quote'; $order->save();
rumble_accept_order_quote(42);
check(count($GLOBALS['posts']) === 1 && count($GLOBALS['mail']) === 1, 'Existing sent invoice not resent');
check($wpdb->held === 0, 'Locks released after all outcomes');
$order = reset_case(); $order->status = 'pending'; $order->save();
update_post_meta(900, '_rumble', ['order_id' => 42]);
$result = rumble_accept_quote(900, ['order_id' => 42]);
check(str_contains($result, 'Quote accepted'), 'Legacy linked quote accepted');
check(wc_get_order(42)->status === 'waiting-payment', 'Legacy quote waits for payment');
check(count($GLOBALS['mail']) === 1, 'Legacy invoice sent');
rumble_accept_quote(900, ['order_id' => 42]);
check(count($GLOBALS['mail']) === 1 && count($GLOBALS['orders']) === 1, 'Legacy resubmission does not duplicate order or email');
check(rumble_accept_create_quote_sender_review_approved_quote_todo(wc_get_order(42)) === null, 'Old review helper cannot create tasks');
$order = reset_case();
$order->update_meta_data('_rumble_new_order_payload', json_encode(['email' => 'customer@example.test, accounts@example.test, CUSTOMER@example.test']));
$order->save();
check(rumble_accept_order_quote(42) === true, 'Multi-recipient quote approval succeeds');
check(count($GLOBALS['mail']) === 1 && $GLOBALS['mail'][0][0] === 'CUSTOMER@example.test, accounts@example.test', 'Invoice transport receives every unique recipient');
$order = wc_get_order(42);
$order->update_meta_data('_rumble_new_order_payload', json_encode(['email' => 'customer@example.test,invalid']));
$order->save();
check(is_wp_error(rumble_invoice_send(rumble_invoice_for_order(42))) && count($GLOBALS['mail']) === 1, 'Invalid recipient prevents sending to a partial list');
echo "Passed $checks quote-approval checks. No database or email transport used.\n";

$deleted_invoice=rumble_invoice_for_order(42);
$GLOBALS['posts'][$deleted_invoice]['post_status']='trash';
check(is_wp_error(rumble_invoice_send($deleted_invoice)) && count($GLOBALS['mail']) === 1, 'Deleted invoices cannot be sent');
echo "Deleted invoice delivery blocked.\n";
