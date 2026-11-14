<?php
// Isolated reporting fixtures: no WordPress bootstrap, writes, charges, or customer mail.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
const RUMBLE_INVOICE_POST_TYPE = 'rumble_invoice';
function add_action(...$args) {}
function add_filter(...$args) {}
function absint($value) { return abs((int) $value); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function wp_kses_post($value) { return $value; }
function wp_strip_all_tags($value) { return strip_tags($value); }
function number_format_i18n($value, $decimals = 0) { return number_format($value, $decimals); }
function wc_price($value, $args = []) { return '$' . number_format($value, 2); }
function wc_get_price_decimals() { return 2; }
function get_woocommerce_currency() { return 'USD'; }
function current_datetime() { return new DateTimeImmutable('2026-09-25 12:00:00', new DateTimeZone('America/Detroit')); }
function rumble_current_user_can_access() { return $GLOBALS['employee'] ?? true; }
function rumble_current_user_has_setting($key) { return in_array(7, $GLOBALS['settings'][$key] ?? [], true); }
function rumble_invoices_current_user_can_view() { return rumble_invoices_current_user_can_access() || rumble_invoice_reporting_current_user_can_access(); }
function rumble_invoices_current_user_can_access() { return rumble_current_user_has_setting('invoice_users'); }
function rumble_logs_current_user_is_eric() { return rumble_current_user_has_setting('log_users'); }
function rumble_current_user_can_reporting() { return rumble_current_user_can_access(); }
function rumble_invoices_use_freshbooks() { return false; }
function rumble_invoice_meta($id, $key, $default = '') { return $GLOBALS['meta'][$id][$key] ?? $default; }
function rumble_invoice_manual_payments($id) { return rumble_invoice_meta($id, 'manual_payments', []); }
function home_url($path) { return 'https://example.test' . $path; }
function wp_logout_url($url) { return $url . '?logout=1'; }
function wp_die($message, ...$args) { throw new RuntimeException($message); }
function get_posts($args) {
  $range = $args['date_query'][0];
  return array_values(array_filter($GLOBALS['invoices'], fn($invoice) => $invoice->post_status === 'publish' && $invoice->post_date >= $range['after'] && $invoice->post_date <= $range['before']));
}
function wc_get_orders($args) { return array_values(array_filter($GLOBALS['orders'], fn($order) => $order->get_meta('_rumble_invoice_payment_for'))); }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
class WC_Order {
  public array $meta = [];
  public string $status = 'completed', $paid_at = '2026-09-10 12:00:00', $currency = 'USD';
  public float $refund = 0;
  function __construct(public int $id, public float $total) {}
  function get_meta($key) { return $this->meta[$key] ?? ''; }
  function has_status($statuses) { return in_array($this->status, (array) $statuses, true); }
  function get_date_paid() { return $this->paid_at ? new DateTimeImmutable($this->paid_at, new DateTimeZone('America/Detroit')) : null; }
  function get_total() { return $this->total; }
  function get_total_refunded() { return $this->refund; }
  function get_currency() { return $this->currency; }
  function get_transaction_id() { return 'fixture'; }
}
require __DIR__ . '/../includes/invoice-reporting.php';
require __DIR__ . '/../includes/front.php';
function check($condition, $label) { if (!$condition) throw new RuntimeException($label); if (!getenv('RUMBLE_REPORT_FIXTURE')) echo "PASS: $label\n"; }
function invoice($id, $month, $total, $sent = true, $status = 'publish') {
  $GLOBALS['invoices'][] = (object) ['ID' => $id, 'post_date' => $month . '-05 12:00:00', 'post_status' => $status];
  $GLOBALS['meta'][$id] = ['total' => $total, 'sent_at' => $sent ? $month . '-05 13:00:00' : ''];
}
function payment($id, $invoice, $total) {
  $order = new WC_Order($id, $total); $order->meta['_rumble_invoice_payment_for'] = $invoice;
  return $GLOBALS['orders'][$id] = $order;
}
$GLOBALS['orders'] = []; $GLOBALS['invoices'] = []; $GLOBALS['settings'] = [];
check(!rumble_invoice_reporting_current_user_can_access(), 'Report denied without its own permission');
$GLOBALS['settings']['invoice_users'] = [7];
check(!rumble_invoice_reporting_current_user_can_access(), 'Invoice access alone does not expose reporting');
$GLOBALS['settings'] = ['invoice_reporting_users' => [7]];
check(rumble_invoice_reporting_current_user_can_access() && !rumble_invoices_current_user_can_access(), 'Reporting access is independent of invoice editing');
$GLOBALS['employee'] = false;
check(!rumble_invoice_reporting_current_user_can_access(), 'Rumble employee access is required');
try { rumble_render_invoice_reporting_screen(); check(false, 'Unauthorized render should fail'); } catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'access'), 'Direct report rendering enforces access'); }
$GLOBALS['employee'] = true;
invoice(1, '2026-01', 1000);
$GLOBALS['meta'][1]['manual_payments'] = [['amount' => 100, 'date' => '2026-02-01'], ['amount' => 75, 'date' => '2026-12-01']];
payment(101, 1, 300)->refund = 50;
payment(102, 1, 100)->status = 'failed';
payment(103, 1, 100)->status = 'on-hold';
payment(104, 1, 100)->meta['_authnet_charge_captured'] = 'no';
payment(105, 1, 100)->status = 'refunded';
payment(106, 1, 100)->paid_at = '2026-12-01';
invoice(2, '2026-02', 500, false); // Unsent draft.
invoice(3, '2026-03', 200, true, 'trash');
invoice(4, '2025-12', 900); // Prior year.
invoice(5, '2026-12', 700); // Future month.
invoice(6, '2026-04', 600);
$GLOBALS['meta'][6]['order_id'] = 201;
$GLOBALS['orders'][201] = new WC_Order(201, 600);
invoice(7, '2026-05', 250, false); // Paid before being emailed.
payment(107, 7, 250);
invoice(8, '2026-06', 150);
$GLOBALS['meta'][8]['order_id'] = 202;
$GLOBALS['orders'][202] = new WC_Order(202, 150);
payment(108, 8, 75); // Do not also count the parent order.
invoice(9, '2026-07', 50);
$GLOBALS['meta'][9]['order_id'] = 203;
$GLOBALS['orders'][203] = new WC_Order(203, 50); $GLOBALS['orders'][203]->currency = 'CAD';
$report = rumble_invoice_reporting_data();
check(count($report['months']) === 9 && $report['months']['2026-09']['billed'] === 0.0, 'YTD includes all elapsed months and empty months');
check($report['months']['2026-01']['received'] === 350.0, 'Partial and manual receipts; future, failed, held and uncaptured payments excluded; refunds deducted');
check($report['months']['2026-01']['outstanding'] === 650.0, 'Later payments are attributed to the invoice month');
check($report['totals']['billed'] === 2000.0 && $report['totals']['received'] === 1275.0 && $report['totals']['outstanding'] === 725.0, 'Year-to-date totals reconcile and exclude drafts, trash and other years');
check($report['totals']['count'] === 4 && $report['excluded_currency'] === 1, 'Payment establishes issuance; different currencies are not combined');
foreach ($report['months'] as $month) check(abs($month['billed'] - $month['received'] - $month['outstanding']) < .001, $month['label'] . ' bar reconciles');
ob_start(); rumble_render_appbar('', 'Fixture', 'invoice-reporting'); $nav = ob_get_clean();
check(str_contains($nav, '/rumble/invoice-reporting/') && str_contains($nav, '/rumble/invoice/'), 'Reporting users can open Invoices for deletion');
check(strpos($nav, 'Dashboard') < strpos($nav, 'New Order') && strpos($nav, 'New Order') < strpos($nav, 'Repeats'), 'Primary navigation order');
check(strpos($nav, 'Print Work Orders') > strpos($nav, '<details'), 'Secondary tools are inside Office');
ob_start(); rumble_render_invoice_reporting_screen(); $html = ob_get_clean();
check(str_contains($html, '<svg') && str_contains($html, 'Monthly totals') && str_contains($html, '$2,000.00'), 'Chart and accessible monthly totals render');
if (getenv('RUMBLE_REPORT_FIXTURE')) {
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/front.css"><link rel="stylesheet" href="/assets/busy.css"></head><body class="rumble-kiosk"><div class="rumble-app">' . $nav . '<main class="rumble-main">' . $html . '</main></div><script src="/assets/busy.js"></script><script src="/assets/front.js"></script></body></html>';
}
$GLOBALS['settings'] = [];
ob_start(); rumble_render_appbar('', 'Fixture', 'dashboard'); $nav = ob_get_clean();
check(!str_contains($nav, '/rumble/invoice-reporting/'), 'Unpermitted users do not see Invoice Reporting');
$GLOBALS['invoices'] = [];
check(rumble_invoice_reporting_data()['totals']['billed'] === 0.0, 'Empty reports safely return zero');
check(count(rumble_invoice_reporting_data(new DateTimeImmutable('2026-01-01'))['months']) === 1, 'Year boundary produces a valid report');
