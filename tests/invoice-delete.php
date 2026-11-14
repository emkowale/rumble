<?php
// Isolated deletion regression: no live data, customer mail or gateway requests.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
const RUMBLE_INVOICE_POST_TYPE = 'rumble_invoice';
class WP_Error { function __construct(public $code, public $message) {} function get_error_message() { return $this->message; } }
class JsonResult extends RuntimeException { function __construct(public $success, public $data, public $status = 200) {} }
class WC_Order {
  public $meta = ['_rumble_invoice_id' => 27], $status = 'completed', $notes = [], $total = 500;
  function add_order_note($note, ...$args) { $this->notes[] = $note; }
}
function add_action(...$args) {}
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function rumble_invoices_current_user_can_access() { return $GLOBALS['invoice_access']; }
function rumble_invoice_reporting_current_user_can_access() { return $GLOBALS['report_access']; }
function rumble_invoices_use_freshbooks() { return $GLOBALS['freshbooks']; }
function check_ajax_referer(...$args) { if (!$GLOBALS['nonce_ok']) wp_send_json_error(['message'=>'Bad nonce'],403); }
function wp_send_json_error($data, $status=400) { throw new JsonResult(false,$data,$status); }
function wp_send_json_success($data) { throw new JsonResult(true,$data); }
function absint($id) { return abs((int)$id); }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function wp_update_post($data, $error=false) {
  if ($GLOBALS['fail_update']) return new WP_Error('write_failed','Write failed');
  $GLOBALS['writes']++;
  $GLOBALS['posts'][$data['ID']]->post_status = $data['post_status'];
  return $data['ID'];
}
function is_wp_error($v) { return $v instanceof WP_Error; }
function rumble_current_user_first_name() { return 'Test staff'; }
function rumble_invoice_add_system_note($id, $note) { $GLOBALS['notes'][]=$note; }
function rumble_invoice_meta($id,$key,$default='') { return $GLOBALS['meta'][$id][$key] ?? $default; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function rumble_log_event(...$args) { $GLOBALS['logs'][]=$args; }
function rumble_invoice_with_lock($key,$callback) { return $callback(); }
function home_url($path) { return 'https://example.invalid'.$path; }
require dirname(__DIR__).'/includes/invoice-delete.php';
function check($ok,$message) { if (!$ok) throw new RuntimeException($message); }
function reset_fixture() {
  $GLOBALS['logged_in']=true; $GLOBALS['report_access']=true; $GLOBALS['invoice_access']=false;
  $GLOBALS['freshbooks']=false; $GLOBALS['nonce_ok']=true; $GLOBALS['fail_update']=false; $GLOBALS['writes']=0;
  $GLOBALS['posts']=[27=>(object)['ID'=>27,'post_type'=>RUMBLE_INVOICE_POST_TYPE,'post_status'=>'publish'],28=>(object)['ID'=>28,'post_type'=>'shop_order','post_status'=>'publish']];
  $GLOBALS['meta']=[27=>['order_id'=>12,'total'=>500,'token'=>'keep-token','manual_payments'=>[['amount'=>250]],'card_pending'=>31]];
  $GLOBALS['orders']=[12=>new WC_Order(),31=>new WC_Order()];
  $GLOBALS['notes']=[]; $GLOBALS['logs']=[];
  $_POST=['invoice_id'=>27];
}
function request_delete() { try { rumble_handle_delete_invoice(); } catch (JsonResult $r) { return $r; } throw new RuntimeException('No response'); }
foreach (['anonymous','invoice-only','no access','bad nonce','freshbooks','missing','wrong type','write failure'] as $case) {
  reset_fixture();
  if ($case==='anonymous') $GLOBALS['logged_in']=false;
  if ($case==='invoice-only') { $GLOBALS['report_access']=false; $GLOBALS['invoice_access']=true; }
  if ($case==='no access') $GLOBALS['report_access']=false;
  if ($case==='bad nonce') $GLOBALS['nonce_ok']=false;
  if ($case==='freshbooks') $GLOBALS['freshbooks']=true;
  if ($case==='missing') $_POST['invoice_id']=99;
  if ($case==='wrong type') $_POST['invoice_id']=28;
  if ($case==='write failure') $GLOBALS['fail_update']=true;
  $r=request_delete();
  check(!$r->success && $GLOBALS['writes']===0 && !$GLOBALS['notes'],'Unsafe deletion accepted: '.$case);
}
foreach ([0,250,500] as $received) {
  reset_fixture(); $GLOBALS['meta'][27]['manual_payments']=[['amount'=>$received]];
  $meta=$GLOBALS['meta']; $payment=clone $GLOBALS['orders'][31];
  check(rumble_invoices_current_user_can_view(),'Reporter cannot view invoices');
  $r=request_delete();
  check($r->success && $GLOBALS['posts'][27]->post_status==='trash','Reporting-only deletion failed');
  check($GLOBALS['meta']===$meta && $GLOBALS['orders'][31]==$payment,'Payment/relationship history changed');
  $order=$GLOBALS['orders'][12];
  check($order->status==='completed' && $order->total===500 && $order->meta['_rumble_invoice_id']===27,'Linked order changed');
  check(count($GLOBALS['notes'])===1 && count($order->notes)===1 && count($GLOBALS['logs'])===1,'Audit missing');
  check(request_delete()->success && $GLOBALS['writes']===1 && count($GLOBALS['notes'])===1,'Repeated delete must be harmless');
}
reset_fixture(); $GLOBALS['meta'][27]['order_id']=0;
check(request_delete()->success,'Standalone invoice deletion failed');
echo "PASS: reporting-only permission, nonce/access enforcement, invalid IDs/types, write failure, unpaid/partial/paid and standalone invoices, repeated deletes, audit history, preserved orders/payments/links.\n";
