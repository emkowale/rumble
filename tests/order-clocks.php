<?php
// Standalone regression tests. No WordPress bootstrap, database or customer orders.
// Run: php tests/order-clocks.php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['clock_options'] = ['rumble_order_clock_started_at' => 1700000000];
$GLOBALS['clock_filters'] = [];
function add_action(...$args) {}
function add_filter($name, $callback, ...$args) { $GLOBALS['clock_filters'][$name][] = $callback; }
function get_option($key, $default = false) { return $GLOBALS['clock_options'][$key] ?? $default; }
function add_option($key, $value, ...$args) { $GLOBALS['clock_options'][$key] ??= $value; }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function sanitize_title($value) { return str_replace(' ', '-', strtolower($value)); }
function get_current_user_id() { return 7; }
function current_time($format) { return $format === 'timestamp' ? time() - 4 * 3600 : gmdate($format); }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function wc_get_order_status_name($status) { return $status; }
function register_post_status($status, $args) { $GLOBALS['registered_statuses'][$status] = $args; }
function _n_noop(...$args) { return $args; }
class WC_Order {
  public $meta = [];
  public $status;
  public $created;
  public $id;
  public function __construct($status, $created, $id = 1) { $this->status = $status; $this->created = $created; $this->id = $id; }
  public function get_meta($key) { return $this->meta[$key] ?? ''; }
  public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
  public function get_status() { return $this->status; }
  public function get_date_created() { return new DateTimeImmutable('@'.$this->created); }
  public function get_id() { return $this->id; }
  public function save_meta_data() {}
}
require __DIR__.'/../includes/order-clocks.php';
require __DIR__.'/../includes/reporting.php';
require __DIR__.'/../includes/front.php';
require __DIR__.'/../includes/cpt.php';
$checks = 0;
function same($actual, $expected, $message) {
  global $checks;
  $checks++;
  if ($actual !== $expected) throw new RuntimeException($message.' Expected '.var_export($expected, true).'; got '.var_export($actual, true));
}
function move_clock($order, $status, $at) {
  $interval = rumble_order_clock_transition($order, $order->status, $status, $at);
  $order->status = $status;
  return $interval;
}
$t = 1700000000;
$d = DAY_IN_SECONDS;
$o = new WC_Order('processing', $t);
$in = move_clock($o, 'investigating', $t + 2 * $d);
same($in['from_entered_at_utc'], $t, 'First interval entry');
same($in['from_exited_at_utc'], $t + 2 * $d, 'First interval exit');
same(rumble_order_clock_snapshot($o, $t + 5 * $d)['seconds'], ['production' => 2 * $d, 'preproduction' => 0, 'fulfillment' => 0], 'Investigating pauses every clock');
$out = move_clock($o, 'processing', $t + 5 * $d);
same($out['from_entered_at_utc'], $t + 2 * $d, 'Investigation entry recorded');
same($out['from_exited_at_utc'], $t + 5 * $d, 'Investigation exit recorded');
same($out['from_entered_by'], 7, 'Entry user recorded');
same(rumble_order_clock_snapshot($o, $t + 6 * $d)['seconds']['production'], 3 * $d, '2 production + 3 investigating + 1 production = 3 production');
move_clock($o, 'ready-pickup', $t + 6 * $d);
move_clock($o, 'ready-delivery', $t + 7 * $d);
move_clock($o, 'ready-ship', $t + 8 * $d);
move_clock($o, 'investigating', $t + 9 * $d);
same(rumble_order_clock_snapshot($o, $t + 15 * $d)['seconds'], ['production' => 3 * $d, 'preproduction' => 0, 'fulfillment' => 3 * $d], 'All ready statuses use separate fulfillment clock, paused in investigation');
move_clock($o, 'rumble-draft', $t + 15 * $d);
move_clock($o, 'art-approval', $t + 16 * $d);
move_clock($o, 'quote', $t + 17 * $d);
move_clock($o, 'investigating', $t + 18 * $d);
same(rumble_order_clock_snapshot($o, $t + 20 * $d)['seconds'], ['production' => 3 * $d, 'preproduction' => 3 * $d, 'fulfillment' => 3 * $d], 'Draft/design/quote clock pauses during investigation');
move_clock($o, 'waiting-payment', $t + 20 * $d);
move_clock($o, 'pending', $t + 21 * $d);
move_clock($o, 'on-hold', $t + 22 * $d);
move_clock($o, 'on-order', $t + 23 * $d);
move_clock($o, 'completed', $t + 24 * $d);
$complete = rumble_order_clock_snapshot($o, $t + 30 * $d);
same($complete['seconds'], ['production' => 5 * $d, 'preproduction' => 3 * $d, 'fulfillment' => 3 * $d], 'Payment/invoicing/completion do not add clock time');
same($complete['status_seconds']['investigating'], 11 * $d, 'Repeat investigations remain measurable without a running clock');
$before = $o->meta;
same(move_clock($o, 'completed', $t + 31 * $d), [], 'Duplicate status is ignored');
same($o->meta, $before, 'Duplicate notification cannot double count');
move_clock($o, 'processing', $t + 32 * $d);
same(rumble_order_clock_snapshot($o, $t + 33 * $d)['seconds']['production'], 6 * $d, 'Reopening resumes previous total');
foreach (['cancelled', 'refunded', 'failed', 'unknown'] as $status) {
  move_clock($o, $status, $t + 33 * $d);
  same(rumble_order_clock_snapshot($o, $t + 40 * $d)['seconds']['production'], 6 * $d, "$status stops production");
}
$legacy = new WC_Order('processing', $t - 100 * $d);
$legacy->meta['_rumble_status_history'] = [['from' => 'pending', 'to' => 'processing', 'at' => $t - 99 * $d]];
$legacy->meta['_rumble_popup_source_orders'] = [123, 456];
$snapshot = rumble_order_clock_snapshot($legacy, $t + $d);
same($snapshot['seconds']['production'], $d, 'Existing orders start at rollout, no invented history');
same($snapshot['partial_history'], true, 'Incomplete historical coverage is marked');
same($snapshot['tracked_from'], $t, 'Tracking cutoff is explicit');
$legacy->status = 'investigating';
rumble_record_status_change_start(1, 'processing', 'investigating', $legacy);
same($legacy->meta['_rumble_popup_source_orders'], [123, 456], 'Source relationships preserved');
same($legacy->meta['_rumble_status_history'][0]['at'], $t - 99 * $d, 'Legacy history unchanged');
same(isset($legacy->meta['_rumble_status_history'][1]['at_utc']), true, 'UTC transition timestamp persisted');
for ($i = 0; $i < 110; $i++) {
  $from = $legacy->status;
  $legacy->status = $from === 'investigating' ? 'processing' : 'investigating';
  rumble_record_status_change_start(1, $from, $legacy->status, $legacy);
}
same(count($legacy->meta['_rumble_status_history']), 112, 'History is no longer truncated at 100');
$new = new WC_Order('rumble-draft', time(), 0);
rumble_order_clock_initialize($new);
same($new->meta['_rumble_order_clock']['status'], 'rumble-draft', 'New draft starts tracking before first save');
same($new->meta['_rumble_order_clock']['entered_by'], 7, 'New order entry user recorded');
$backdated = new WC_Order('processing', $t, 0);
$save_started = time();
rumble_order_clock_initialize($backdated);
same($backdated->meta['_rumble_order_clock']['tracked_from'] >= $save_started, true, 'Backdated intake starts at actual save, not the entered order date');
$dst = strtotime('2026-11-01 05:30:00 UTC');
$dst_order = new WC_Order('processing', $dst);
move_clock($dst_order, 'investigating', $dst + 3600);
same(rumble_order_clock_snapshot($dst_order, $dst + 7200)['seconds']['production'], 3600, 'UTC timing remains correct across fall-back DST');
foreach (['investigating', 'ready-pickup', 'ready-delivery', 'ready-ship', 'rumble-draft', 'art-approval', 'quote', 'waiting-payment', 'pending', 'completed'] as $status) {
  same(rumble_dashboard_tone('2000-01-01', $status), 'normal', "$status has no production red warning");
  same(rumble_dashboard_job_is_overdue(['due_raw' => '2000-01-01', 'raw_status' => $status]), false, "$status excluded from overdue count");
}
same(rumble_dashboard_tone('2026-09-15', 'processing', '2026-09-14'), 'ready', 'Recorded pauses prevent early red warning after resume');
same(rumble_dashboard_tone('2026-09-15', 'processing', '2026-09-16'), 'danger', 'Actual production overdue still turns red');
same(rumble_dashboard_oldest_label([['raw_status' => 'processing', 'production_seconds' => 3 * $d, 'order_raw' => '2000-01-01']]), '3d', 'Dashboard oldest measures production, not calendar age');
$stages = array_keys(rumble_dashboard_stage_definitions());
$i = array_search('Investigating', $stages, true);
same($stages[$i - 1], 'Waiting for payment', 'Conveyor previous stage');
same($stages[$i + 1], 'Order Goods', 'Conveyor next stage');
same(rumble_dashboard_stage_for_job(['raw_status' => 'investigating']), 'Investigating', 'Investigating routes to its own stage');
same(rumble_order_status_options()['investigating'], 'Investigating', 'Investigating selectable');
rumble_register_order_statuses();
same($GLOBALS['registered_statuses']['wc-investigating']['public'], true, 'WooCommerce custom status registered');
$wc = ['wc-pending' => 'Pending payment', 'wc-on-hold' => 'On hold', 'wc-processing' => 'Processing'];
foreach ($GLOBALS['clock_filters']['wc_order_statuses'] as $filter) $wc = $filter($wc);
$keys = array_keys($wc);
$i = array_search('wc-investigating', $keys, true);
same($keys[$i - 1], 'wc-waiting-payment', 'WC status previous choice');
same($keys[$i + 1], 'wc-on-hold', 'WC status next choice');
$rows = [];
foreach (['processing', 'investigating', 'ready-pickup', 'ready-ship', 'ready-delivery', 'quote'] as $index => $status) {
  $rows[] = ['created_ts' => $t, 'completed_ts' => 0, 'is_active' => true, 'status' => $status, 'status_hours' => 1000, 'status_days' => 1000 / 24, 'aging_days' => rumble_order_clock_group($status) === 'production' ? 15 : 0, 'assignees' => [], 'cycle_hours' => 0];
}
$data = rumble_reporting_dataset($rows, ['start_ts' => $t, 'end_ts' => $t + $d]);
same($data['summary']['aged_14'], 1, 'Only running production contributes red aging');
same($data['summary']['ready_queue'], 3, 'All three ready statuses counted separately');
same(array_column($data['age_buckets'], 'count', 'label')['Production clock paused'], 5, 'Paused orders not misleadingly bucketed as newly opened');
same(array_column($data['status_summary'], 'aged_14', 'status')['investigating'], 0, 'Investigating cannot turn report row red');
echo "Passed $checks checks. No database used.\n";
