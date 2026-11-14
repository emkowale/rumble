<?php
// Daily historical queue snapshots, without WordPress/database writes.
require __DIR__.'/order-clocks.php';
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_attr($v) { return esc_html($v); }
$t = strtotime('2026-01-01 UTC');
$h = HOUR_IN_SECONDS;
$range = ['start_ts'=>$t, 'end_ts'=>$t + 6*DAY_IN_SECONDS-1, 'timezone'=>new DateTimeZone('UTC')];
$o = new WC_Order('rumble-draft', $t);
$o->meta['_rumble_order_clock'] = rumble_order_clock_state($o, $t);
function queue_move($o, $status, $at) {
  $from = $o->status;
  $interval = move_clock($o, $status, $at);
  $o->meta['_rumble_status_history'][] = array_merge(['from'=>$from, 'to'=>$status], $interval);
}
queue_move($o, 'quote', $t+12*$h);
queue_move($o, 'processing', $t+24*$h);
queue_move($o, 'investigating', $t+48*$h);
queue_move($o, 'processing', $t+72*$h);
queue_move($o, 'waiting-payment', $t+96*$h);
queue_move($o, 'ready-pickup', $t+120*$h);
$now = $t+132*$h;
$clock = rumble_order_clock_snapshot($o, $now);
$intervals = rumble_reporting_queue_intervals($o, $clock, $now);
$row = ['clock_recorded'=>true, 'clock_partial_history'=>false, 'queue_intervals'=>$intervals];
$daily = rumble_reporting_queue_daily([$row], $range, $now);
same(round($daily[0]['preproduction'], 2), 24.0, 'Draft and quote transitions accumulate in same queue');
same($daily[1]['preproduction'], 0, 'Job stops contributing after leaving draft queue');
same(round($daily[1]['production'], 2), 24.0, 'Production snapshot excludes future transitions');
same($daily[2]['production'], 0, 'Investigating removes paused job from queue');
same(round($daily[3]['production'], 2), 48.0, 'Returning resumes prior production time without investigation');
same($daily[4]['production'], 0, 'Payment waiting does not contribute to production');
same($daily[5]['fulfillment'], 12, 'Today snapshot ends now rather than midnight');
same($daily[5]['counts']['fulfillment'], 1, 'Daily sample count recorded');
$second = array_replace($row, ['queue_intervals'=>[['status'=>'processing', 'start'=>$t+36*$h, 'end'=>$now+1]]]);
$avg = rumble_reporting_queue_daily([$row, $second], $range, $now);
same(round($avg[1]['production'],2), 36.0, 'Total sums accumulated hours of both jobs present at snapshot');
$excluded = array_replace($row, ['clock_partial_history'=>true]);
same(rumble_reporting_queue_daily([$excluded], $range, $now)[0]['preproduction'], 0, 'Excluded histories contribute no hours');
$o->meta['_rumble_status_history'][0]['from_exited_at_utc']--;
same(rumble_reporting_queue_intervals($o, $clock, $now), [], 'Broken history excluded rather than understating ages');
$future = rumble_reporting_queue_daily([$row], array_replace($range, ['end_ts'=>$t+8*DAY_IN_SECONDS-1]), $now);
same($future[6]['fulfillment'], null, 'Future dates are gaps');
$dst_range = ['start_ts'=>strtotime('2026-10-31 00:00 America/Detroit'), 'end_ts'=>strtotime('2026-11-02 23:59:59 America/Detroit'), 'timezone'=>new DateTimeZone('America/Detroit')];
$dst_row = array_replace($row, ['queue_intervals'=>[['status'=>'processing','start'=>$dst_range['start_ts'],'end'=>$dst_range['end_ts']+2]]]);
$dst = rumble_reporting_queue_daily([$dst_row], $dst_range, $dst_range['end_ts']);
same(count($dst), 3, 'DST uses calendar days');
same(round($dst[1]['production'],2), 49.0, 'Fall-back day contributes 25 elapsed hours');
ob_start(); rumble_reporting_render_queue_daily($daily); $html = ob_get_clean();
same(substr_count($html, '<svg '), 1, 'All queues share one chart');
same(str_contains($html,'#1 Draft / quote') && str_contains($html,'#2 Production') && str_contains($html,'#3 Ready'), true, 'Three labeled queue lines');
same(str_contains($html,'0.5 days · 1 jobs'), true, 'Point tooltip provides age and sample size');
echo "Passed $checks checks including daily queues. No database used.\n";
function wp_timezone() { return new DateTimeZone('America/Detroit'); }
$tz = wp_timezone();
$wall = strtotime('2026-06-03 13:50:40 UTC');
same(rumble_reporting_legacy_timestamp($wall, $tz), strtotime('2026-06-03 17:50:40 UTC'), 'Legacy local timestamp converted to UTC');
same(rumble_reporting_legacy_timestamp(strtotime('2026-01-03 13:50:40 UTC'), $tz), strtotime('2026-01-03 18:50:40 UTC'), 'Winter offset is determined at event date');
same(rumble_reporting_legacy_timestamp(strtotime('2026-11-01 01:30:00 UTC'), $tz), null, 'Ambiguous fall-back wall time excluded');
same(rumble_reporting_legacy_timestamp(strtotime('2026-03-08 02:30:00 UTC'), $tz), null, 'Nonexistent spring-forward wall time excluded');
$old = new WC_Order('ready-pickup', strtotime('2026-05-01 UTC'));
$old->meta['_rumble_status_history'] = [
 ['from'=>'pending','to'=>'processing','at'=>strtotime('2026-06-03 08:00 UTC')],
 ['from'=>'processing','to'=>'investigating','at'=>strtotime('2026-06-04 08:00 UTC')],
 ['from'=>'investigating','to'=>'processing','at'=>strtotime('2026-06-05 08:00 UTC')],
 ['from'=>'processing','to'=>'ready-pickup','at_utc'=>strtotime('2026-06-06 12:00 UTC')],
];
$old_now = strtotime('2026-06-07 12:00 UTC');
$recovered = rumble_reporting_queue_history($old, ['partial_history'=>true], $old_now);
same(count($recovered['intervals']),4,'Legacy and UTC events form a continuous recovered history');
same($recovered['intervals'][0]['start'],strtotime('2026-06-03 12:00 UTC'),'Recovery starts at first recorded entry, never backdated creation');
same($recovered['partial'],true,'Recovered history is explicitly partial');
$old_range=['start_ts'=>strtotime('2026-06-03 UTC'),'end_ts'=>$old_now,'timezone'=>new DateTimeZone('UTC')];
$old_row=['queue_history_available'=>true,'queue_history_partial'=>true,'queue_intervals'=>$recovered['intervals']];
$points=rumble_reporting_queue_daily([$old_row],$old_range,$old_now);
same(round($points[2]['production'],2),36.0,'Recovered production age excludes investigation pause');
same($points[2]['partial_counts']['production'],1,'Partial sample is visible for each day');
same($points[3]['production'],0,'Historical departure removes recovered job');
same($points[4]['fulfillment'],24,'Legacy jobs without new clock are included');
$old->meta['_rumble_status_history'][1]['from']='quote';
$broken=rumble_reporting_queue_history($old, [], $old_now);
same(count($broken['intervals']),3,'Broken status chain omits unknown interval');
ob_start();rumble_reporting_render_queue_daily($points);$html=ob_get_clean();
same(str_contains($html,'1 with partial history (recorded time only)'),true,'Partial-history tooltip clearly labeled');
echo "Passed $checks checks including recovered history. No database used.\n";

$departures = rumble_reporting_queue_departures([$row, $second], $range, $now);
same($departures[1]['preproduction'], 24, 'Departure includes time in all draft/quote statuses');
same($departures[1]['counts']['preproduction'], 1, 'One sample per departing job');
same($departures[2]['production'], null, 'Investigation pause is not departure');
same($departures[4]['production'], 48, 'Departing job includes earlier production time and excludes pause');
same($departures[4]['counts']['production'], 1, 'Still active second job is excluded');
same($departures[5]['fulfillment'], null, 'Ongoing ready job has no departure yet');
$narrow = rumble_reporting_queue_departures([$row], array_replace($range, ['start_ts'=>$t+4*DAY_IN_SECONDS]), $now);
same($narrow[0]['production'], 48, 'Departure in range includes time before selected range');
$third = array_replace($row, ['queue_intervals'=>[
 ['status'=>'processing','start'=>$t+84*$h,'end'=>$t+96*$h],
 ['status'=>'ready-ship','start'=>$t+96*$h,'end'=>$now+1],
]]);
$averages = rumble_reporting_queue_departures([$row, $third], $range, $now);
same($averages[4]['production'], 30, 'Two departing jobs average 48 and 12 hours');
same($averages[4]['counts']['production'], 2, 'Both departing jobs counted');
ob_start(); rumble_reporting_render_queue_daily($averages, true); $html = ob_get_clean();
same(str_contains($html, 'Queue performance · selected date range'), true, 'New chart has its own heading');
same(substr_count($html, '<svg '), 1, 'Departure averages share one three-line chart');
echo "Passed $checks checks including per-job queue departures. No database used.\n";

$rolling = rumble_reporting_queue_departures([$row, $third], $range, $now, true);
same($rolling[5]['production'], 30, 'Rolling average retains departures on days with no departures');
same($rolling[5]['counts']['production'], 2, 'Rolling sample count is jobs, not days');
$late_range = array_replace($range, ['start_ts'=>$t+34*DAY_IN_SECONDS, 'end_ts'=>$t+35*DAY_IN_SECONDS-1]);
$late = rumble_reporting_queue_departures([$row], $late_range, $t+35*DAY_IN_SECONDS, true);
same($late[0]['production'], null, 'Departures older than 30 calendar days expire');
$compare = rumble_reporting_queue_comparison([$row], $range, $now);
same($compare['current']['production'], 48, 'Latest comparison includes recent job');
same($compare['previous']['production'], null, 'Missing previous sample stays null');
echo "Passed $checks checks including rolling averages. No database used.\n";
$repeat = array_replace($row, ['queue_intervals'=>[
 ['status'=>'processing','start'=>$t,'end'=>$t+12*$h],
 ['status'=>'waiting-payment','start'=>$t+12*$h,'end'=>$t+24*$h],
 ['status'=>'processing','start'=>$t+24*$h,'end'=>$t+36*$h],
 ['status'=>'ready-ship','start'=>$t+36*$h,'end'=>$now+1],
]]);
$repeat_points = rumble_reporting_queue_departures([$repeat], $range, $now, true);
same($repeat_points[2]['counts']['production'], 1, 'Returning job counts once across rolling window');
same($repeat_points[2]['production'], 24, 'Returning job uses accumulated time at latest departure');
$past = array_replace($row, ['queue_intervals'=>[
 ['status'=>'processing','start'=>$t-8*DAY_IN_SECONDS,'end'=>$t-4*DAY_IN_SECONDS],
 ['status'=>'ready-ship','start'=>$t-4*DAY_IN_SECONDS,'end'=>$now+1],
]]);
$comparison = rumble_reporting_queue_comparison([$row, $past], $range, $now);
same($comparison['previous']['production'], 96, 'Comparison uses the preceding selected-length range');
same($comparison['current']['production'], 48, 'Comparison windows do not mix older departures');
echo "Passed $checks checks including repeat jobs and previous period. No database used.\n";

$week = ['start_ts'=>$t, 'end_ts'=>$t+7*DAY_IN_SECONDS-1, 'timezone'=>new DateTimeZone('UTC')];
$weekly = rumble_reporting_queue_comparison([$row, $past, $repeat], $week, $now);
same($weekly['current']['start'], '2026-01-01', 'Current week begins at selected start');
same($weekly['current']['end'], '2026-01-07', 'Current week ends at selected end even when future');
same($weekly['previous']['start'], '2025-12-25', 'Previous week has same seven calendar days');
same($weekly['previous']['end'], '2025-12-31', 'Previous week ends immediately before selection');
same($weekly['current']['counts']['production'], 2, 'Period counts repeat departures once per job');
same($weekly['current']['production'], 36, 'Period uses latest departure per job and excludes previous week');
same($weekly['previous']['production'], 96, 'Previous week includes its departures only');
$dst_compare = rumble_reporting_queue_comparison([], $dst_range, $dst_range['end_ts']);
same($dst_compare['previous']['start'], '2026-10-28', 'DST comparison uses equal calendar-day lengths');
same($dst_compare['previous']['end'], '2026-10-30', 'DST comparison remains adjacent');
ob_start(); rumble_reporting_render_queue_daily($departures, true, $weekly); $html = ob_get_clean();
same(str_contains($html, '2026-01-01 through 2026-01-07 compared with 2025-12-25 through 2025-12-31'), true, 'Comparison displays both exact ranges');
same(str_contains($html, '30-day'), false, 'Performance no longer labels a fixed 30-day window');
echo "Passed $checks checks including selected-range comparisons. No database used.\n";

// Friday clear-out removes every departing job's accumulated hours.
$friday = strtotime('2026-01-02 UTC');
$clearout_range = ['start_ts'=>$t, 'end_ts'=>$t+3*DAY_IN_SECONDS-1, 'timezone'=>new DateTimeZone('UTC')];
$clearout_rows = [];
foreach ([10, 20] as $age_days) {
  $clearout_rows[] = array_replace($row, ['queue_intervals'=>[
    ['status'=>'processing', 'start'=>$t-$age_days*DAY_IN_SECONDS, 'end'=>$friday+12*$h],
    ['status'=>'completed', 'start'=>$friday+12*$h, 'end'=>$t+3*DAY_IN_SECONDS+1],
  ]]);
}
$clearout = rumble_reporting_queue_daily($clearout_rows, $clearout_range, $t+3*DAY_IN_SECONDS);
same(round($clearout[0]['production']), 768.0, 'Thursday sums both old jobs rather than averaging');
same($clearout[1]['production'], 0, 'Friday completion returns all hours and draws a drop to zero');
same($clearout[1]['counts']['production'], 0, 'Completed jobs leave the daily sample');
same($clearout[2]['production'], 0, 'Empty queue remains zero');
ob_start(); rumble_reporting_render_queue_daily($clearout); $html = ob_get_clean();
same(str_contains($html, 'Daily average TOTAL time in each queue'), true, 'Requested heading shown');
same(str_contains($html, 'Total days in queue'), true, 'Axis identifies totals');
same(str_contains($html, '0 days · 0 jobs'), false, 'Trailing empty queues do not pull lines down to zero');
echo "Passed $checks checks including total queue hours and Friday clear-out. No database used.\n";

// Connect Friday to Monday without inventing weekend values or future points.
$gap_points = [];
foreach ([12, null, null, 6, null] as $i => $hours) {
  $gap_points[] = ['key'=>'2026-01-'.(2+$i), 'label'=>'Day '.$i,
    'preproduction'=>null, 'production'=>$hours, 'fulfillment'=>null,
    'counts'=>['preproduction'=>0, 'production'=>$hours === null ? 0 : 1, 'fulfillment'=>0]];
}
ob_start(); rumble_reporting_render_queue_daily($gap_points, true); $html = ob_get_clean();
same(substr_count($html, 'stroke-width="3"'), 1, 'Performance connects across weekend gap');
same(substr_count($html, '<circle '), 2, 'Only actual departure days have points');
same(str_contains($html, 'x1="65"'), true, 'Connection starts at first observed day');
same(str_contains($html, 'x2="515"'), true, 'Connection ends at next observed day, before future gap');
ob_start(); rumble_reporting_render_queue_daily($gap_points); $html = ob_get_clean();
same(substr_count($html, 'stroke-width="3"'), 0, 'Queue totals retain missing-history gaps');
echo "Passed $checks checks including connected performance lines. No database used.\n";

$tail_points = [];
foreach ([12, 0, 6, 0, 0, null] as $i => $hours) {
  $tail_points[] = ['key'=>'tail-'.$i, 'label'=>'Day '.$i,
    'preproduction'=>$i === 1 ? 9 : 0, 'production'=>$hours, 'fulfillment'=>0,
    'counts'=>['preproduction'=>1, 'production'=>$hours ? 1 : 0, 'fulfillment'=>0]];
}
ob_start(); rumble_reporting_render_queue_daily($tail_points); $html = ob_get_clean();
same(str_contains($html, 'tail-1 · #2 Production total: 0 days'), true, 'Interior clear-out still plots zero');
same(str_contains($html, 'tail-2 · #2 Production total: 0.25 days'), true, 'Total line retains last nonzero point');
same(str_contains($html, 'tail-3 ·'), false, 'Trailing zero points omitted');
same(str_contains($html, 'tail-4 ·'), false, 'Entire trailing zero run omitted');
same(str_contains($html, '#3 Ready: 0 days'), false, 'All-zero queue does not add a baseline');
same(str_contains($html, 'tail-1 · #1 Draft / quote: 0.38 days'), true, 'Each queue keeps its own last nonzero point');
same($tail_points[3]['production'], 0, 'Rendering does not change underlying totals');
echo "Passed $checks checks including omitted trailing queue zeroes. No database used.\n";

ob_start(); rumble_reporting_render_queue_daily($departures, true, $weekly); $html = ob_get_clean();
same(str_contains($html, '4 days → 1.5 days'), true, 'Comparison converts 96 and 36 hours to days');
same(str_contains($html, 'Average days in queue'), true, 'Performance axis uses days');
same(str_contains($html, 'in hours'), false, 'Chart accessible labels use days');
echo "Passed $checks checks including queue display in days. No database used.\n";

$status_row = array_replace($row, ['queue_intervals'=>[
 ['status'=>'ecom','start'=>$t,'end'=>$t+6*$h],
 ['status'=>'on-hold','start'=>$t+6*$h,'end'=>$t+12*$h],
 ['status'=>'on-order','start'=>$t+12*$h,'end'=>$t+36*$h],
 ['status'=>'processing','start'=>$t+36*$h,'end'=>$t+48*$h],
 ['status'=>'investigating','start'=>$t+48*$h,'end'=>$t+60*$h],
 ['status'=>'processing','start'=>$t+60*$h,'end'=>$t+84*$h],
 ['status'=>'ready-ship','start'=>$t+84*$h,'end'=>$now+1],
]]);
$status_daily = rumble_reporting_queue_daily([$status_row], $range, $now);
same(round($status_daily[0]['production_on_order'], 2), 12.0, 'Live status ages include only that status');
same($status_daily[0]['production_order_goods'], 0, 'Leaving status removes its live contribution');
same(round($status_daily[1]['production_processing'], 2), 12.0, 'Processing excludes prior production statuses');
same(round($status_daily[2]['production_processing'], 2), 24.0, 'Returning processing resumes prior time and excludes investigation');
$status_departures = rumble_reporting_queue_departures([$status_row], $range, $now);
same($status_departures[0]['production_order_goods'], 12, 'Legacy and current Order Goods form one status');
same($status_departures[0]['counts']['production_order_goods'], 1, 'Equivalent Order Goods transition does not duplicate departure');
same($status_departures[1]['production_on_order'], 24, 'Movement within production records status departure');
same($status_departures[2]['production_processing'], null, 'Investigation pause does not record status departure');
same($status_departures[3]['production_processing'], 36, 'Processing departure accumulates revisits without pause time');
same($status_departures[3]['production'], 72, 'Production total retains all production status time');
$status_comparison = rumble_reporting_queue_comparison([$status_row], $range, $now);
same($status_comparison['current']['production_on_order'], 24, 'Comparison includes individual production statuses');
ob_start(); rumble_reporting_render_queue_daily($status_departures, true, $status_comparison); $html=ob_get_clean();
same(substr_count($html, 'data-rumble-queue-toggle='), 6, 'Each graph has six independent queue and status checkboxes');
same(substr_count($html, 'data-queue-series='), 6, 'Each checkbox has its own series');
same(count(array_unique(array_column(rumble_reporting_queue_series(), 1))), 6, 'All lines have distinct colors');
same(str_contains($html, 'Order Goods') && str_contains($html, 'On Order') && str_contains($html, 'Processing'), true, 'All production statuses labeled');
echo "Passed $checks checks including individual production status lines. No database used.\n";
