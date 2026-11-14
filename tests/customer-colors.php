<?php
// Standalone customer-color persistence and authorization regression tests.
// Run: php tests/customer-colors.php (no WordPress database or live orders).
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function sanitize_email($value) { return trim($value); }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function absint($value) { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload) {
  if ($GLOBALS['fail_save'] ?? false) return false;
  if ($autoload !== false) throw new RuntimeException('Colors must not autoload.');
  $GLOBALS['options'][$key] = $value;
  return true;
}
function wp_generate_uuid4() { static $revision = 0; return 'revision-'.++$revision; }
function current_time(...$args) { return '2026-10-02 12:00:00'; }
function get_current_user_id() { return 9; }
function rumble_current_user_can_access() { return $GLOBALS['allowed']; }
function check_ajax_referer(...$args) { if (!$GLOBALS['nonce_valid']) wp_send_json_error(['message' => 'Bad nonce'], 403); }
class WP_Error {
  public function __construct(public $code, public $message) {}
  public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
class ColorResponse extends Exception {
  public function __construct(public $success, public $data, public $status = 200) { parent::__construct('Response'); }
}
function wp_send_json_error($data, $status = 400) { throw new ColorResponse(false, $data, $status); }
function wp_send_json_success($data) { throw new ColorResponse(true, $data); }
class WC_Order {
  public function get_billing_company() { return 'Example Company'; }
  public function get_billing_email() { return 'buyer@example.test'; }
}
function wc_get_order($id) { return $id === 15 ? new WC_Order() : false; }
require __DIR__.'/../includes/customer-colors.php';
$GLOBALS['options'] = [];
$GLOBALS['allowed'] = true;
$GLOBALS['nonce_valid'] = true;
$checks = 0;
function check($condition, $message) {
  global $checks;
  $checks++;
  if (!$condition) throw new RuntimeException($message);
}
function call_colors($request) {
  $_POST = $request;
  try { rumble_handle_customer_colors(); } catch (ColorResponse $response) { return $response; }
  throw new RuntimeException('Missing JSON response');
}
$a = rumble_customer_colors_identity(['company' => ' Example   Company ', 'email' => 'one@example.test']);
$b = rumble_customer_colors_identity(['company' => 'example company', 'email' => 'two@example.test']);
check($a['key'] === $b['key'], 'Company palettes follow the company across different buyers and whitespace/case.');
check($a['key'] !== rumble_customer_colors_identity(['company' => 'Other Company'])['key'], 'Different companies stay separate.');
check(rumble_customer_colors_identity(['email' => 'Person@Example.test'])['key'] === rumble_customer_colors_identity(['email' => 'person@example.test'])['key'], 'Individual email is case insensitive.');
check(rumble_customer_colors_identity(['email' => 'invalid'])['key'] === '', 'Invalid identity rejected.');
check(call_colors([])->status === 400, 'Missing identity rejected.');
$colors = ['thread' => [['name' => '<b>Navy</b>', 'brand' => 'Thread Maker', 'code' => '0012', 'note' => 'Main logo']], 'ink' => [['name' => 'White', 'code' => 'Mix A', 'note' => 'Dark garments']]];
$request = ['company' => 'Example Company', 'operation' => 'save', 'colors' => json_encode($colors), 'revision' => ''];
$saved = call_colors($request);
check($saved->success && $saved->data['thread'][0]['name'] === 'Navy', 'Independent customer palette saves and sanitizes.');
check($saved->data['thread'][0]['code'] === '0012', 'Color codes retain leading zeros.');
check(count($GLOBALS['options']) === 1, 'Saving colors needs no order or user record.');
$read = call_colors(['order_id' => '15', 'company' => 'Ignore spoofed company']);
check($read->success && $read->data['thread'] === $saved->data['thread'], 'Order sidebar resolves the same company palette using actual order billing data.');
check(call_colors(['company' => 'Other Company'])->data['thread'] === [], 'Other customer has no colors.');
check(call_colors(['order_id' => '99'])->status === 404, 'Unknown order rejected.');
check(call_colors($request)->status === 409, 'An outdated editor cannot overwrite newer colors.');
$request['revision'] = $saved->data['revision'];
$request['colors'] = json_encode(['thread' => [], 'ink' => []]);
$GLOBALS['fail_save'] = true;
check(call_colors($request)->status === 500, 'Persistence failures reported.');
$GLOBALS['fail_save'] = false;
check(rumble_customer_colors_count(['company' => 'Example Company']) === 2, 'Failed save retains colors.');
$GLOBALS['allowed'] = false;
check(call_colors($request)->status === 403, 'Unauthorized writes denied.');
$GLOBALS['allowed'] = true;
$GLOBALS['nonce_valid'] = false;
check(call_colors($request)->status === 403, 'Invalid nonce denied.');
$GLOBALS['nonce_valid'] = true;
check(call_colors($request)->success, 'All colors can be explicitly removed.');
check(rumble_customer_colors_count(['company' => 'Example Company']) === 0, 'Empty palette persists.');
check(is_wp_error(rumble_customer_colors_validate(['thread' => [['note' => 'Missing name/code']], 'ink' => []])), 'Incomplete color rejected.');
check(is_wp_error(rumble_customer_colors_validate(['thread' => array_fill(0, 101, []), 'ink' => []])), 'Oversized list rejected.');
check(is_wp_error(rumble_customer_colors_validate(['thread' => [['code' => ['bad']]], 'ink' => []])), 'Nested input rejected.');
check(call_colors(['company' => ['bad']])->status === 400, 'Malformed identity rejected.');
check(call_colors(['company' => 'Example Company', 'operation' => 'delete'])->status === 400, 'Unsupported operation rejected.');
echo "Customer colors: $checks checks passed.\n";
