<?php
// No WordPress bootstrap or live order mutations.
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function apply_filters($name, $value, ...$args) { return $value; }
function absint($value) { return abs((int)$value); }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function rumble_wc_bridge_resolve_popup_source_master($order) { return wc_get_order($order->get_meta('_rumble_popup_master_order_id')); }
function rumble_wc_bridge_popup_master_source_order_ids($master) { return [2]; }
function rumble_shipstation_enabled() { return $GLOBALS['shipstation_enabled'] ?? true; }
class WC_Order {
  public $meta = [], $status = 'cancelled';
  function __construct(public $id) {}
  function get_order_number() { return (string)$this->id; }
  function get_status() { return $this->status; }
  function get_id() { return $this->id; }
  function get_meta($key, ...$args) { return $this->meta[$key] ?? ''; }
  function get_created_via() { return ''; }
  function has_status($statuses) { return in_array($this->status, (array)$statuses, true); }
}
require __DIR__.'/../includes/shipstation.php';
function check($value) { if (!$value) throw new RuntimeException('Assertion failed'); }
$master = new WC_Order(1); $source = new WC_Order(2); $unrelated = new WC_Order(3);
$GLOBALS['orders'] = [1=>$master,2=>$source,3=>$unrelated];
$source->meta['_rumble_popup_master_order_id'] = 1;
$source->meta['_rumble_new_order_payload'] = '{"pickup":"1"}';
$method = new ReflectionMethod(Rumble_ShipStation::class, 'popup_customer_master');
check($method->invoke(null, $source) === $master);
$unrelated->meta['_rumble_popup_master_order_id'] = 1;
check($method->invoke(null, $unrelated) === false);
check(!Rumble_ShipStation::can_export_order($source));
// The explicit export action sets these before saving and polling.
$source->status = 'ready-ship';
$source->meta[Rumble_ShipStation::META_REQUESTED_AT] = '2026-10-16 12:00:00';
$source->meta[Rumble_ShipStation::META_READY] = '1';
check(Rumble_ShipStation::can_export_order($source));
check(Rumble_ShipStation::filter_rest_export_order(false, 2));
$source->meta[Rumble_ShipStation::META_READY] = '0';
check(!Rumble_ShipStation::filter_rest_export_order(true, 2));
$GLOBALS['shipstation_enabled'] = false;
$source->meta[Rumble_ShipStation::META_READY] = '1';
check(!Rumble_ShipStation::can_export_order($source));
check(!Rumble_ShipStation::filter_rest_export_order(true, 2));
echo "PASS: linked customer export override, relationship validation, pickup eligibility, and explicit queue requirement.\n";
