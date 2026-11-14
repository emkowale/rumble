<?php
// No WordPress bootstrap, database changes, or outgoing mail.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
class WC_Order {
  function __construct(public $email, public $payload = []) {}
  function get_meta($key) { return json_encode($this->payload); }
  function get_billing_email() { return $this->email; }
}
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function rumble_invoice_meta($id, $key, $default = '') { return $GLOBALS['invoices'][$id][$key] ?? $default; }
require __DIR__ . '/../includes/email-recipients.php';
function check($value, $message) { if (!$value) throw new RuntimeException($message); echo "PASS: $message\n"; }
check(rumble_email_addresses('one@example.com, two@example.com, ONE@example.com') === ['ONE@example.com', 'two@example.com'], 'Case-insensitive duplicates removed, primary position preserved');
foreach (['one@example.com,invalid', 'one@example.com,', "one@example.com\r\nBcc: hidden@example.com", ['one@example.com']] as $invalid) check(rumble_email_addresses($invalid) === false, 'Malformed input rejected as a whole');
check(rumble_email_addresses('') === [], 'Blank drafts supported');
$order = new WC_Order('one@example.com', ['email'=>'one@example.com, two@example.com']);
$GLOBALS['orders'][1] = $order;
$GLOBALS['invoices'][2] = ['order_id'=>1, 'customer_email'=>'stale@example.com'];
check(rumble_invoice_email_recipients(2) === 'one@example.com, two@example.com', 'Linked invoices use full current order list');
$order->payload['email'] = 'new@example.com';
check(rumble_invoice_email_recipients(2) === 'new@example.com', 'Removed recipients are not reintroduced from invoice snapshots');
$order->payload['email'] = 'one@example.com,missing-at.example.com';
check(rumble_invoice_email_recipients(2, 'fallback@example.com') === '', 'Historical malformed lists block sending without partial fallback');
check(rumble_order_email_recipients(new WC_Order('legacy@example.com')) === 'legacy@example.com', 'Legacy single-address orders supported');
$GLOBALS['invoices'][3] = ['customer_email'=>'one@example.com','customer_emails'=>'one@example.com, two@example.com'];
check(rumble_invoice_email_recipients(3) === 'one@example.com, two@example.com', 'Standalone invoice list supported');
check(rumble_invoice_email_recipients(4, 'receipt@example.com') === 'receipt@example.com', 'Legacy receipt billing fallback preserved');
