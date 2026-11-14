<?php
// Standalone regressions: no WordPress bootstrap, real charges, or customer mail.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; }
function add_filter(...$args) {}
function absint($v) { return abs((int) $v); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_url($v) { return esc_html($v); }
function wp_kses_post($v) { return $v; }
function sanitize_email($v) { return trim($v); }
function is_email($v) { return filter_var($v, FILTER_VALIDATE_EMAIL); }
function home_url($v) { return 'https://example.test' . $v; }
function add_query_arg($k, $v, $url) { return $url . '?' . $k . '=' . $v; }
function current_time($v) { return '2026-09-24 12:00:00'; }
function get_current_user_id() { return 0; }
function wp_insert_comment($v) { return 1; }
function update_comment_meta(...$v) {}
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$key] ?? ''; }
function add_option($key, ...$v) { if (isset($GLOBALS['locks'][$key])) return false; $GLOBALS['locks'][$key] = true; return true; }
function delete_option($key) { unset($GLOBALS['locks'][$key]); }
function wp_next_scheduled($hook, $args) { return $GLOBALS['scheduled'][$args[0]] ?? false; }
function wp_schedule_single_event($time, $hook, $args) { $GLOBALS['scheduled'][$args[0]] = $time; }
function rumble_wp_mail(...$args) { $GLOBALS['mail'][] = $args; return !$GLOBALS['fail_mail']; }
function rumble_mail_send_result($callback) { $sent = $callback(); return ['sent' => $sent, 'error' => $sent ? '' : 'Test mail failure']; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function wc_get_orders($args) { return array_values(array_filter($GLOBALS['orders'], fn($p) => $p->get_meta('_rumble_invoice_payment_for') == $args['meta_value'])); }
function is_wc_endpoint_url($endpoint) { return $endpoint === 'order-received'; }
class WC_Order {
  public $meta = ['_rumble_invoice_payment_for' => 100, '_rumble_invoice_payment_choice' => 'deposit'];
  public $status = 'completed', $total = 250, $transaction = 'test-transaction';
  function __construct(public $id) {}
  function get_id() { return $this->id; }
  function add_order_note($message, $customer = false, $user = false) { $GLOBALS["order_notes"][] = [$this->id, $message, $customer]; }
  function get_meta($key) { return $this->meta[$key] ?? ''; }
  function update_meta_data($key, $value) { $this->meta[$key] = $value; }
  function delete_meta_data($key) { unset($this->meta[$key]); }
  function is_paid() { return in_array($this->status, ['processing', 'completed']); }
  function has_status($v) { return in_array($this->status, (array) $v); }
  function get_date_paid() { return $this->is_paid() ? '2026-09-24' : null; }
  function get_transaction_id() { return $this->transaction; }
  function get_billing_email() { return 'customer@example.test'; }
  function get_total() { return $this->total; }
  function get_formatted_order_total() { return '$' . number_format($this->total, 2); }
  function save() {}
}
require __DIR__ . '/../includes/invoices.php';
function check($ok, $label) { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
function confirmation($id) { ob_start(); rumble_invoice_render_payment_confirmation($id); return ob_get_clean(); }
$GLOBALS['meta'] = ['_rumble_invoice_total' => 500, '_rumble_invoice_token' => 'test-token'];
$GLOBALS['fail_mail'] = false;
$p = $GLOBALS['orders'][1] = new WC_Order(1);
$html = confirmation(1);
check(str_contains($html, 'Deposit Received') && str_contains($html, 'Remaining balance: $250.00'), 'Deposit confirmation and outstanding balance');
check(rumble_invoice_send_card_receipt(1) && count($GLOBALS['mail']) === 1, 'Customer checkout receives a receipt without staff metadata');
check(str_contains($GLOBALS['mail'][0][2], 'Deposit received') && str_contains($GLOBALS['mail'][0][2], '$250.00'), 'Receipt describes deposit and balance');
rumble_invoice_send_card_receipt(1);
check(count($GLOBALS['mail']) === 1, 'Repeated payment hooks do not send duplicate receipts');
$p->total = 500; $p->meta['_rumble_invoice_payment_choice'] = 'full';
check(str_contains(confirmation(1), 'paid in full'), 'Full payment confirmation');
foreach (['pending', 'on-hold', 'failed', 'cancelled', 'refunded'] as $status) {
  $p->status = $status;
  check(!str_contains(confirmation(1), 'received successfully') && !rumble_invoice_send_card_receipt(1), "$status never confirms or emails success");
}
$p->status = 'completed'; $p->meta['_authnet_charge_captured'] = 'no';
check(!str_contains(confirmation(1), 'received successfully') && !rumble_invoice_send_card_receipt(1), 'Uncaptured payment never confirms success');
unset($p->meta['_authnet_charge_captured'], $p->meta['_rumble_receipt_sent_at']);
$GLOBALS['fail_mail'] = true;
check(!rumble_invoice_send_card_receipt(1) && isset($GLOBALS['scheduled'][1]) && $p->get_meta('_rumble_receipt_error'), 'Failed mail records error and schedules retry');
$GLOBALS['fail_mail'] = false;
check(rumble_invoice_send_card_receipt(1) && !$p->get_meta('_rumble_receipt_error'), 'Retry succeeds and clears error');
unset($p->meta['_rumble_invoice_payment_for']);
check(confirmation(1) === '' && !rumble_invoice_send_card_receipt(1), 'Unrelated orders excluded');
ob_start(); foreach ($GLOBALS['hooks']['wp_head'] as $callback) $callback(); $css = ob_get_clean();
check(!str_contains($css, '.woocommerce>:not(.rumble-payment-success)'), 'Theme confirmation wrapper is no longer hidden');

// Payment problem logging must follow the invoice to the production order.
function rumble_accept_append_private_note($order, $entry) { $order->update_meta_data('_rumble_private_notes', $order->get_meta('_rumble_private_notes') . "\n" . $entry); }
function rumble_log_event($action, $summary, $context) { $GLOBALS['logs'][] = [$action, $summary, $context]; }
$GLOBALS['meta']['_rumble_invoice_order_id'] = 50;
$source = $GLOBALS['orders'][50] = new WC_Order(50);
$source->meta = ['_rumble_private_notes' => 'Existing note'];
$failed = $GLOBALS['orders'][2] = new WC_Order(2);
$failed->status = 'failed';
rumble_invoice_payment_failure(2, 'Payment failed.');
check(count($GLOBALS['logs']) === 1 && $GLOBALS['logs'][0][2]['allow_system'], 'Guest payment failures reach Rumble log');
check($GLOBALS['logs'][0][2]['object_id'] === 50 && $GLOBALS['logs'][0][2]['details']['payment_order_id'] === 2, 'Failure log associates original order, invoice, and payment');
check(str_contains($source->get_meta('_rumble_private_notes'), 'Existing note') && str_contains($source->get_meta('_rumble_private_notes'), 'invoice #100'), 'Failure appended to linked order private notes without replacing notes');
check($GLOBALS['order_notes'][0][0] === 50 && $GLOBALS['order_notes'][0][2] === false, 'Order history note is private');
rumble_invoice_payment_failure(2, 'Duplicate gateway hook');
check(count($GLOBALS['logs']) === 1, 'Gateway and failed-status hooks produce one entry per request');
$success = $GLOBALS['orders'][3] = new WC_Order(3);
rumble_invoice_payment_failure(3, 'Should not log');
check(count($GLOBALS['logs']) === 1, 'Successful payments are not logged as failures');
$staff = $GLOBALS['orders'][4] = new WC_Order(4); $staff->status = 'failed'; $staff->meta['_rumble_invoice_staff_request'] = 'staff-request';
rumble_invoice_payment_failure(4, 'Should defer to staff handler');
check(count($GLOBALS['logs']) === 1, 'Staff handler owns staff failure reporting');
rumble_invoice_log_payment_problem(100, 'Staff card verification failed.');
check(count($GLOBALS['logs']) === 2 && count($GLOBALS['order_notes']) === 2, 'Staff verification failure also reaches log and private order history');

$p->status = 'completed'; $p->transaction = 'multi-recipient-test';
$p->meta['_authnet_charge_captured'] = 'yes';
unset($p->meta['_rumble_receipt_sent_at']);
$GLOBALS['fail_mail'] = false;
$p->meta['_rumble_invoice_payment_for'] = 100;
$source->meta['_rumble_new_order_payload'] = json_encode(['email' => 'customer@example.test, accounts@example.test']);
check(rumble_invoice_send_card_receipt(1), 'Multi-recipient receipt succeeds');
check(end($GLOBALS['mail'])[0] === 'customer@example.test, accounts@example.test', 'Receipt transport receives all invoice recipients');
