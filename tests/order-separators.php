<?php
// Standalone regression: no WordPress bootstrap, database, mail, or live mutations.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function current_time($v) { return "2026-10-27"; }
function rumble_clean($v) { return trim(strip_tags((string) $v)); }
function absint($v) { return abs((int) $v); }
function esc_url_raw($v) { return $v; }
function wp_json_encode($v) { return json_encode($v); }
function wc_format_decimal($v, $precision = 2) { return number_format((float)$v, $precision, '.', ''); }
function wc_get_price_decimals() { return 2; }
class WC_Order_Item_Product {
  function __construct(public $name, public $type = '') {}
  function get_meta($key, $single = true) { return $key === '_rumble_row_type' ? $this->type : ''; }
  function get_name() { return $this->name; }
  function get_quantity() { return 0; }
}
class WC_Order {
  function __construct(public $items) {}
  function get_items($type = '') { return $this->items; }
  function get_meta($key, $single = true) { return ''; }
  function __call($name, $args) { return ''; }
}
require __DIR__.'/../includes/order-separators.php';
require __DIR__.'/../includes/woocommerce_bridge.php';
require __DIR__.'/../includes/ajax.php';
require __DIR__.'/../includes/front.php';
require __DIR__.'/../includes/workorders.php';
require __DIR__.'/../includes/purchasing/class-eject-service.php';
function check($ok, $label) { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
$heading = ['row_type'=>'separator','description'=>'Design 1 (Darks)', 'qty'=>100, 'price_each'=>9, 'total'=>954, 'vendor_code'=>'SS','xs'=>100,'sales_tax'=>1,'art_links'=>'https://example.test/image.jpg'];
$garment = ['description'=>'Shirt','qty'=>3,'price_each'=>10];
$rows = rumble_normalize_new_order_payload_items([$heading,$garment]);
check($rows[0] === rumble_separator_payload($heading), 'Separator normalization strips stale product, pricing, size, tax, and artwork fields');
check($rows[1]['qty'] === 3 && $rows[1]['total'] === '30.00', 'Normal product pricing remains intact');
$items = rumble_new_order_items($rows);
check(count($items) === 2 && $items[0]['qty'] === 0 && $items[0]['subtotal'] === 0 && $items[0]['taxes'] === [] && $items[0]['meta']['_rumble_row_type'] === 'separator', 'WC save retains heading position with zero quantity, zero charge, and explicit metadata');
check($items[1]['qty'] === 3 && $items[1]['subtotal'] === 30.0, 'Normal products are still saved');
check(!rumble_is_separator(['description'=>'Design 1 (Darks)']) && !rumble_is_separator(['row_type'=>'product']), 'Existing products are never silently reclassified');
check(rumble_new_order_items([['row_type'=>'separator','description'=>' ']]) === [], 'Blank headings do not create order products');
check(rumble_normalize_new_order_payload_items([['row_type'=>'separator','description'=>' ']]) === [], 'Blank headings do not leave payload alignment gaps');
check(rumble_new_order_billable_qty($heading,9) === 0 && rumble_job_detail_billable_qty($heading,9) === 0, 'Explicit headings cannot acquire billable quantities');
$order = new WC_Order([new WC_Order_Item_Product('Heading', 'separator')]);
check(rumble_consolidate_sizes_for_order($order) === [], 'Purchasing consolidation excludes separator before interpreting product fields');
check(Eject_Service::lines_for_order($order) === [], 'Purchasing service excludes separator before vendor or quantity resolution');
check(rumble_dashboard_order_total_qty($order,['items'=>[$heading,$garment]]) === 3, 'Dashboard piece count ignores malformed separator quantities');
check(rumble_dashboard_quote_total_qty(['items'=>[$heading,$garment]]) === 3, 'Quote piece count ignores separator quantities');
$detail = rumble_job_detail_items($order,['items'=>[$heading]]);
check($detail[0]['name'] === 'Design 1 (Darks)' && $detail[0]['qty'] === 0 && $detail[0]['art_links'] === [], 'Detail heading has description only and no phantom artwork');
$reopened = rumble_wc_bridge_payload_from_order($order);
check($reopened['items'][0]['row_type'] === 'separator' && $reopened['items'][0]['qty'] === 0 && $reopened['items'][0]['description'] === 'Heading', 'Reopening an order preserves separator type and zero quantity');
$lines = rumble_workorders_lines_for_order($order);
$paper = rumble_workorders_preserve_lines($lines);
check($paper[0]['product'] === 'Heading' && rumble_workorders_total_pieces($paper) === 0, 'Work order retains heading without adding pieces');
class TCPDF {
  public $text = '';
  function SetFont(...$args) {}
  function getStringHeight(...$args) { return 5; }
  function GetY() { return 20; }
  function getPageHeight() { return 297; }
  function getBreakMargin() { return 20; }
  function getMargins() { return ['bottom'=>20]; }
  function MultiCell($w, $h, $text, ...$args) { $this->text = $text; }
}
$pdf = new TCPDF;
rumble_workorders_render_separator($pdf,176,'Design 1 (Lights)');
check($pdf->text === 'Design 1 (Lights)', 'PDF heading renderer emits description alone');
echo "Order separator regression checks passed.\n";
