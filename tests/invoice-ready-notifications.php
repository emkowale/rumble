<?php
// Isolated tests: no WordPress database, mail, or Twilio requests.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
const RUMBLE_INVOICE_POST_TYPE = 'rumble_invoice';
function add_action(...$args) {}
function absint($v) {return abs((int)$v);}
function wc_get_price_decimals() {return 2;}
function get_post_status($id) { return $GLOBALS['invoice_post_status'] ?? 'publish'; }
function get_post_type($id) {return $id===92 ? RUMBLE_INVOICE_POST_TYPE : 'post';}
function rumble_invoice_for_order($id) {return $GLOBALS['lookup']??0;}
function rumble_invoice_meta($id,$key,$default='') {return $GLOBALS['invoice'][$key]??$default;}
function rumble_invoice_payment_total($id) {return $GLOBALS['paid']??0;}
function update_post_meta($id,$key,$v) {$GLOBALS['invoice'][str_replace('_rumble_invoice_','',$key)]=$v;}
function wp_generate_password(...$args) {return 'secure-invoice-token';}
function add_query_arg($key,$v,$url) {return $url.'?'.$key.'='.$v;}
function home_url($path) {return 'https://example.test'.$path;}
function add_option($key,...$args) {if(isset($GLOBALS['locks'][$key]))return false;$GLOBALS['locks'][$key]=true;return true;}
function delete_option($key) {unset($GLOBALS['locks'][$key]);}
function rumble_invoice_send($id) {$GLOBALS['sent'][]=$id;return empty($GLOBALS['fail'])?'Sent':new WP_Error('Mailer failed');}
function rumble_invoice_add_system_note($id,$note) {$GLOBALS['invoice_notes'][]=$note;}
function rumble_order_update_statuses() {return ['ready-pickup'=>'Ready for Pickup','ready-ship'=>'Ready to Ship','ready-delivery'=>'Ready for Delivery'];}
class WP_Error {function __construct(public $message){}function get_error_message(){return $this->message;}}
function is_wp_error($v) {return $v instanceof WP_Error;}
class WC_Order {
 public $meta=['_rumble_invoice_id'=>92],$notes=[];
 function get_meta($key){return $this->meta[$key]??'';}
 function get_id(){return 90;}
 function add_order_note($note,$customer,...$args){$this->notes[]=[$note,$customer];}
}
require __DIR__.'/../includes/invoice-ready-notifications.php';
$checks=0;
function check($v){global $checks;++$checks;if(!$v)throw new RuntimeException('Failed '.$checks);}
$o=new WC_Order;
$GLOBALS['invoice']=['order_id'=>90,'total'=>100];$GLOBALS['paid']=50;
foreach(['ready-pickup','ready-ship','ready-delivery'] as $to){
 check(rumble_ready_invoice_balance($o,'processing',$to)===['invoice_id'=>92,'balance'=>50.0]);
 rumble_send_ready_balance_invoice(90,'processing',$to,$o);
}
check($GLOBALS['sent']===[92,92,92]);
check($o->notes[0][1]===false);
check(empty($GLOBALS['locks']));
check(rumble_ready_invoice_balance($o,'on-hold','ready-pickup')===[]);
check(rumble_ready_invoice_balance($o,'ready-ship','ready-pickup')===[]);
check(rumble_ready_invoice_balance($o,'processing','completed')===[]);
check(rumble_ready_invoice_balance($o,'processing','processing')===[]);
$GLOBALS['paid']=100;check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);
rumble_send_ready_balance_invoice(90,'processing','ready-pickup',$o);check(count($GLOBALS['sent'])===3);
$GLOBALS['paid']=110;check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);
$GLOBALS['paid']=99.999;check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);
$GLOBALS['paid']=0;check(rumble_ready_invoice_balance($o,'processing','ready-pickup')['balance']===100.0);
$GLOBALS['invoice']['order_id']=999;check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);
$GLOBALS['invoice']['order_id']=90;$o->meta['_rumble_invoice_id']=999;check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);
unset($o->meta['_rumble_invoice_id']);check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);
$GLOBALS['lookup']=92;check(rumble_ready_invoice_balance($o,'processing','ready-pickup')['invoice_id']===92);
$o->meta['_rumble_popup_master_source_order_ids']='[1,2]';check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);unset($o->meta['_rumble_popup_master_source_order_ids']);
$url=rumble_ready_invoice_customer_url(92);check(str_contains($url,'rumble_invoice_view=secure-invoice-token'));
check(rumble_ready_invoice_customer_url(92)===$url);
$GLOBALS['fail']=true;rumble_send_ready_balance_invoice(90,'processing','ready-pickup',$o);
check(str_contains(end($o->notes)[0],'needs attention'));
check(count($GLOBALS['invoice_notes'])===1 && empty($GLOBALS['locks']));
echo "Ready invoice notifications: $checks checks passed; no messages sent.\n";

$GLOBALS['invoice_post_status']='trash';
check(rumble_ready_invoice_balance($o,'processing','ready-pickup')===[]);
echo "Deleted invoices do not send ready-balance notices.\n";
