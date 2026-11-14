<?php
// Test the actual shared invoice sender. No WordPress bootstrap, database, mail, or network.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH',__DIR__);
function wc_get_price_decimals(){return 2;}
function wc_get_orders(...$args){return [];}
function wp_strip_all_tags($v){return strip_tags($v);}
function wc_price($v,...$args){return '$'.number_format($v,2);}
function add_action(...$args){}
function add_filter(...$args){}
function absint($v){return abs((int)$v);}
function is_email($v){return filter_var($v,FILTER_VALIDATE_EMAIL);}
function get_post_meta($id,$key,$single=true){return $GLOBALS['meta'][$id][$key]??'';}
function update_post_meta($id,$key,$v){$GLOBALS['meta'][$id][$key]=$v;}
function wp_generate_password(...$args){return 'secure-test-token';}
function add_query_arg($key,$v,$url){return $url.'?'.$key.'='.$v;}
function home_url($path){return 'https://example.test'.$path;}
function current_time($v){return '2026-10-29 12:00:00';}
function get_current_user_id(){return 0;}
function wp_insert_comment($data){$GLOBALS['notes'][]=$data;return count($GLOBALS['notes']);}
function update_comment_meta(...$args){}
function rumble_log_event(...$args){}
function rumble_client_notification_email_html(...$args){return implode(' ',$args);}
function rumble_wp_mail(...$args){$GLOBALS['emails'][]=$args;return empty($GLOBALS['email_fail']);}
function rumble_twilio_send_order_update($order,$body){$GLOBALS['texts'][]=$body;return ['sent'=>empty($GLOBALS['sms_fail']),'sid'=>'SMtest','error'=>'Test SMS failure'];}
class WP_Error{function __construct(public $code,public $message){}function get_error_message(){return $this->message;}}
function is_wp_error($v){return $v instanceof WP_Error;}
class WC_Order{
 public $meta=['_rumble_sms_consent'=>'yes','_rumble_sms_consent_phone'=>'+12485550100'];
 public $email='client@example.test',$phone='248-555-0100',$notes=[];
 function get_transaction_id(){return '';}
 function get_currency(){return 'USD';}
 function get_meta($key){return $this->meta[$key]??'';}
 function get_order_number(){return '90';}
 function get_billing_phone(){return $this->phone;}
 function get_billing_email(){return $this->email;}
 function get_billing_first_name(){return 'Client';}
 function add_order_note($note,$customer,...$args){$this->notes[]=[$note,$customer];}
}
function wc_get_order($id){return $id===90?$GLOBALS['order']:false;}
require __DIR__.'/../includes/sms-consent.php';
require __DIR__.'/../includes/invoices.php';
function reset_case(){
 $GLOBALS['meta']=[92=>['_rumble_invoice_order_id'=>90]];
 $GLOBALS['emails']=$GLOBALS['texts']=$GLOBALS['notes']=[];
 $GLOBALS['email_fail']=$GLOBALS['sms_fail']=false;
 return $GLOBALS['order']=new WC_Order;
}
$checks=0;
function check($v){global $checks;++$checks;if(!$v)throw new RuntimeException('Failed check '.$checks);}
$o=reset_case();$r=rumble_invoice_send(92);
check(!is_wp_error($r));check(count($GLOBALS['emails'])===1&&count($GLOBALS['texts'])===1);
check(str_contains($GLOBALS['texts'][0],'rumble_invoice_view=secure-test-token'));
check(str_contains($GLOBALS['texts'][0],'Invoice #92 for order #90'));
check(str_contains($GLOBALS['texts'][0],'Reply STOP to cancel.'));
check(rumble_invoice_meta(92,'sms_sid')==='SMtest');
check($o->notes[0][1]===false);
$o=reset_case();$o->meta['_rumble_sms_consent']='no';rumble_invoice_send(92);check(count($GLOBALS['emails'])===1&&count($GLOBALS['texts'])===0);
$o=reset_case();$o->phone='248-555-0101';rumble_invoice_send(92);check(count($GLOBALS['texts'])===0);
$o=reset_case();$o->meta['_rumble_popup_master_source_order_ids']='[1,2]';rumble_invoice_send(92);check(count($GLOBALS['texts'])===0);
$o=reset_case();$GLOBALS['sms_fail']=true;$r=rumble_invoice_send(92);
check(is_wp_error($r)&&str_contains($r->get_error_message(),'Invoice emailed'));
check(count($GLOBALS['emails'])===1&&count($GLOBALS['texts'])===1);
check(rumble_invoice_meta(92,'sent_at')!==''&&rumble_invoice_meta(92,'sms_sent_at')==='');
$o=reset_case();$GLOBALS['email_fail']=true;$r=rumble_invoice_send(92);
check(is_wp_error($r)&&str_contains($r->get_error_message(),'text was accepted'));
check(count($GLOBALS['texts'])===1&&rumble_invoice_meta(92,'sms_sent_at')!=='');
$o=reset_case();$o->email='invalid';$r=rumble_invoice_send(92);check(count($GLOBALS['emails'])===0&&count($GLOBALS['texts'])===1&&is_wp_error($r));
$o=reset_case();$GLOBALS['email_fail']=$GLOBALS['sms_fail']=true;$r=rumble_invoice_send(92);check(is_wp_error($r)&&str_contains($r->get_error_message(),'also failed'));
$o=reset_case();$GLOBALS['meta'][92]['_rumble_invoice_order_id']=0;$GLOBALS['meta'][92]['_rumble_invoice_customer_email']='standalone@example.test';rumble_invoice_send(92);check(count($GLOBALS['emails'])===1&&count($GLOBALS['texts'])===0);
$o=reset_case();$GLOBALS['meta'][92]['_rumble_invoice_total']=100;$GLOBALS['meta'][92]['_rumble_invoice_manual_payments']=[['amount'=>50]];rumble_invoice_send(92);
check(str_contains($GLOBALS['texts'][0],'Balance due: $50.00'));
echo "Invoice text delivery: $checks checks passed; no messages sent.\n";
