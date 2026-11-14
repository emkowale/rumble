<?php
// Standalone regression checks; no database, email, or live order mutations.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function is_user_logged_in() { return true; }
function rumble_current_user_can_access() { return true; }
function check_admin_referer(...$args) {}
function absint($v) { return abs((int)$v); }
function sanitize_key($v) { return $v; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function rumble_wc_bridge_is_verified_popup_master_order($o) { return $o->id === 1; }
function rumble_wc_bridge_popup_master_source_order_ids($o) { return [2]; }
function get_option($k, $default = false) { return $GLOBALS['options'][$k] ?? $default; }
function add_option($k, $v, ...$args) { if (isset($GLOBALS['options'][$k])) return false; $GLOBALS['options'][$k]=$v; return true; }
function delete_option($k) { unset($GLOBALS['options'][$k]); }
function wp_die($message, ...$args) { throw new RuntimeException($message); }
function wp_get_current_user() { return (object)['ID'=>7, 'display_name'=>'Eric Smith']; }
function rumble_current_user_first_name() { return 'Eric'; }
function current_time($format) { return '2026-10-05 15:00:00'; }
function rumble_job_details_url($id) { return '/order/'.$id; }
class Redirected extends RuntimeException {}
function wp_safe_redirect($url) { throw new Redirected($url); }
class WC_Order {
  public $meta = [], $notes = [], $saves = 0, $status = 'processing';
  function has_status($status) { return $this->status === $status; }
  function update_status($status, $note) { $this->status = $status; }
  function __construct(public $id) {}
  function get_id() { return $this->id; }
  function get_order_number() { return (string)$this->id; }
  function get_meta($key) { return $this->meta[$key] ?? ''; }
  function update_meta_data($key,$value) { $this->meta[$key]=$value; }
  function save() { $this->saves++; }
  function add_order_note($text,$customer,$user) { $this->notes[]=[$text,$customer,$user]; }
}
require __DIR__.'/../includes/popup-workflow.php';
require __DIR__.'/../includes/workorders.php';
function check($condition) { if (!$condition) throw new RuntimeException('Assertion failed'); }
$master = new WC_Order(1); $source = new WC_Order(2);
$source->meta['_affiliate_meta_id']='ABC123';
$GLOBALS['orders']=[1=>$master,2=>$source,3=>new WC_Order(3)];
$_POST=['master_id'=>1,'source_id'=>2,'revision'=>0,'status'=>'packed'];
try { rumble_popup_save_fulfillment(); } catch (Redirected $e) {}
check($master->notes === [['Customer order #ABC123: Package status changed from Awaiting packing to Packed by Eric.',false,true]]);
check($source->meta['_rumble_popup_fulfillment']['by']==='Eric');
$_POST['revision']=1;
try { rumble_popup_save_fulfillment(); } catch (Redirected $e) {}
check($master->notes[1] === ['Customer order #ABC123: Package status saved as Packed (unchanged) by Eric.',false,true]);
check($source->saves===1);
$_POST['revision']=0;
try { rumble_popup_save_fulfillment(); throw new LogicException('Expected stale save rejection'); } catch (RuntimeException $e) { check(str_contains($e->getMessage(),'changed')); }
check(count($master->notes)===2);
$_POST['source_id']=3;
try { rumble_popup_save_fulfillment(); throw new LogicException('Expected unrelated order rejection'); } catch (RuntimeException $e) { check(str_contains($e->getMessage(),'Invalid')); }
check(count($master->notes)===2);
rumble_workorders_note_customer_packing_slips($master,[$source]);
check($master->notes[2] === ['Customer order #ABC123: Packing slip generated for printing by Eric.',false,true]);
unset($source->meta['_affiliate_meta_id']);
rumble_workorders_note_customer_packing_slips($master,[$source]);
check(str_starts_with($master->notes[3][0],'Customer order #2:'));
check(empty($GLOBALS['options']));
check($master->status === 'processing');
$source->meta['_rumble_popup_fulfillment']['status'] = 'shipped';
rumble_popup_complete_if_fulfilled($master);
check($master->status === 'completed');
$master->status = 'processing';
unset($GLOBALS['orders'][2]);
rumble_popup_complete_if_fulfilled($master);
check($master->status === 'processing');
$GLOBALS['orders'][2] = $source;
$source->meta['_rumble_popup_fulfillment']['master_id'] = 99;
rumble_popup_complete_if_fulfilled($master);
check($master->status === 'processing');
echo "PASS: private action notes, first-name attribution, unchanged saves, stale/invalid rejection, order number fallback, and lock cleanup.\n";
