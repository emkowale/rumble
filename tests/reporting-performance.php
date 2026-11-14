<?php
// Deterministic report cohorts and chart output; no database or customer writes.
require __DIR__.'/order-clocks.php';
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function checked($value) { if ($value) echo 'checked="checked"'; }
function sanitize_text_field($value) { return strip_tags($value); }
function wp_unslash($value) { return stripslashes($value); }
$start = strtotime('2026-01-01 UTC');
$range = ['start_ts' => $start, 'end_ts' => $start + 21 * DAY_IN_SECONDS - 1, 'timezone' => new DateTimeZone('UTC')];
$job = ['is_active' => false, 'completed_ts' => $start + DAY_IN_SECONDS, 'clock_recorded' => true, 'clock_partial_history' => false, 'clock_seconds' => ['production'=>7200,'preproduction'=>3600,'fulfillment'=>1800], 'status_seconds'=>['pending'=>3600,'waiting-payment'=>86400,'investigating'=>172800], 'currency'=>'USD', 'order_value'=>100];
$fast = array_replace($job, ['completed_ts'=>$start + 15 * DAY_IN_SECONDS, 'clock_seconds'=>['production'=>3600,'preproduction'=>0,'fulfillment'=>0], 'currency'=>'CAD', 'order_value'=>50]);
$partial = array_replace($job, ['clock_partial_history'=>true, 'order_value'=>200]);
$unrecorded = array_replace($job, ['clock_recorded'=>false, 'order_value'=>300]);
$reopened = array_replace($job, ['is_active'=>true]);
$outside = array_replace($job, ['completed_ts'=>$start-1]);
$daily = [['label'=>'Jan 1','entered'=>1,'completed'=>3],['label'=>'Jan 2','entered'=>4,'completed'=>0]];
$report = rumble_reporting_performance([$job,$fast,$partial,$unrecorded,$reopened,$outside], $range, $daily);
same($report['sample_count'], 2, 'Only fully recorded finished jobs enter speed cohorts');
same($report['excluded'], 2, 'Partial and untracked histories explicitly excluded');
same($report['production_average'], 1.5, 'Average uses only production seconds');
same($report['production_median'], 1.5, 'Median uses eligible production values');
same($report['change_label'], '-50%', 'Second half faster than first half');
same($report['half_samples'], [1,1], 'Comparison sample sizes are visible');
same($report['weeks'][0]['payment'], 24, 'Customer wait separated');
same($report['weeks'][0]['investigation'], 48, 'Investigation separated');
same($report['weeks'][0]['invoicing'], 1, 'Invoicing measured separately');
same($report['weeks'][1]['production'], null, 'Empty week remains a gap');
same($report['weeks'][2]['preproduction'], 0, 'Actual zero stage duration retained');
same($report['weeks'][0]['sales']['USD'], 600, 'Completed job value includes jobs excluded only from timing');
same($report['weeks'][2]['sales']['CAD'], 50, 'Currencies never combined');
same(array_column($report['pressure'],'value'), [-2,2], 'Cumulative backlog change can be negative');
ob_start(); rumble_reporting_render_performance($report); $html = ob_get_clean();
same(substr_count($html, '<svg '), 9, 'Six timing charts, backlog chart and two currency charts rendered');
same(str_contains($html, 'not cash collected or profit'), true, 'Job value is not mislabeled as profit');
ob_start(); rumble_reporting_render_flow_chart([['label'=>'Jan 1','short_label'=>'1/1','entered'=>3,'completed'=>2]]); $flow=ob_get_clean();
same(str_contains($flow,'<b>3</b>') && str_contains($flow,'<b>2</b>'), true, 'Counts above both throughput bars');
$source = file_get_contents(__DIR__.'/../includes/reporting.php');
same(str_contains($source,'Live backlog detail') || str_contains($source,'<p class="rumble-eyebrow">Completed orders</p>') || str_contains($source,'<p class="rumble-eyebrow">Flow</p>'), false, 'Requested sections removed');
same(rumble_reporting_performance([], $range, [])['change_label'], 'Need more data', 'No data does not imply improvement');
// Exercise the entire authorized report with a cached in-memory bundle.
function rumble_current_user_can_reporting() { return true; }
function current_user_can($capability) { return true; }
function wp_timezone() { return new DateTimeZone('UTC'); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function get_transient($key) { return $GLOBALS['report_fixture_bundle']; }
function home_url($path) { return 'https://example.test'.$path; }
function add_query_arg($args, $url) { return $url.'?'.http_build_query($args); }
function wp_create_nonce($name) { return 'fixture-nonce'; }
function esc_url($value) { return esc_attr($value); }
$GLOBALS['clock_options']['rumble_reporting_cache_salt'] = 'fixture';
$_GET = ['start_date'=>'2026-01-01','end_date'=>'2026-01-21'];
$fixture_range = rumble_reporting_requested_range();
$fixture_data = rumble_reporting_dataset([], $fixture_range);
$fixture_data['performance'] = $report;
$fixture_data['daily'][0]['entered'] = 3;
$fixture_data['daily'][0]['completed'] = 2;
$GLOBALS['report_fixture_bundle'] = ['rows'=>[], 'data'=>$fixture_data, 'todo_timeliness'=>[]];
ob_start(); rumble_render_reporting_screen(); $page = ob_get_clean();
same(str_contains($page, 'name="start_date"') && str_contains($page, 'name="end_date"'), true, 'Full page retains date range filter');
same(str_contains($page, 'Avg production time · #2'), true, 'Main summary highlights production timing');
same(str_contains($page, 'Slowest orders completed') || str_contains($page, 'Oldest open orders right now'), false, 'Removed detail tables absent from rendered page');
file_put_contents('/tmp/rumble-report-fixture.html', '<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="file://'.realpath(__DIR__.'/../assets/front.css').'"></head><body class="rumble-kiosk"><main class="rumble-main">'.$page.'</main></body></html>');
echo "Passed $checks checks including reporting performance. No database used.\n";
$repair_at = strtotime('2026-08-17 16:44:11 UTC');
$original_at = strtotime('2025-09-04 20:11:28 UTC');
$repairs = rumble_reporting_completion_repair_map(
 [['order_id'=>39859, 'restored_at'=>'2026-08-17 16:44:11'], ['order_id'=>99, 'restored_at'=>'2026-08-17 16:44:11']],
 [['order_id'=>39859, 'completed_at'=>'2025-09-04 20:11:28'], ['order_id'=>39859, 'completed_at'=>'2026-08-17 16:44:11']]
);
same(rumble_reporting_effective_completion(39859, $repair_at, $repairs), $original_at, 'Repair uses original completion, not restoration note');
same(rumble_reporting_effective_completion(39859, $repair_at+86400, $repairs), $repair_at+86400, 'Later genuine completion preserved');
same(rumble_reporting_effective_completion(123, $repair_at, $repairs), $repair_at, 'Unrelated completion unchanged');
same(rumble_reporting_effective_completion(99, $repair_at, $repairs), 0, 'Missing original evidence excluded without guessing');
same(rumble_reporting_effective_completion(39859, 0, $repairs), 0, 'No completion stays unknown');
echo "Passed $checks checks including restoration completion dates. No database used.\n";

$decor_rows = [
 ['order_id'=>1, 'decor_methods'=>['Embroidery', 'DTF']],
 ['order_id'=>2, 'decor_methods'=>['Screen Print']],
 ['order_id'=>3, 'decor_methods'=>[]],
 ['order_id'=>4, 'decor_methods'=>['Legacy custom']],
];
$_GET = [];
$filters = rumble_reporting_decor_filters($decor_rows);
same(rumble_reporting_filter_decor_rows($decor_rows, $filters['queue_age']), $decor_rows, 'Default all includes missing and legacy methods');
$_GET = ['queue_age_decor'=>['Embroidery','DTF'], 'queue_performance_decor'=>[''], 'order_flow_decor'=>['No decor method']];
$filters = rumble_reporting_decor_filters($decor_rows);
same(array_column(rumble_reporting_filter_decor_rows($decor_rows, $filters['queue_age']), 'order_id'), [1], 'Multiple matching methods count one order');
same(rumble_reporting_filter_decor_rows($decor_rows, $filters['queue_performance']), [], 'Unchecked methods produce no matching orders');
same(array_column(rumble_reporting_filter_decor_rows($decor_rows, $filters['order_flow']), 'order_id'), [3], 'Missing methods can be selected independently');
ob_start(); rumble_reporting_render_decor_filter('queue_age', $filters, $fixture_range); $filter_html = ob_get_clean();
same(str_contains($filter_html, 'value="No decor method"') && str_contains($filter_html, 'name="queue_performance_decor[]" value=""'), true, 'Applying preserves other section filters including empty selection');
same(substr_count($page, 'class="rumble-report-decor-filter"'), 3, 'All three requested sections have dropdown forms');
echo "Passed $checks checks including decor method filters. No database used.\n";
// Metadata lookup stays bounded and honors the editor's key precedence.
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
function absint($value) { return abs((int) $value); }
$wpdb = new class {
  public $prefix = 'wp_';
  public $calls = 0;
  public function get_results($sql, $format) {
    $this->calls++;
    return $this->calls > 1 ? [] : [
      ['order_id'=>1, 'order_item_id'=>10, 'meta_key'=>'Decor Method', 'meta_value'=>'Embroidery, DTF'],
      ['order_id'=>1, 'order_item_id'=>10, 'meta_key'=>'Production', 'meta_value'=>'Screen Print'],
      ['order_id'=>1, 'order_item_id'=>11, 'meta_key'=>'decor_method', 'meta_value'=>'DTF'],
      ['order_id'=>2, 'order_item_id'=>12, 'meta_key'=>'Production', 'meta_value'=>'Screen Print'],
    ];
  }
};
same(rumble_reporting_order_decor_methods(range(1,251)), [1=>['Embroidery','DTF'],2=>['Screen Print']], 'Targeted metadata lookup preserves precedence, legacy keys and unique methods');
same($wpdb->calls, 2, 'Metadata queries use bounded batches');
echo "Passed $checks checks including batched decor metadata. No database used.\n";
