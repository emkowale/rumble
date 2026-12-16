<?php
// Standalone shipping safety checks. No WordPress database, provider calls, or postage.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function wp_salt($scheme) { return $GLOBALS['salt'] ?? 'test-auth-salt'; }
function get_option($name, $fallback = false) { return $GLOBALS['options'][$name] ?? $fallback; }
function get_bloginfo($key) { return 'The Bear Traxs'; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function sanitize_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL) ?: ''; }
function esc_url_raw($value) { return filter_var($value, FILTER_SANITIZE_URL); }
function wp_json_encode($value) { return json_encode($value); }
class WP_Error { function __construct(public $code, public $message) {} function get_error_message() { return $this->message; } }
class WC_Order {
  public array $notes = [];
  public int $saves = 0;
  function __construct(private string $status = '', public array $meta = [], private string $number = 'TEST') {}
  function has_status($status) { return $this->status === $status; }
  function get_meta($key) { return $this->meta[$key] ?? ''; }
  function update_meta_data($key, $value) { $this->meta[$key] = $value; }
  function save() { $this->saves++; }
  function get_order_number() { return $this->number; }
  function add_order_note($note, $customer = false, $by_user = false) { $this->notes[] = [$note, $customer, $by_user]; }
}
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function get_current_user_id() { return 2; }
function current_time($type) { return '2026-11-02 17:00:00'; }
function rumble_store_address() {
  $country_state = explode(':', (string) get_option('woocommerce_default_country', 'US:MI'), 2);
  return [
    'street1' => (string) get_option('woocommerce_store_address', ''),
    'street2' => (string) get_option('woocommerce_store_address_2', ''),
    'city' => (string) get_option('woocommerce_store_city', ''),
    'state' => (string) ($country_state[1] ?? ''),
    'zip' => (string) get_option('woocommerce_store_postcode', ''),
    'country' => (string) ($country_state[0] ?? 'US'),
  ];
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function current_user_can($cap) { return $GLOBALS['admin'] ?? false; }
function rumble_current_user_can_access() { return $GLOBALS['employee'] ?? false; }
function wp_remote_request($url, $args) { $GLOBALS['requests'][] = [$url, $args]; return $GLOBALS['response']; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
require __DIR__ . '/../includes/shipping.php';
$checks = 0;
function check($condition) { global $checks; ++$checks; if (!$condition) throw new RuntimeException('Shipping check ' . $checks . ' failed.'); }
$secret = 'not-a-real-production-key';
$encrypted = rumble_shipping_secret($secret);
check($encrypted !== '' && !str_contains($encrypted, $secret));
check(rumble_shipping_secret($encrypted, true) === $secret);
check(rumble_shipping_secret('invalid ciphertext', true) === '');
$raw = base64_decode($encrypted); $raw[30] = chr(ord($raw[30]) ^ 1);
check(rumble_shipping_secret(base64_encode($raw), true) === '');
$GLOBALS['salt'] = 'different-salt';
check(rumble_shipping_secret($encrypted, true) === '');
unset($GLOBALS['salt']);
check(is_wp_error(rumble_shipping_parcel(['length'=>1,'width'=>2,'height'=>0,'weight'=>16])));
check(is_wp_error(rumble_shipping_parcel(['length'=>1,'width'=>2,'height'=>3,'weight'=>'1e999'])));
check(is_wp_error(rumble_shipping_parcel(['length'=>1,'width'=>2,'height'=>3,'weight'=>[16]])));
check(rumble_shipping_parcel(['length'=>'10.25','width'=>8,'height'=>3,'weight'=>16])['weight'] === 16.0);
check(rumble_shipping_parcel(['length'=>'','width'=>'','height'=>'','weight'=>6], true) === ['weight' => 6.0]);
check(rumble_shipping_carrier_label('UPS AD') === 'UPS');
check(rumble_shipping_carrier_label('UPSDAP') === 'UPS');
check(rumble_shipping_carrier_label('UPS') === 'UPS');
check(rumble_shipping_carrier_label('FedExDefault') === 'FedEx');
check(rumble_shipping_parcel(['length'=>'','width'=>'','height'=>'','pounds'=>2,'ounces'=>6], true)['weight'] === 38.0);
check(is_wp_error(rumble_shipping_parcel(['pounds'=>1.5,'ounces'=>2], true)));
check(is_wp_error(rumble_shipping_parcel(['pounds'=>1,'ounces'=>16], true)));
check(is_wp_error(rumble_shipping_parcel(['pounds'=>0,'ounces'=>0], true)));
check(is_wp_error(rumble_shipping_parcel(['length'=>10,'width'=>'','height'=>2,'weight'=>6], true)));
check(rumble_shipping_order_is_ready(new WC_Order('ready-ship')));
check(rumble_shipping_order_is_ready(new WC_Order('cancelled', ['_rumble_popup_fulfillment'=>['master_id'=>44939,'status'=>'packed'], '_rumble_popup_master_order_id'=>44939])));
check(!rumble_shipping_order_is_ready(new WC_Order('cancelled', ['_rumble_popup_fulfillment'=>['master_id'=>44939,'status'=>'awaiting_packing'], '_rumble_popup_master_order_id'=>44939])));
check(!rumble_shipping_order_is_ready(new WC_Order('cancelled', ['_rumble_popup_fulfillment'=>['master_id'=>44939,'status'=>'packed'], '_rumble_popup_master_order_id'=>45000])));
$address = rumble_shipping_address(['name'=>'<b>Recipient</b>','street1'=>'123 Main','city'=>'City','state'=>'mi','zip'=>'49601','email'=>'invalid']);
check($address['name'] === 'Recipient' && $address['state'] === 'MI' && $address['email'] === '');
check(rumble_shipping_validate_address($address) === true);
$address['country'] = 'CA'; check(is_wp_error(rumble_shipping_validate_address($address)));
$address['country'] = 'US'; $address['zip'] = ''; check(is_wp_error(rumble_shipping_validate_address($address)));
$base = ['carrier'=>'USPS','service'=>'GroundAdvantage','currency'=>'USD'];
$rates = rumble_shipping_rates([
  $base + ['id'=>'rate_expensive','rate'=>'12.50'],
  $base + ['id'=>'rate_cheap','rate'=>'5.10'],
  ['id'=>'other_currency','rate'=>'1','currency'=>'CAD','carrier'=>'Other','service'=>'Standard'],
  $base + ['id'=>'negative','rate'=>'-1'],
  $base + ['id'=>'invalid','rate'=>'NaN'],
  $base + ['id'=>'infinite','rate'=>'1e999'],
]);
check(count($rates) === 2 && $rates[0]['id'] === 'rate_cheap');
check(!rumble_shipping_can_access());
$GLOBALS['employee'] = true; check(rumble_shipping_can_access());
$GLOBALS['employee'] = false; $GLOBALS['admin'] = true; check(rumble_shipping_can_access());
$GLOBALS['requests'] = [];
check(is_wp_error(rumble_shipping_api('/shipments/shp_fake/buy', 'production', [], 'POST')));
check(is_wp_error(rumble_shipping_api('/shipments/not-valid', 'production')));
check(is_wp_error(rumble_shipping_api('/shipments', 'invalid')));
check(is_wp_error(rumble_shipping_api('/carrier_accounts','production')));
check(count($GLOBALS['requests']) === 0);
$GLOBALS['options'][RUMBLE_SHIPPING_OPTION] = ['production_key'=>$encrypted];
$GLOBALS['response'] = ['code'=>200,'body'=>'{"carrier_accounts":[]}'];
check(!is_wp_error(rumble_shipping_api('/carrier_accounts','production')));
$request = end($GLOBALS['requests']);
check($request[0] === 'https://api.easypost.com/v2/carrier_accounts');
check($request[1]['headers']['Authorization'] === 'Basic ' . base64_encode($secret . ':'));
check($request[1]['redirection'] === 0);
$GLOBALS['response'] = ['code'=>200,'body'=>'{"id":"shp_abc123","mode":"production"}'];
check(!is_wp_error(rumble_shipping_api('/shipments/shp_abc123','production')));
$request = end($GLOBALS['requests']);
check($request[0] === 'https://api.easypost.com/v2/shipments/shp_abc123' && $request[1]['method'] === 'GET');
$purchase = rumble_shipping_purchase_data([
  'tracking_code'=>'TRACK123', 'status'=>'pre_transit',
  'selected_rate'=>['id'=>'rate_cheap','carrier'=>'USPS','service'=>'GroundAdvantage','rate'=>'5.10'],
  'tracker'=>['id'=>'trk_123'], 'postage_label'=>['id'=>'pl_123','label_pdf_url'=>'https://example.test/label.pdf'],
]);
check($purchase['tracking_code'] === 'TRACK123' && $purchase['purchased_rate_id'] === 'rate_cheap' && $purchase['tracker_id'] === 'trk_123');
check(rumble_shipping_popup_status_for_record($purchase) === 'shipped');
check(rumble_shipping_popup_status_for_record(['refund_status'=>'submitted']) === 'packed');
check(rumble_shipping_popup_status_for_record(['refund_status'=>'rejected']) === 'shipped');
check(rumble_shipping_record_has_active_label(['status'=>'purchased','label_pdf'=>'encrypted-pdf','refund_status'=>'']));
check(!rumble_shipping_record_has_active_label(['status'=>'purchased','label_pdf'=>'encrypted-pdf','refund_status'=>'submitted']));
check(!rumble_shipping_record_has_active_label(['status'=>'quoted','label_pdf'=>'']));
$popup = new WC_Order('cancelled', ['_rumble_popup_fulfillment'=>['master_id'=>900,'status'=>'packed','revision'=>1], '_rumble_popup_master_order_id'=>900, '_affiliate_meta_id'=>1288]);
$master = new WC_Order('processing', [], 'MASTER');
$GLOBALS['orders'] = [800=>$popup, 900=>$master];
rumble_shipping_sync_popup_status(['order_id'=>800]);
check($popup->meta['_rumble_popup_fulfillment']['status'] === 'shipped' && $popup->meta['_rumble_popup_fulfillment']['revision'] === 2 && $popup->saves === 1);
check(count($master->notes) === 1 && str_contains($master->notes[0][0], 'Packed to Shipped'));
rumble_shipping_sync_popup_status(['order_id'=>800, 'refund_status'=>'submitted']);
check($popup->meta['_rumble_popup_fulfillment']['status'] === 'packed' && $popup->meta['_rumble_popup_fulfillment']['revision'] === 3 && $popup->saves === 2);
check(count($master->notes) === 2 && str_contains($master->notes[1][0], 'Shipped to Packed'));
$selected = rumble_shipping_selected_rate(['selected_rate'=>'rate_cheap','rates'=>$rates]);
check($selected['rate'] === '5.10');
$GLOBALS['response'] = ['code'=>200,'body'=>'{"tracking_code":"TRACK123"}'];
check(!is_wp_error(rumble_shipping_api('/shipments/shp_abc123/buy','production',['rate'=>['id'=>'rate_cheap']],'POST')));
$request = end($GLOBALS['requests']);
check(str_contains($request[1]['body'], 'rate_cheap'));
$GLOBALS['response'] = ['code'=>200,'body'=>'{"primary_payment_method":null,"secondary_payment_method":null}'];
check(is_wp_error(rumble_shipping_billing_ready('production')));
$GLOBALS['response'] = ['code'=>200,'body'=>'{"primary_payment_method":{"id":"card_safe"}}'];
check(rumble_shipping_billing_ready('production') === true);
check(rumble_shipping_billing_ready('test') === true);
$GLOBALS['response'] = ['code'=>401,'body'=>'{"error":{"message":"secret-key-should-never-display"}}'];
$error = rumble_shipping_api('/carrier_accounts','production');
check(is_wp_error($error) && !str_contains($error->get_error_message(),'secret-key'));
$GLOBALS['response'] = ['code'=>422,'body'=>'{"error":{"code":"ADDRESS.VERIFY.FAILURE","message":"Unable to verify address.","errors":[{"message":"Address not found"}]}}'];
$error = rumble_shipping_api('/shipments/shp_abc123/buy','production',['rate'=>['id'=>'rate_cheap']],'POST');
check(is_wp_error($error) && str_contains($error->get_error_message(),'verify an address') && str_contains($error->get_error_message(),'No postage was purchased'));
$GLOBALS['response'] = new WP_Error('network','sensitive provider diagnostics');
check(rumble_shipping_api('/carrier_accounts','production')->get_error_message() === 'EasyPost could not be reached. Please try again.');
$GLOBALS['response'] = ['code'=>200,'body'=>'invalid JSON'];
check(is_wp_error(rumble_shipping_api('/carrier_accounts','production')));
echo "Shipping: $checks checks passed.\n";
