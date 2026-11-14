<?php
// Standalone tests; no live database or mail transport.
namespace Automattic\WooCommerce\Utilities {
  class OrderUtil { public static $hpos = false; static function custom_orders_table_usage_is_enabled() { return self::$hpos; } }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL); }
function add_filter($name, $callback, ...$args) { $GLOBALS['filters'][$name] = $callback; }
class WC_Order {
  function __construct(public $id, public $phone, public $saved_phone, public $at, public $consent = 'yes') {}
  public $email_consent = false;
  function get_meta($key) { if ($this->email_consent) { if ($key === '_rumble_email_consent') return 'yes'; if ($key === '_rumble_email_consent_address') return 'customer@example.test'; if ($key === '_rumble_email_consent_at') return $this->at; } return ['_rumble_sms_consent'=>$this->consent, '_rumble_sms_consent_phone'=>$this->saved_phone, '_rumble_sms_consent_at'=>$this->at][$key] ?? ''; }
  function get_billing_phone() { return $this->phone; }
  function get_billing_first_name() { return 'Customer'; }
  function get_billing_last_name() { return (string) $this->id; }
  function get_billing_company() { return '<Company>'; }
  function get_billing_email() { return 'customer@example.test'; }
  function get_id() { return $this->id; }
  function get_order_number() { return $this->id; }
}
function wc_get_orders($args) {
  $GLOBALS['queries'][] = $args;
  return array_slice($GLOBALS['orders'], ($args['page'] - 1) * 100, 100);
}
function rumble_current_user_can_access() { return $GLOBALS['allowed']; }
function wp_die(...$args) { throw new \RuntimeException('Access denied'); }
function rumble_enqueue_busy_assets() {}
function absint($v) { return abs((int) $v); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_url($v) { return esc_html($v); }
function home_url($path) { return 'https://example.test'.$path; }
function add_query_arg($key,$value,$url) { return $url.'?'.$key.'='.$value; }
function rumble_customer_phone_html($v) { return esc_html($v); }
function get_option($key) { return $key === 'date_format' ? 'Y-m-d' : 'H:i'; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
require __DIR__.'/../includes/sms-consent.php';
require __DIR__.'/../includes/text-opt-ins.php';
$checks = 0;
function check($condition) { global $checks; ++$checks; if (!$condition) throw new \RuntimeException('Check '.$checks.' failed'); }
$filter = $GLOBALS['filters']['woocommerce_order_data_store_cpt_get_orders_query'];
check($filter([], []) === []);
check($filter([], ['rumble_text_opt_ins'=>true])['meta_query'][0][0]['key'] === '_rumble_sms_consent');
$GLOBALS['orders'] = [
  new WC_Order(3,'248-555-0100','+12485550100','2026-10-16T12:00:00Z'),
  new WC_Order(2,'248-555-0100','+12485550100','2026-10-15T12:00:00Z'),
  new WC_Order(1,'248-555-0101','+12485550100','2026-10-16T12:00:00Z'),
  new WC_Order(4,'248-555-0102','+12485550102','2026-10-16T12:00:00Z','no'),
];
$people = rumble_text_opt_ins_people();
check(count($people) === 1 && $people[0]['order_id'] === 3);
check(!empty(end($GLOBALS['queries'])['rumble_text_opt_ins']));
\Automattic\WooCommerce\Utilities\OrderUtil::$hpos = true;
check(count(rumble_text_opt_ins_people()) === 1);
check(end($GLOBALS['queries'])['meta_query'][0][1]['value'] === 'yes');
$GLOBALS['allowed'] = true;
ob_start(); rumble_render_text_opt_ins_screen(); $html = ob_get_clean();
check(str_contains($html, '&lt;Company&gt;') && !str_contains($html, '<Company>'));
check(str_contains($html, '/rumble/order-details/?order_id=3'));
$GLOBALS['orders'] = array_fill(0, 100, $GLOBALS['orders'][0]);
$GLOBALS['orders'][] = new WC_Order(5,'248-555-0103','+12485550103','2026-10-17T12:00:00Z');
check(count(rumble_text_opt_ins_people()) === 2);
check(end($GLOBALS['queries'])['page'] === 2);
$email_only = new WC_Order(6, '', '', '2026-10-29T12:00:00Z', 'no');
$email_only->email_consent = true;
$GLOBALS['orders'] = [$email_only];
$people = rumble_text_opt_ins_people();
check(count($people) === 1 && $people[0]['channels'] === 'Email');
\Automattic\WooCommerce\Utilities\OrderUtil::$hpos = false;
check(count(rumble_text_opt_ins_people()) === 1);
$GLOBALS['orders'] = [];
ob_start(); rumble_render_text_opt_ins_screen(); $html = ob_get_clean();
check(str_contains($html, 'No customers have opted in'));
$GLOBALS['allowed'] = false;
try { rumble_render_text_opt_ins_screen(); check(false); } catch (\RuntimeException $e) { check($e->getMessage() === 'Access denied'); }
echo "Text Opt Ins: $checks checks passed.\n";
}
