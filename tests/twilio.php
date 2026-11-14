<?php
// Isolated tests. No database, WordPress bootstrap, network, or real SMS.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($key, $default=[]) { return $GLOBALS['config'] ?? $default; }
function sanitize_text_field($v) { return strip_tags($v); }
function absint($v) { return abs((int)$v); }
function add_settings_error(...$args) { $GLOBALS['errors'][]=$args; }
function wp_remote_post($url,$args) { $GLOBALS['requests'][]=[$url,$args]; return $GLOBALS['response']; }
function wp_remote_retrieve_response_code($r) { return $r['status']; }
function wp_remote_retrieve_body($r) { return json_encode($r['body']); }
class WP_Error {}
function is_wp_error($v) { return $v instanceof WP_Error; }
class WC_Order {
  public $meta=['_rumble_sms_consent'=>'yes', '_rumble_sms_consent_phone'=>'+12485550100'];
  function get_meta($k) { return $this->meta[$k] ?? ''; }
  function get_billing_phone() { return '248-555-0100'; }
  function update_meta_data($k,$v) { $this->meta[$k]=$v; }
  function save() {}
}
require __DIR__.'/../includes/sms-consent.php';
require __DIR__.'/../includes/twilio.php';
$checks=0;
function check($ok) { global $checks; ++$checks; if (!$ok) throw new RuntimeException('Check '.$checks.' failed'); }
$o=new WC_Order;
$r=rumble_twilio_send_order_update($o,'Test');
check(!$r['sent'] && empty($GLOBALS['requests']));
$GLOBALS['config']=['enabled'=>1, 'account_sid'=>'AC'.str_repeat('a',32), 'auth_token'=>str_repeat('b',32), 'from'=>'+12485550101','messaging_service_sid'=>''];
$GLOBALS['response']=['status'=>201,'body'=>['sid'=>'SM'.str_repeat('c',32)]];
$r=rumble_twilio_send_order_update($o,'Test order link');
check($r['sent'] && count($GLOBALS['requests'])===1);
[$url,$request]=$GLOBALS['requests'][0];
check($url==='https://api.twilio.com/2010-04-01/Accounts/'.$GLOBALS['config']['account_sid'].'/Messages.json');
check($request['body']['To']==='+12485550100' && $request['body']['From']==='+12485550101');
check($request['headers']['Authorization']==='Basic '.base64_encode($GLOBALS['config']['account_sid'].':'.$GLOBALS['config']['auth_token']));
check($request['redirection']===0);
$GLOBALS['config']['messaging_service_sid']='MG'.str_repeat('d',32);
$r=rumble_twilio_send_order_update($o,'Test service');
$request=end($GLOBALS['requests'])[1];
check(isset($request['body']['MessagingServiceSid']) && !isset($request['body']['From']));
$GLOBALS['response']=['status'=>401,'body'=>['code'=>20003,'message'=>'secret token must not leak']];
$r=rumble_twilio_send_order_update($o,'Test');
check(!$r['sent'] && str_contains($r['error'],'20003') && !str_contains($r['error'],'secret'));
$GLOBALS['response']=new WP_Error;
check(!rumble_twilio_send_order_update($o,'Test')['sent']);
$GLOBALS['response']=['status'=>400,'body'=>['code'=>21610]];
$r=rumble_twilio_send_order_update($o,'Test');
check(!$r['sent'] && $o->meta['_rumble_sms_consent']==='no');
$n=count($GLOBALS['requests']);
rumble_twilio_send_order_update($o,'Test');
check(count($GLOBALS['requests'])===$n);
$saved=rumble_twilio_sanitize(array_merge($GLOBALS['config'],['auth_token'=>'']));
check($saved['auth_token']===str_repeat('b',32) && $saved['enabled']===1);
$saved=rumble_twilio_sanitize(array_merge($GLOBALS['config'],['auth_token'=>'invalid']));
check($saved['auth_token']===str_repeat('b',32) && $saved['enabled']===0);
$saved=rumble_twilio_sanitize(array_merge($GLOBALS['config'],['from'=>'invalid']));
check($saved['from']==='+12485550101' && !empty($GLOBALS['errors']));
echo "Twilio: $checks checks passed; all HTTP calls mocked.\n";
