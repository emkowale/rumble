<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function absint($value) { return abs((int) $value); }
function get_option($key, $default = false) { return $GLOBALS['saved'] ?? $default; }
function wp_parse_args($values, $defaults) { return array_merge($defaults, $values); }
function sanitize_email($value) { return filter_var($value, FILTER_SANITIZE_EMAIL); }
function get_users($args) { return []; }
require __DIR__ . '/../includes/settings.php';
function check($condition, $label) { if (!$condition) throw new RuntimeException($label); echo "PASS: $label\n"; }
$GLOBALS['saved'] = ['invoice_users' => [3, 4], 'log_users' => [5], 'purchasing_users' => [6], 'invoice_assignee' => 3];
check(rumble_setting_user_ids('invoice_reporting_users') === [], 'Existing users are not silently granted financial reporting');
$input = array_merge($GLOBALS['saved'], ['invoice_reporting_users' => ['7', '8', '7', '', 'invalid']]);
$result = rumble_admin_sanitize_settings($input);
check($result['invoice_reporting_users'] === [7, 8], 'Multiple selections are sanitized and deduplicated');
check($result['invoice_users'] === [3, 4] && $result['log_users'] === [5] && $result['purchasing_users'] === [6], 'Other access settings preserved');
$GLOBALS['saved'] = $result;
check(rumble_setting_user_ids('invoice_reporting_users') === [7, 8], 'Saved selections round-trip');
unset($input['invoice_reporting_users']);
check(rumble_admin_sanitize_settings($input)['invoice_reporting_users'] === [], 'Clearing all selections revokes report access');

$input['vendor_ordering_users'] = ['7', '8', '7', '', 'invalid'];
$result = rumble_admin_sanitize_settings($input);
check($result['vendor_ordering_users'] === [7, 8], 'Vendor Ordering supports multiple users');
$GLOBALS['saved'] = $result;
check(rumble_setting_user_ids('vendor_ordering_users') === [7, 8], 'Vendor Ordering users round-trip');
unset($input['vendor_ordering_users']);
$GLOBALS['saved'] = rumble_admin_sanitize_settings($input);
check(rumble_setting_user_ids('vendor_ordering_users') === [], 'Explicitly clearing Vendor Ordering revokes all purchase access');
