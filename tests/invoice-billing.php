<?php
// Run without bootstrapping WordPress or touching real customer data.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function wc_get_order($id) { return $id === 12 ? $GLOBALS['order'] : false; }
function rumble_invoice_meta($id, $key, $default = '') { return $GLOBALS['meta'][$id]['_rumble_invoice_' . $key] ?? $default; }
function wp_json_encode($value) { return json_encode($value); }
function wp_update_post($post) { $GLOBALS['title'] = $post['post_title']; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
function rumble_current_user_first_name() { return 'Test staff'; }
function rumble_invoice_add_system_note($id, $note) { $GLOBALS['notes'][] = $note; }
function rumble_order_email_recipients($order) {
  $payload = json_decode($order->get_meta('_rumble_new_order_payload'), true);
  return $payload['email'] ?? $order->billing['email'];
}
class WC_Order {
  public $billing = ['email' => 'old@example.invalid'], $shipping = ['email' => 'ship@example.invalid', 'address_1' => 'Shipping street'];
  public $meta = ['_rumble_invoice_id' => 27, '_rumble_new_order_payload' => '{"job_name":"Keep job","shipping_street":"Shipping street","email":"old@example.invalid"}'];
  public $status = 'completed', $total = '500.00', $notes = [], $saves = 0;
  function has_status($status) { return $this->status === $status; }
  function get_order_number() { return '44166'; }
  function get_address($type) { return $this->$type; }
  function set_address($address, $type) { if ($type !== 'billing') throw new RuntimeException('Shipping mutation'); $this->$type = $address; }
  function get_meta($key) { return $this->meta[$key] ?? ''; }
  function update_meta_data($key, $value) { $this->meta[$key] = $value; }
  function save() { $this->saves++; }
  function add_order_note($note) { $this->notes[] = $note; }
}
require dirname(__DIR__) . '/includes/invoice-billing.php';
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
foreach (['completed', 'waiting-payment', 'processing'] as $status) {
  $order = new WC_Order(); $order->status = $status;
  $GLOBALS['meta'][27] = ['_rumble_invoice_order_id' => 12, '_rumble_invoice_total' => '500.00', '_rumble_invoice_token' => 'keep-token', '_rumble_invoice_status' => 'Sent', '_rumble_invoice_manual_payments' => [['amount' => 250]]];
  $original = $GLOBALS['meta'][27]; $shipping = $order->shipping;
  $billing = array_fill_keys(array_keys(rumble_invoice_billing_fields()), '');
  $billing = array_replace($billing, ['first_name' => 'New', 'last_name' => 'Contact', 'phone' => '5551234567', 'address_1' => 'New billing street', 'country' => 'US']);
  $emails = ['new@example.invalid', 'accounts@example.invalid'];
  rumble_invoice_apply_billing(27, $order, $billing, $emails);
  foreach ($original as $key => $value) check($GLOBALS['meta'][27][$key] === $value, 'Invoice financial/link data changed');
  check($order->shipping === $shipping && $order->status === $status && $order->total === '500.00', 'Order shipping/status/total changed');
  check($order->meta['_rumble_invoice_id'] === 27, 'Order link changed');
  check($order->billing['email'] === $emails[0] && $GLOBALS['meta'][27]['_rumble_invoice_customer_email'] === $emails[0], 'Primary emails differ');
  check(rumble_order_email_recipients($order) === implode(', ', $emails), 'Recipients not updated');
  $payload = json_decode($order->get_meta('_rumble_new_order_payload'), true);
  check($payload['job_name'] === 'Keep job' && $payload['shipping_street'] === 'Shipping street' && $payload['buyer_first'] === 'New', 'Payload lost data');
  check($GLOBALS['title'] === 'Invoice for New Contact' && count($order->notes) === 1, 'Title/audit missing');
  rumble_invoice_apply_billing(27, $order, $billing, $emails);
  check(count($order->notes) === 1, 'Duplicate save created duplicate change note');
}
echo "PASS: billing and recipient updates, completed/in-progress orders, preserved shipping/status/payments/links, and repeated saves.\n";

// Handler rejects unauthorized and malformed submissions before any save.
function rumble_invoices_current_user_can_access() { return $GLOBALS['allowed']; }
function rumble_invoices_use_freshbooks() { return false; }
function wp_die($message, ...$args) { throw new RuntimeException($message); }
function absint($value) { return abs((int) $value); }
function check_admin_referer($action) { if (empty($GLOBALS['nonce_ok'])) wp_die('Bad nonce'); }
function get_post($id) { return $id === 27 ? (object) ['post_type' => 'rumble_invoice'] : null; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function rumble_email_addresses($value) {
  $emails = array_map('trim', explode(',', $value));
  foreach ($emails as $email) if (!is_email($email)) return false;
  return array_values(array_unique($emails));
}
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL) !== false; }
function WC() { return (object) ['countries' => new class { function get_countries() { return ['US' => 'United States']; } }]; }
define('RUMBLE_INVOICE_POST_TYPE', 'rumble_invoice');
$valid = ['invoice_id' => 27, 'billing' => $billing, 'customer_email' => 'new@example.invalid'];
foreach (['access', 'nonce', 'missing invoice', 'array input', 'invalid country', 'invalid email', 'blank name'] as $case) {
  $_POST = $valid; $GLOBALS['allowed'] = true; $GLOBALS['nonce_ok'] = true;
  if ($case === 'access') $GLOBALS['allowed'] = false;
  if ($case === 'nonce') $GLOBALS['nonce_ok'] = false;
  if ($case === 'missing invoice') $_POST['invoice_id'] = 99;
  if ($case === 'array input') $_POST['billing']['phone'] = ['unexpected'];
  if ($case === 'invalid country') $_POST['billing']['country'] = 'ZZ';
  if ($case === 'invalid email') $_POST['customer_email'] = 'broken';
  if ($case === 'blank name') $_POST['billing']['first_name'] = $_POST['billing']['last_name'] = '';
  $rejected = false;
  try { rumble_invoice_billing_save(); } catch (RuntimeException $e) { $rejected = true; }
  check($rejected, 'Handler accepted ' . $case);
}
echo "PASS: access, nonce, invoice identity, input types, country, email, and billing name validation.\n";

// The billing editor must use native submission, not the status AJAX handler.
function rumble_logo_url() { return ''; }
function home_url($path) { return 'https://example.invalid' . $path; }
function admin_url($path) { return 'https://example.invalid/wp-admin/' . $path; }
function add_query_arg($key, $value, $url) { return $url . '?' . urlencode($key) . '=' . urlencode($value); }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES); }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="test">'; }
function rumble_render_email_fields(...$args) { echo '<input type="email" name="customer_email">'; }
function rumble_new_order_payload_from_order($order) { return []; }
function rumble_clean($value) { return (string) $value; }
function disabled($value) { if ($value) echo 'disabled'; }
function wp_readonly($value) { if ($value) echo 'readonly'; }
function checked($value, $current = true) { if ($value == $current) echo 'checked'; }
function selected($value, $current) { if ($value === $current) echo 'selected'; }
function rumble_render_employee_select(...$args) {}
function rumble_order_has_sms_consent($order) { return false; }
function rumble_render_customer_colors_link($args) {}
function rumble_order_truthy($value) { return $value === '1'; }
require dirname(__DIR__) . '/includes/order-customer-fields.php';
ob_start();
rumble_render_invoice_billing_form(27, $order);
$html = ob_get_clean();
check(!str_contains($html, 'rumble-status-form'), 'Billing editor must not bind order status handlers');
check(str_contains($html, 'class="rumble-order-actions"'), 'Billing actions must reuse shared button styles');
check(str_contains($html, 'name="action" value="rumble_invoice_billing_save"'), 'Wrong save endpoint');
check(str_contains($html, 'name="invoice_id" value="27"'), 'Missing invoice identity');
check(str_contains($html, 'Edit Customer Info') && str_contains($html, '>Save</button>'), 'Customer editor labels missing');
check(substr_count($html, '>Save</button>') === 2 && substr_count($html, '>Cancel</a>') === 2, 'Save and Cancel required at both top and bottom');
$detail = file_get_contents(dirname(__DIR__) . '/includes/invoices.php');
$panel = substr($detail, strpos($detail, '<aside class="rumble-detail-side"><h3>Customer</h3>'));
check(strpos($panel, '>Edit Customer Info</a>') < strpos($panel, '</aside>'), 'Edit link must be inside Customer panel');
check(strpos($panel, '</dl>') < strpos($panel, '>Edit Customer Info</a>'), 'Edit link must follow customer information');
echo "PASS: rendered native billing form avoids status AJAX binding; Customer Info control follows customer information inside panel.\n";

check(str_contains($html, 'rumble-order-screen') && str_contains($html, 'rumble-order-header') && str_contains($html, 'rumble-order-grid'), 'Editor must reuse order screen layout');
check(str_contains($html, 'Customer / Billing') && str_contains($html, 'Shipping / Delivery'), 'Missing customer layout sections');
check(!str_contains($html, '<legend>Items</legend>') && !str_contains($html, '<textarea'), 'Editor must omit items and notes');
check(str_contains($html, 'data-rumble-customer-info'), 'Editor must identify native customer save form');
check(str_contains(file_get_contents(dirname(__DIR__) . '/assets/front.js'), '.rumble-order-form:not([data-rumble-customer-info])'), 'New-order AJAX binding must exclude customer editor');
check(preg_match('/rumble_render_invoice_billing_form\(\$invoice_id, \$order\);\s*return;/', $detail) === 1, 'Editor must replace invoice detail screen');
echo "PASS: separate order-style customer screen, preserved shipping display, no items/notes or new-order AJAX binding.\n";

// Submit the actual shared order-form field names through the native save handler.
class BillingTestRedirect extends RuntimeException {}
function rumble_invoice_with_lock($key, $callback) { return $callback(); }
function is_wp_error($value) { return false; }
function wp_safe_redirect($url) { throw new BillingTestRedirect('redirected'); }
$order->billing['address_2'] = 'Keep suite';
$order->billing['country'] = 'US';
$preserved_shipping = $order->shipping;
$_POST = ['invoice_id' => 27, 'company' => 'Updated company', 'buyer_first' => 'Billing', 'buyer_last' => 'Person',
  'phone' => '555-123-4567', 'billing_street' => 'New street', 'billing_city' => 'Test City', 'billing_state' => 'MI', 'billing_zip' => '00000',
  'email' => 'billing@example.invalid', 'email_extra' => ['accounts@example.invalid'],
  'shipping_street' => 'Must ignore', 'job_name' => 'Must ignore', 'needed_by' => '2099-01-01'];
try { rumble_invoice_billing_save(); throw new RuntimeException('Expected redirect'); } catch (BillingTestRedirect $e) {}
check($order->billing['company'] === 'Updated company' && $order->billing['email'] === 'billing@example.invalid', 'Shared field names not saved');
check($order->billing['address_2'] === 'Keep suite' && $order->billing['country'] === 'US', 'Hidden address fields overwritten');
check($order->shipping === $preserved_shipping && $order->status === 'processing', 'Native form changed shipping/status');
check(rumble_order_email_recipients($order) === 'billing@example.invalid, accounts@example.invalid', 'Native form recipients not saved');
check(json_decode($order->get_meta('_rumble_new_order_payload'), true)['job_name'] === 'Keep job', 'Read-only job field changed');
echo "PASS: shared form submits billing and all recipients; hidden address fields, shipping, job, and production status preserved.\n";
