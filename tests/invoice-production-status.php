<?php
// Standalone regression: invoice refreshes must preserve production progress.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function wp_update_post($post) {}
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
function get_post_meta($id, $key, $single = true) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function wc_get_orders($args) { return []; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function absint($value) { return abs((int) $value); }
function wc_get_price_decimals() { return 2; }
class WC_Order {
  public $meta = [], $saves = 0;
  function __construct(public $status) {}
  function get_billing_company() { return 'Test customer'; }
  function get_formatted_billing_full_name() { return 'Test customer'; }
  function get_billing_email() { return 'test@example.invalid'; }
  function get_items($type) { return []; }
  function get_id() { return 44680; }
  function get_total() { return '230.50'; }
  function get_transaction_id() { return ''; }
  function get_status() { return $this->status; }
  function set_status($status) { $this->status = $status; }
  function update_meta_data($key, $value) { $this->meta[$key] = $value; }
  function save() { $this->saves++; }
}
require dirname(__DIR__) . '/includes/invoices.php';
$checks = 0;
foreach ([0, 115.25, 230.50] as $paid) {
  foreach (['pending', 'waiting-payment', 'on-hold', 'on-order', 'processing', 'ready-pickup', 'ready-ship', 'ready-delivery', 'completed', 'cancelled', 'refunded', 'failed', 'ecom', 'quote', 'art-approval', 'rumble-draft'] as $status) {
    $GLOBALS['meta'][44748] = ['_rumble_invoice_manual_payments' => $paid ? [['amount' => $paid]] : []];
    $order = new WC_Order($status);
    rumble_invoice_sync_from_order(44748, $order);
    $expected = $status === 'pending' && $paid < 230.50 ? 'waiting-payment' : $status;
    if ($order->status !== $expected || $order->saves !== 1 || $order->meta['_rumble_invoice_id'] !== 44748 || get_post_meta(44748, '_rumble_invoice_order_id') !== 44680 || get_post_meta(44748, '_rumble_invoice_total') !== '230.50') {
      throw new RuntimeException("Invoice sync failed for $status with payment $paid");
    }
    $checks++;
  }
}
echo "PASS: $checks invoice/payment/status combinations; links and totals preserved.\n";

foreach ([0, 50, 115.24, 115.25, 230.50] as $paid) {
  foreach (['waiting-payment', 'pending', 'on-hold', 'on-order', 'processing', 'completed', 'cancelled'] as $status) {
    $GLOBALS['meta'][44748] = ['_rumble_invoice_total' => 230.50, '_rumble_invoice_order_id' => 44680, '_rumble_invoice_manual_payments' => $paid ? [['amount' => $paid]] : []];
    $order = $GLOBALS['orders'][44680] = new WC_Order($status);
    rumble_invoice_advance_paid_order(44748);
    $expected = $paid >= 115.25 && in_array($status, ['waiting-payment', 'pending'], true) ? 'on-hold' : $status;
    if ($order->status !== $expected) throw new RuntimeException("Payment advance failed for $status with payment $paid");
    rumble_invoice_advance_paid_order(44748);
    if ($order->saves !== ($expected !== $status ? 1 : 0)) throw new RuntimeException('Repeated payment must not save or rewind production');
  }
}
foreach ([99.50, 199] as $paid) {
  $GLOBALS['meta'][44748] = ['_rumble_invoice_total' => 199, '_rumble_invoice_order_id' => 44680, '_rumble_invoice_manual_payments' => [['amount' => $paid]]];
  $order = $GLOBALS['orders'][44680] = new WC_Order('waiting-payment');
  rumble_invoice_advance_paid_order(44748);
  if ($order->status !== ($paid === 199 ? 'on-hold' : 'waiting-payment')) throw new RuntimeException('Small invoices require full payment');
}
echo "PASS: deposit/full-payment thresholds, repeated events, and later production statuses.\n";
