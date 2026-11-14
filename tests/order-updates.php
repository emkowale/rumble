<?php
// Isolated notification and access tests. Never loads WordPress or sends mail.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('RUMBLE_PATH', __DIR__.'/../');
define('RUMBLE_URL', 'https://example.test/plugins/rumble/');
function wp_enqueue_style(...$args) {}
function wp_enqueue_script(...$args) {}
function wp_print_styles(...$args) {}
function wp_print_scripts(...$args) {}
function rumble_enqueue_busy_assets() {}
function add_action(...$args) {}
function add_filter(...$args) {}
function is_email($v) { return filter_var($v, FILTER_VALIDATE_EMAIL); }
function wp_generate_password($len, ...$args) { return substr(bin2hex(random_bytes($len)), 0, $len); }
function home_url($path) { return 'https://example.test'.$path; }
function add_query_arg($args, $url) { return $url.'?'.http_build_query($args); }
function absint($v) { return abs((int)$v); }
function add_option($key, ...$args) { if (isset($GLOBALS['locks'][$key])) return false; $GLOBALS['locks'][$key] = true; return true; }
function delete_option($key) { unset($GLOBALS['locks'][$key]); }
function current_time($v) { return '2026-10-29 12:00:00'; }
function wp_strip_all_tags($v) { return strip_tags($v); }
function rumble_mail_send_result($callback) { $ok=$callback(); return ['sent'=>$ok, 'error'=>$ok ? '' : 'Test failure']; }
function wc_price($amount, ...$args) { return '$'.number_format($amount, 2); }
function rumble_twilio_send_order_update($order, $body) { $GLOBALS['texts'][]=$body; return ['sent'=>true,'sid'=>'SM'.str_repeat('a',32)]; }
function rumble_wp_mail(...$args) { $GLOBALS['messages'][]=$args; return empty($GLOBALS['mail_failure']); }
function rumble_accept_append_private_note($order, $note) { $order->update_meta_data('_rumble_private_notes', $note); }
class WC_Order {
  public $meta=[], $notes=[], $email='customer@example.test';
  function get_meta($key) { return $this->meta[$key] ?? ''; }
  function update_meta_data($key,$v) { $this->meta[$key]=$v; }
  function get_currency() { return 'USD'; }
  function get_date_created() { return null; }
  function get_order_item_totals() { return ['order_total'=>['label'=>'Total:', 'value'=>'$360.00']]; }
  function get_formatted_billing_address() { return 'Customer address'; }
  function get_formatted_shipping_address() { return ''; }
  function get_customer_note() { return 'Customer note'; }
  function get_status() { return 'processing'; }
  function get_formatted_order_total() { return '$360.00'; }
  function get_id() { return 123; }
  function get_order_number() { return 'R123'; }
  function get_billing_phone() { return '248-555-0100'; }
  function get_billing_email() { return $this->email; }
  function save() {}
  function add_order_note($note, $customer=false, ...$args) { $this->notes[]=[$note,$customer]; }
}
function wc_get_order($id) { return $id===123 ? $GLOBALS['order'] : false; }
require __DIR__.'/../includes/sms-consent.php';
require __DIR__.'/../includes/order-updates.php';
$checks=0;
function check($ok) { global $checks; ++$checks; if (!$ok) throw new RuntimeException('Failed check '.$checks); }
$o=$GLOBALS['order']=new WC_Order;
rumble_notify_order_status(123,'quote','processing',$o);
check(empty($GLOBALS['messages']));
$o->meta=['_rumble_email_consent'=>'yes','_rumble_email_consent_address'=>$o->email,'_rumble_job_name'=>'Team shirts'];
foreach (['on-hold','processing','ready-ship','ready-delivery','ready-pickup'] as $status) rumble_notify_order_status(123,'quote',$status,$o);
check(count($GLOBALS['messages'])===5);
check(str_contains($GLOBALS['messages'][0][2], 'R123 (Team shirts)'));
check(!str_contains($GLOBALS['messages'][0][2], 'Order Goods'));
check(str_contains($GLOBALS['messages'][0][2], 'rumble_order_update=123'));
check(rumble_customer_order_from_link(123, $o->meta['_rumble_customer_view_token'])===$o);
check(rumble_customer_order_from_link(123, str_repeat('x',48))===false);
check(rumble_customer_order_from_link(999, $o->meta['_rumble_customer_view_token'])===false);
check(rumble_customer_order_from_link(123,'')===false);
$before=count($o->notes);
rumble_record_customer_order_view($o,'forged'); check(count($o->notes)===$before);
$notice=array_key_first($o->meta['_rumble_order_update_notices']);
rumble_record_customer_order_view($o,$notice);
check(count($o->notes)===$before+1);
check($o->notes[$before][1]===false);
check(str_contains($o->meta['_rumble_private_notes'], 'Client viewed their order'));
rumble_record_customer_order_view($o,$notice); check(count($o->notes)===$before+1);
$o->email='changed@example.test';
rumble_notify_order_status(123,'quote','processing',$o); check(count($GLOBALS['messages'])===5);
$o->email='customer@example.test';
rumble_notify_order_status(123,'processing','completed',$o);
rumble_notify_order_status(123,'processing','processing',$o);
rumble_notify_order_status(123,'ecom','on-hold',$o);
check(count($GLOBALS['messages'])===5);
$o->meta['_rumble_popup_master_source_order_ids']='[1,2]';
rumble_notify_order_status(123,'quote','processing',$o); check(count($GLOBALS['messages'])===5);
unset($o->meta['_rumble_popup_master_source_order_ids']);
$GLOBALS['mail_failure']=true;
rumble_notify_order_status(123,'quote','processing',$o);
check(str_contains(end($o->notes)[0],'failed'));
check(empty($GLOBALS['locks']));
$o->meta['_rumble_sms_consent']='yes';
$o->meta['_rumble_sms_consent_phone']='+12485550100';
$o->meta['_rumble_email_consent']='no';
$emails=count($GLOBALS['messages']);
rumble_notify_order_status(123,'quote','ready-pickup',$o);
check(count($GLOBALS['messages'])===$emails && count($GLOBALS['texts'])===1);
check(str_contains($GLOBALS['texts'][0],'rumble_order_update=123'));
check(str_contains($GLOBALS['texts'][0],'STOP'));
$o->meta['_rumble_email_consent']='yes';
rumble_notify_order_status(123,'quote','ready-delivery',$o);
check(count($GLOBALS['messages'])===$emails+1 && count($GLOBALS['texts'])===2);
$o->meta['_rumble_sms_consent_phone']='+12485550101';
rumble_notify_order_status(123,'quote','ready-ship',$o);
check(count($GLOBALS['texts'])===2);
function esc_attr($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function rumble_job_detail_plain_text_price($v) { return strip_tags($v); }
$o->meta['_rumble_sms_consent_phone']='+12485550100';
$GLOBALS['ready_invoice']=['invoice_id'=>92,'balance'=>50];
rumble_notify_order_status(123,'processing','ready-pickup',$o);
$last_text=end($GLOBALS['texts']);
check(!str_contains($last_text,'rumble_invoice_view='));
check(str_contains($last_text,'rumble_order_update=123'));
check(substr_count($last_text,'Reply STOP to cancel.')===1);
function esc_html($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function wp_kses_post($v) { return $v; }
function wp_nonce_field(...$args) {}
function rumble_accept_page_open($title) { echo '<html><body>'; }
function rumble_accept_page_close() { echo '</body></html>'; }
function rumble_is_separator($item) { return false; }
function rumble_job_detail_items(...$args) { return [['name'=>'Team shirt <test>','color'=>'Navy','qty'=>24,'m'=>24]]; }
$o->meta['_rumble_private_notes']='PRIVATE NOTE MUST NEVER APPEAR';
ob_start(); rumble_render_customer_order($o); $html=ob_get_clean();
check(str_contains($html,'Processing') && str_contains($html,'Quantity</dt><dd>24'));
check(str_contains($html,'Team shirt &lt;test&gt;'));
check(!str_contains($html,'PRIVATE NOTE MUST NEVER APPEAR'));
check(!str_contains($html,'updates_action') && !str_contains($html,'rumble_email_consent'));
check(str_contains($html,'data-customer-lightbox-close'));
check(str_contains($html,'Customer note'));
echo "Order updates: $checks checks passed; no real mail sent.\n";
