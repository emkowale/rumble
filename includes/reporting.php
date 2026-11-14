<?php
if (!defined('ABSPATH')) exit;

function rumble_reporting_active_statuses(){
  return ['rumble-draft', 'art-approval', 'quote', 'pending', 'waiting-payment', 'investigating', 'ecom', 'on-hold', 'on-order', 'ready-pickup', 'ready-ship', 'ready-delivery', 'processing'];
}

function rumble_reporting_completed_statuses(){
  return ['completed'];
}

function rumble_reporting_duration_label($hours){
  $hours = max(0, (float) $hours);
  if ($hours <= 0) return '0h';
  if ($hours < 24) return max(1, (int) round($hours)).'h';
  $days = floor($hours / 24);
  $remaining = (int) round($hours - ($days * 24));
  return $remaining > 0 ? $days.'d '.$remaining.'h' : $days.'d';
}

function rumble_reporting_status_started_at(WC_Order $order){
  $meta_started = (int) $order->get_meta('_rumble_status_started_at');
  if ($meta_started > 0) return $meta_started;

  $current = $order->get_status();
  $current_label = function_exists('rumble_order_status_label') ? rumble_order_status_label($current) : wc_get_order_status_name($current);
  $notes = function_exists('wc_get_order_notes') ? wc_get_order_notes([
    'order_id' => $order->get_id(),
    'type' => 'internal',
    'orderby' => 'date_created',
    'order' => 'DESC',
    'limit' => 40,
  ]) : [];

  foreach ($notes as $note) {
    $content = wp_strip_all_tags((string) $note->content);
    if (stripos($content, 'status changed') === false) continue;
    if (stripos($content, ' to '.$current_label) === false && stripos($content, ' to '.$current) === false) continue;
    if ($note->date_created) return $note->date_created->getTimestamp();
  }

  $created = $order->get_date_created();
  return $created ? $created->getTimestamp() : current_time('timestamp');
}

// Read only decor metadata: loading every item's full metadata can exhaust
// memory on historical reports. WooCommerce item tables are shared by HPOS.
function rumble_reporting_order_decor_methods(array $order_ids){
  global $wpdb;
  $methods = [];
  $keys = ['Decor Method', 'Decoration Method', 'Production', 'decor_method', 'Print Location'];
  foreach (array_chunk($order_ids, 250) as $chunk) {
    $ids = implode(',', array_map('absint', $chunk));
    $records = $wpdb->get_results("SELECT i.order_id, i.order_item_id, m.meta_key, m.meta_value
      FROM {$wpdb->prefix}woocommerce_order_items i
      INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id
      WHERE i.order_id IN ($ids) AND i.order_item_type = 'line_item'
      AND m.meta_key IN ('Decor Method', 'Decoration Method', 'Production', 'decor_method', 'Print Location')", ARRAY_A);
    $items = [];
    foreach ($records as $record) $items[$record['order_id']][$record['order_item_id']][$record['meta_key']] = $record['meta_value'];
    foreach ($items as $order_id => $lines) {
      foreach ($lines as $meta) {
        foreach ($keys as $key) {
          $value = trim((string) ($meta[$key] ?? ''));
          if ($value === '') continue;
          foreach (explode(',', $value) as $method) {
            $method = trim($method);
            if ($method !== '') $methods[$order_id][$method] = $method;
          }
          break;
        }
      }
    }
  }
  return array_map('array_values', $methods);
}

function rumble_reporting_decor_filters(array $rows){
  $options = ['Screen Print', 'DTG', 'Embroidery', 'DTF', 'Cut Vinyl', 'Fullfill'];
  foreach ($rows as $row) $options = array_merge($options, $row['decor_methods'] ?? []);
  $options = array_values(array_unique(array_merge($options, ['No decor method'])));
  $filters = [];
  foreach (['queue_age', 'queue_performance', 'order_flow'] as $section) {
    $raw = $_GET[$section.'_decor'] ?? null;
    $selected = is_array($raw) ? array_values(array_intersect($options, array_map(function($value){
      return is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
    }, $raw))) : $options;
    $filters[$section] = ['options' => $options, 'selected' => $selected];
  }
  return $filters;
}

function rumble_reporting_filter_decor_rows(array $rows, array $filter){
  if ($filter['selected'] === $filter['options']) return $rows;
  return array_values(array_filter($rows, function($row) use ($filter){
    return (bool) array_intersect(($row['decor_methods'] ?? []) ?: ['No decor method'], $filter['selected']);
  }));
}

function rumble_reporting_render_decor_filter($section, array $filters, array $range){
  $filter = $filters[$section];
  ?>
  <form class="rumble-report-decor-filter" method="get" action="<?php echo esc_url(home_url('/rumble/reporting/')); ?>">
    <input type="hidden" name="start_date" value="<?php echo esc_attr($range['start']); ?>">
    <input type="hidden" name="end_date" value="<?php echo esc_attr($range['end']); ?>">
    <?php foreach ($filters as $key => $other): if ($key === $section) continue;
      foreach ($other['selected'] ?: [''] as $method): ?>
      <input type="hidden" name="<?php echo esc_attr($key.'_decor[]'); ?>" value="<?php echo esc_attr($method); ?>">
    <?php endforeach; endforeach; ?>
    <span>Decor method</span>
    <details class="rumble-status-dropdown rumble-decor-dropdown">
      <summary aria-label="Filter this section by decor method"><?php echo esc_html($filter['selected'] === $filter['options'] ? 'All decor methods' : (implode(', ', $filter['selected']) ?: 'None selected')); ?></summary>
      <input type="hidden" name="<?php echo esc_attr($section.'_decor[]'); ?>" value="">
      <div>
        <?php foreach ($filter['options'] as $method): ?>
          <label><input type="checkbox" name="<?php echo esc_attr($section.'_decor[]'); ?>" value="<?php echo esc_attr($method); ?>" <?php checked(in_array($method, $filter['selected'], true)); ?>> <?php echo esc_html($method); ?></label>
        <?php endforeach; ?>
      </div>
    </details>
    <button type="submit">Apply</button>
    <p class="rumble-report-note">Orders matching any selected method count once. “No decor method” includes orders without a recorded method.</p>
  </form>
  <?php
}

function rumble_reporting_order_assignees(WC_Order $order){
  $names = [];
  foreach (['_rumble_entered_by', '_rumble_inside_sales', '_rumble_outside_sales', '_rumble_designer'] as $meta_key) {
    $name = rumble_employee_canonical_name($order->get_meta($meta_key));
    if ($name !== '') $names[$name] = $name;
  }
  return array_values($names);
}

function rumble_reporting_parse_date_input($value, DateTimeZone $timezone, DateTimeImmutable $fallback){
  $value = is_string($value) ? trim($value) : '';
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return $fallback;
  $date = DateTimeImmutable::createFromFormat('Y-m-d', $value, $timezone);
  return $date instanceof DateTimeImmutable ? $date : $fallback;
}

function rumble_reporting_requested_range(){
  $timezone = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone(wp_timezone_string() ?: 'UTC');
  $today = new DateTimeImmutable(current_time('Y-m-d'), $timezone);
  $default_end = $today;
  $default_start = $today->modify('-13 days');

  $start = rumble_reporting_parse_date_input($_GET['start_date'] ?? '', $timezone, $default_start);
  $end = rumble_reporting_parse_date_input($_GET['end_date'] ?? '', $timezone, $default_end);

  if ($start > $end) {
    $tmp = $start;
    $start = $end;
    $end = $tmp;
  }

  return [
    'timezone' => $timezone,
    'start' => $start->format('Y-m-d'),
    'end' => $end->format('Y-m-d'),
    'start_ts' => $start->setTime(0, 0, 0)->getTimestamp(),
    'end_ts' => $end->setTime(23, 59, 59)->getTimestamp(),
    'days' => ((int) $start->diff($end)->format('%a')) + 1,
    'label' => $start->format('M j, Y').' - '.$end->format('M j, Y'),
  ];
}

function rumble_reporting_cache_salt(){
  $salt = get_option('rumble_reporting_cache_salt', '');
  if (!is_string($salt) || $salt === '') {
    $salt = (string) time();
    update_option('rumble_reporting_cache_salt', $salt, false);
  }
  return $salt;
}

function rumble_reporting_bump_cache_salt(){
  update_option('rumble_reporting_cache_salt', (string) microtime(true), false);
}

function rumble_reporting_maybe_bump_cache_on_order_meta($meta_id, $object_id, $meta_key){
  if (get_post_type((int) $object_id) !== 'shop_order') return;
  if (strpos((string) $meta_key, '_rumble_') !== 0) return;
  rumble_reporting_bump_cache_salt();
}
add_action('added_post_meta', 'rumble_reporting_maybe_bump_cache_on_order_meta', 10, 3);
add_action('updated_post_meta', 'rumble_reporting_maybe_bump_cache_on_order_meta', 10, 3);
add_action('deleted_post_meta', 'rumble_reporting_maybe_bump_cache_on_order_meta', 10, 3);

function rumble_reporting_bundle_cache_key(array $range){
  return 'rumble_reporting_bundle_'.md5(wp_json_encode([
    'start' => $range['start'],
    'end' => $range['end'],
    'salt' => rumble_reporting_cache_salt(),
    'clock_version' => 11,
  ]));
}

function rumble_reporting_bundle(array $range, $force_refresh = false){
  $cache_key = rumble_reporting_bundle_cache_key($range);
  if (!$force_refresh) {
    $cached = get_transient($cache_key);
    if (is_array($cached) && isset($cached['rows'], $cached['data'], $cached['todo_timeliness'], $cached['data']['queue_departures'], $cached['data']['queue_comparison'])) {
      return $cached;
    }
  }

  $rows = rumble_reporting_order_rows($range);
  $data = rumble_reporting_dataset($rows, $range);
  $todo_timeliness = rumble_reporting_todo_timeliness($range);
  $bundle = [
    'rows' => $rows,
    'data' => $data,
    'todo_timeliness' => $todo_timeliness,
    'generated_at' => time(),
  ];

  set_transient($cache_key, $bundle, 10 * MINUTE_IN_SECONDS);
  return $bundle;
}

function rumble_reporting_in_range($timestamp, array $range){
  $timestamp = (int) $timestamp;
  return $timestamp >= $range['start_ts'] && $timestamp <= $range['end_ts'];
}

function rumble_reporting_collect_order_ids(array $query_args){
  if (!function_exists('wc_get_orders')) return [];
  $ids = wc_get_orders(array_merge($query_args, [
    'limit' => -1,
    'return' => 'ids',
  ]));
  return array_values(array_unique(array_map('absint', is_array($ids) ? $ids : [])));
}

function rumble_reporting_title_from_order(WC_Order $order){
  $job_name = rumble_clean($order->get_meta('_rumble_job_name'));
  if ($job_name !== '') return $job_name;
  foreach ($order->get_items() as $item) {
    $name = rumble_clean($item->get_name());
    if ($name !== '') return $name;
  }
  return 'Order';
}

// Repair restorations are administrative events, not new production output.
// Read the original completion evidence without changing operational order data.
function rumble_reporting_completion_repairs(){
  global $wpdb;
  $marker = 'Rumble: restored after incorrect popup duplicate cancellation on August 17, 2026.';
  $restorations = $wpdb->get_results($wpdb->prepare(
    "SELECT comment_post_ID AS order_id, comment_date_gmt AS restored_at FROM {$wpdb->comments} WHERE comment_type = 'order_note' AND comment_content LIKE %s",
    $wpdb->esc_like($marker).'%Order status changed from Cancelled to Completed.'
  ), ARRAY_A);
  if (!$restorations) return [];
  $ids = implode(',', array_unique(array_map('intval', array_column($restorations, 'order_id'))));
  $notes = $wpdb->get_results(
    "SELECT comment_post_ID AS order_id, comment_date_gmt AS completed_at FROM {$wpdb->comments} WHERE comment_post_ID IN ($ids) AND comment_type = 'order_note' AND comment_content LIKE '%Order status changed from % to Completed.' ORDER BY comment_date_gmt, comment_ID",
    ARRAY_A
  );
  return rumble_reporting_completion_repair_map($restorations, $notes);
}

function rumble_reporting_completion_repair_map(array $restorations, array $notes){
  $map = [];
  foreach ($restorations as $restoration) {
    $at = strtotime($restoration['restored_at'].' UTC');
    if ($at === false) continue;
    $map[(int) $restoration['order_id']] = ['restored_at' => $at, 'original_at' => 0];
  }
  foreach ($notes as $note) {
    $id = (int) $note['order_id'];
    if (!isset($map[$id])) continue;
    $at = strtotime($note['completed_at'].' UTC');
    if ($at !== false && $at < $map[$id]['restored_at']) $map[$id]['original_at'] = max($map[$id]['original_at'], $at);
  }
  return $map;
}

function rumble_reporting_effective_completion($order_id, $completed_ts, array $repairs){
  $repair = $repairs[$order_id] ?? null;
  // Preserve a later real completion after a job was reopened.
  if (!$repair || abs($completed_ts - $repair['restored_at']) > 5) return $completed_ts;
  // No original evidence means unknown, never an invented completion date.
  return $repair['original_at'];
}

function rumble_reporting_order_rows(array $range){
  if (!function_exists('wc_get_orders')) return [];

  $statuses = array_values(array_unique(array_merge(
    rumble_reporting_active_statuses(),
    rumble_reporting_completed_statuses()
  )));
  $query_statuses = array_values(array_unique(array_merge($statuses, array_map(function($status){
    return 'wc-'.$status;
  }, $statuses))));
  $active_statuses = rumble_reporting_active_statuses();
  $completed_statuses = rumble_reporting_completed_statuses();
  $order_ids = array_merge(
    rumble_reporting_collect_order_ids([
      'orderby' => 'date',
      'order' => 'DESC',
      'status' => $active_statuses,
    ]),
    rumble_reporting_collect_order_ids([
      'orderby' => 'date',
      'order' => 'DESC',
      'status' => $completed_statuses,
      'date_completed' => $range['start'].'...'.$range['end'],
    ]),
    rumble_reporting_collect_order_ids([
      'orderby' => 'date',
      'order' => 'DESC',
      // Historical queue members may now be completed, cancelled or refunded.
      'status' => array_values(array_unique(array_merge($query_statuses, array_keys(wc_get_order_statuses())))),
      'date_created' => '<='.$range['end_ts'],
    ])
  );
  $order_ids = array_values(array_unique(array_filter(array_map('absint', $order_ids))));

  $decor_methods = rumble_reporting_order_decor_methods($order_ids);
  $now = time();
  $completion_repairs = rumble_reporting_completion_repairs();
  $rows = [];

  foreach ($order_ids as $order_id) {
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) continue;

    $created = $order->get_date_created();
    if (!$created) continue;

    $created_ts = $created->getTimestamp();
    $completed = $order->get_date_completed();
    $completed_ts = rumble_reporting_effective_completion($order_id, $completed ? $completed->getTimestamp() : 0, $completion_repairs);
    $status = $order->get_status();
    $is_active = in_array($status, $active_statuses, true);
    $clock = rumble_order_clock_snapshot($order, $now);
    $status_started = $is_active ? $clock['entered_at'] : 0;
    $status_hours = $is_active ? max(0, ($now - $status_started) / HOUR_IN_SECONDS) : 0;
    $production_hours = $clock['seconds']['production'] / HOUR_IN_SECONDS;
    $cycle_hours = $completed_ts > 0 ? max(0, ($completed_ts - $created_ts) / HOUR_IN_SECONDS) : 0;
    $assignees = rumble_reporting_order_assignees($order);
    $customer = $order->get_billing_company();
    if ($customer === '') {
      $customer = trim($order->get_billing_first_name().' '.$order->get_billing_last_name());
    }
    if ($customer === '') {
      $customer = 'Order #'.$order->get_id();
    }

    $queue_history = rumble_reporting_queue_history($order, $clock, $now);
    $rows[] = [
      'order_id' => $order->get_id(),
      'order_number' => $order->get_order_number(),
      'customer' => $customer,
      'title' => rumble_reporting_title_from_order($order),
      'decor_methods' => $decor_methods[$order_id] ?? [],
      'status' => $status,
      'status_label' => function_exists('rumble_order_status_label') ? rumble_order_status_label($status) : wc_get_order_status_name($status),
      'created_ts' => $created_ts,
      'created_label' => date_i18n('M j, Y g:i a', $created_ts),
      'completed_ts' => $completed_ts,
      'completed_label' => $completed_ts ? date_i18n('M j, Y g:i a', $completed_ts) : 'Open',
      'is_active' => $is_active,
      'status_started_ts' => $status_started,
      'status_started_label' => $status_started ? wp_date('M j, Y g:i a', $status_started) : '',
      'status_hours' => $status_hours,
      'status_days' => $status_hours / 24,
      'production_hours' => $production_hours,
      'aging_days' => $clock['production_running'] ? $production_hours / 24 : 0,
      'clock_seconds' => $clock['seconds'],
      'queue_intervals' => $queue_history['intervals'],
      'queue_history_available' => !empty($queue_history['intervals']),
      'queue_history_partial' => $queue_history['partial'],
      'status_seconds' => $clock['status_seconds'],
      'clock_recorded' => is_array($order->get_meta('_rumble_order_clock')),
      'order_value' => (float) $order->get_total(),
      'currency' => $order->get_currency(),
      'clock_tracked_from' => $clock['tracked_from'],
      'clock_partial_history' => $clock['partial_history'],
      'status_duration_label' => $is_active && rumble_order_clock_group($status) === '' ? 'Paused' : rumble_reporting_duration_label($status_hours),
      'cycle_hours' => $cycle_hours,
      'cycle_days' => $cycle_hours / 24,
      'cycle_duration_label' => $cycle_hours > 0 ? rumble_reporting_duration_label($cycle_hours) : '',
      'assignees' => $assignees,
      'assignee_label' => implode(', ', $assignees) ?: 'Unassigned',
      'url' => function_exists('rumble_job_details_url') ? rumble_job_details_url($order->get_id()) : '#',
    ];
  }

  return $rows;
}

function rumble_reporting_todo_timeliness(array $range){
  if (!function_exists('wc_get_orders') || !function_exists('rumble_order_todo_tasks')) return [];

  $status_keys = function_exists('wc_get_order_statuses') ? array_keys(wc_get_order_statuses()) : ['wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed'];
  $query_statuses = [];
  foreach ($status_keys as $status_key) {
    $query_statuses[] = $status_key;
    $query_statuses[] = preg_replace('/^wc-/', '', (string) $status_key);
  }
  $query_statuses = array_values(array_unique(array_filter($query_statuses)));

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => $query_statuses,
    'meta_key' => '_rumble_todo_tasks',
    'meta_compare' => 'EXISTS',
  ]);

  $employees = [];
  $timely_hours = 24;

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    foreach (rumble_order_todo_tasks($order) as $task) {
      if (empty($task['completed_at'])) continue;

      $created_ts = strtotime((string) ($task['created_at'] ?? ''));
      $completed_ts = strtotime((string) ($task['completed_at'] ?? ''));
      if (!$created_ts || !$completed_ts || !rumble_reporting_in_range($completed_ts, $range)) continue;

      $employee = rumble_employee_canonical_name($task['employee'] ?? '');
      if ($employee === '') $employee = 'Unassigned';
      $hours = max(0, ($completed_ts - $created_ts) / HOUR_IN_SECONDS);
      $timely = $hours <= $timely_hours;

      if (!isset($employees[$employee])) {
        $employees[$employee] = [
          'name' => $employee,
          'completed' => 0,
          'timely' => 0,
          'late' => 0,
          'total_hours' => 0,
          'average_hours' => 0,
          'timely_rate' => 0,
          'slowest_hours' => 0,
          'slowest_task' => null,
        ];
      }

      $employees[$employee]['completed']++;
      $employees[$employee]['total_hours'] += $hours;
      if ($timely) $employees[$employee]['timely']++;
      else $employees[$employee]['late']++;
      if ($hours > $employees[$employee]['slowest_hours']) {
        $employees[$employee]['slowest_hours'] = $hours;
        $employees[$employee]['slowest_task'] = [
          'task' => $task['task'] ?? '',
          'order_number' => $order->get_order_number(),
          'url' => function_exists('rumble_job_details_url') ? add_query_arg('todo_id', rawurlencode($task['id']), rumble_job_details_url($order->get_id())) : '#',
          'duration_label' => rumble_reporting_duration_label($hours),
        ];
      }
    }
  }

  foreach ($employees as &$employee) {
    $employee['average_hours'] = $employee['completed'] ? $employee['total_hours'] / $employee['completed'] : 0;
    $employee['timely_rate'] = $employee['completed'] ? ($employee['timely'] / $employee['completed']) * 100 : 0;
  }
  unset($employee);

  $employees = array_values($employees);
  usort($employees, function($a, $b){
    if ((int) round($a['timely_rate']) !== (int) round($b['timely_rate'])) return $b['timely_rate'] <=> $a['timely_rate'];
    if ($a['completed'] !== $b['completed']) return $b['completed'] <=> $a['completed'];
    return $a['average_hours'] <=> $b['average_hours'];
  });

  return $employees;
}

function rumble_reporting_empty_daily_series(array $range){
  $days = [];
  $cursor = $range['start_ts'];
  while ($cursor <= $range['end_ts']) {
    $key = wp_date('Y-m-d', $cursor);
    $days[$key] = [
      'key' => $key,
      'label' => wp_date('M j', $cursor),
      'short_label' => wp_date('n/j', $cursor),
      'entered' => 0,
      'completed' => 0,
    ];
    $timezone = $range['timezone'] ?? new DateTimeZone('UTC');
    $cursor = (new DateTimeImmutable('@'.$cursor))->setTimezone($timezone)->modify('+1 day')->getTimestamp();
  }
  return $days;
}

// Older `at` values are Unix-shaped local wall times, not UTC timestamps.
// Reject DST folds/gaps instead of silently selecting the wrong occurrence.
function rumble_reporting_legacy_timestamp($value, DateTimeZone $timezone){
  if (!is_numeric($value) || (int) $value <= 0) return null;
  $wall = (int) $value;
  $offsets = [];
  foreach ($timezone->getTransitions($wall - 2 * DAY_IN_SECONDS, $wall + 2 * DAY_IN_SECONDS) ?: [] as $transition) $offsets[(int) $transition['offset']] = true;
  $offsets[$timezone->getOffset(new DateTimeImmutable('@'.$wall))] = true;
  $matches = [];
  foreach (array_keys($offsets) as $offset) {
    $utc = $wall - $offset;
    if ((new DateTimeImmutable('@'.$utc))->setTimezone($timezone)->format('Y-m-d H:i:s') === gmdate('Y-m-d H:i:s', $wall)) $matches[] = $utc;
  }
  return count($matches) === 1 ? $matches[0] : null;
}

// Recover reporting intervals without altering original history or live clocks.
function rumble_reporting_queue_history(WC_Order $order, array $clock, $now){
  $history = $order->get_meta('_rumble_status_history');
  $history = is_array($history) ? $history : [];
  $legacy = false;
  foreach ($history as $event) if (is_array($event) && !isset($event['at_utc'])) { $legacy = true; break; }
  if (!$legacy) return ['intervals' => rumble_reporting_queue_intervals($order, $clock, $now), 'partial' => !empty($clock['partial_history'])];

  $timezone = wp_timezone();
  $intervals = [];
  $previous = null;
  foreach ($history as $event) {
    if (!is_array($event) || !isset($event['from'], $event['to'])) { $previous = null; continue; }
    $at = isset($event['at_utc']) ? (int) $event['at_utc'] : rumble_reporting_legacy_timestamp($event['at'] ?? null, $timezone);
    if ($at === null || $at <= 0 || $at > $now) { $previous = null; continue; }
    $from = preg_replace('/^wc-/', '', sanitize_key($event['from']));
    $to = preg_replace('/^wc-/', '', sanitize_key($event['to']));
    if ($previous !== null && $at < $previous['at']) { $previous = null; continue; }
    // A matching pair proves the status throughout this interval. A broken
    // chain provides no evidence of when the missing transition happened.
    if ($previous !== null && $previous['status'] === $from) {
      $intervals[] = ['status' => $from, 'start' => $previous['at'], 'end' => $at];
    }
    $previous = ['status' => $to, 'at' => $at];
  }
  if ($previous !== null && $previous['status'] === $order->get_status()) {
    $intervals[] = ['status' => $previous['status'], 'start' => $previous['at'], 'end' => (int) $now + 1];
  }
  // The first status entry is unknown; recovered totals are observed time,
  // potentially lower bounds, and must remain labeled partial.
  return ['intervals' => $intervals, 'partial' => true];
}

// Use only the UTC intervals recorded by the existing order clock. Local-time
// legacy history cannot safely reconstruct snapshots (especially across DST).
function rumble_reporting_queue_intervals(WC_Order $order, array $clock, $now){
  if (!is_array($order->get_meta('_rumble_order_clock'))) return [];
  $intervals = [];
  foreach ((array) $order->get_meta('_rumble_status_history') as $event) {
    if (!is_array($event) || !isset($event['from_entered_at_utc'], $event['from_exited_at_utc'], $event['from'])) continue;
    $intervals[] = ['status' => $event['from'], 'start' => (int) $event['from_entered_at_utc'], 'end' => (int) $event['from_exited_at_utc']];
  }
  $intervals[] = ['status' => $clock['status'], 'start' => (int) $clock['entered_at'], 'end' => max((int) $clock['entered_at'], (int) $now) + 1];
  usort($intervals, function($a, $b){ return $a['start'] <=> $b['start']; });
  // Missing or overlapping history must not silently understate queue age.
  $cursor = (int) $clock['tracked_from'];
  foreach ($intervals as $interval) {
    if ($interval['start'] !== $cursor || $interval['end'] < $cursor) return [];
    $cursor = $interval['end'];
  }
  return $intervals;
}

// Keep the aggregate queues and expose each production status separately.
function rumble_reporting_queue_series(){
  return [
    'preproduction' => ['#1 Draft / quote', '#2563eb'],
    'production' => ['#2 Production total', '#b45309'],
    'fulfillment' => ['#3 Ready', '#15803d'],
    'production_order_goods' => ['Order Goods', '#c026d3'],
    'production_on_order' => ['On Order', '#0891b2'],
    'production_processing' => ['Processing', '#e11d48'],
  ];
}

function rumble_reporting_interval_queues($status){
  $status = preg_replace('/^wc-/', '', sanitize_key((string) $status));
  $group = rumble_order_clock_group($status);
  if ($group === '') return [];
  $queues = [$group];
  $production = ['on-hold'=>'production_order_goods', 'ecom'=>'production_order_goods', 'on-order'=>'production_on_order', 'processing'=>'production_processing'];
  if (isset($production[$status])) $queues[] = $production[$status];
  return $queues;
}

function rumble_reporting_queue_daily(array $rows, array $range, $now = null){
  $now = $now === null ? time() : (int) $now;
  $timezone = $range['timezone'] ?? new DateTimeZone('UTC');
  $groups = array_keys(rumble_reporting_queue_series());
  $points = [];
  $cursor = (new DateTimeImmutable('@'.$range['start_ts']))->setTimezone($timezone);
  while ($cursor->getTimestamp() <= $range['end_ts']) {
    $next = $cursor->modify('+1 day');
    $at = min($next->getTimestamp() - 1, (int) $range['end_ts'], $now);
    $point = ['key' => $cursor->format('Y-m-d'), 'label' => $cursor->format('M j'), 'counts' => array_fill_keys($groups, 0), 'partial_counts' => array_fill_keys($groups, 0)];
    $totals = array_fill_keys($groups, 0);
    if ($cursor->getTimestamp() <= $now) foreach ($rows as $row) {
      if (array_key_exists('queue_history_available', $row)) {
        if (!$row['queue_history_available']) continue;
      } elseif (empty($row['clock_recorded']) || !empty($row['clock_partial_history'])) continue;
      $ages = array_fill_keys($groups, 0);
      foreach ($row['queue_intervals'] ?? [] as $interval) {
        if ($interval['start'] > $at) break;
        $queues = rumble_reporting_interval_queues($interval['status']);
        foreach ($queues as $group) $ages[$group] += max(0, min($at, $interval['end']) - $interval['start']);
        if ($interval['start'] <= $at && $at < $interval['end']) {
          // Paused/payment/terminal jobs are outside all three live queues.
          foreach ($queues as $group) {
            $totals[$group] += $ages[$group];
            $point['counts'][$group]++;
            if (!empty($row['queue_history_partial'])) $point['partial_counts'][$group]++;
          }
          break;
        }
      }
    }
    // Sum the accumulated ages of jobs present; departures give their time back.
    foreach ($groups as $group) $point[$group] = $cursor->getTimestamp() <= $now ? $totals[$group] / HOUR_IN_SECONDS : null;
    $points[] = $point;
    $cursor = $next;
  }
  return $points;
}

// Daily averages for jobs that leave a queue, rather than live queue ages.
function rumble_reporting_queue_departures(array $rows, array $range, $now = null, $rolling = false){
  $now = $now === null ? time() : (int) $now;
  $groups = array_keys(rumble_reporting_queue_series());
  $points = [];
  $timezone = $range['timezone'] ?? new DateTimeZone('UTC');
  $cursor = (new DateTimeImmutable('@'.$range['start_ts']))->setTimezone($timezone);
  while ($cursor->getTimestamp() <= $range['end_ts']) {
    $key = $cursor->format('Y-m-d');
    $points[$key] = ['key' => $key, 'label' => $cursor->format('M j'), 'counts' => array_fill_keys($groups, 0), 'partial_counts' => array_fill_keys($groups, 0)] + array_fill_keys($groups, null);
    $cursor = $cursor->modify('+1 day');
  }
  $window_days = $rolling === true ? 30 : max(1, (int) $rolling);
  $sample_start = $rolling ? (new DateTimeImmutable('@'.$range['start_ts']))->setTimezone($timezone)->modify('-'.($window_days - 1).' days')->getTimestamp() : $range['start_ts'];
  $samples = [];
  foreach ($rows as $job => $row) {
    if (array_key_exists('queue_history_available', $row)) {
      if (!$row['queue_history_available']) continue;
    } elseif (empty($row['clock_recorded']) || !empty($row['clock_partial_history'])) continue;
    $totals = array_fill_keys($groups, 0);
    $intervals = $row['queue_intervals'] ?? [];
    foreach ($intervals as $i => $interval) {
      if ($interval['start'] > $now) continue;
      foreach (rumble_reporting_interval_queues($interval['status']) as $group) {
        $totals[$group] += max(0, min($now, $interval['end']) - $interval['start']);
        $next = $intervals[$i + 1] ?? null;
        // An observed transition proves departure; an ongoing interval does not.
        // Investigating is a pause, and movement within a queue is not departure.
        $at = $interval['end'];
        $next_index = $i + 1;
        while ($next && $next['start'] === $at && $next['status'] === 'investigating') {
          $at = $next['end'];
          $next = $intervals[++$next_index] ?? null;
      }
      if (!$next || $next['start'] !== $at || in_array($group, rumble_reporting_interval_queues($next['status']), true)) continue;
      if ($at < $sample_start || $at > min($now, $range['end_ts'])) continue;
      $key = (new DateTimeImmutable('@'.$at))->setTimezone($timezone)->format('Y-m-d');
      // Count each job once per queue/day, using its last departure that day.
      $samples[$key][$group][$job] = ['hours' => $totals[$group] / HOUR_IN_SECONDS, 'partial' => !empty($row['queue_history_partial'])];
      }
    }
  }
  foreach ($points as $key => &$point) foreach ($groups as $group) {
    $jobs = $samples[$key][$group] ?? [];
    if ($rolling) {
      $jobs = [];
      $day = new DateTimeImmutable($key, $timezone);
      if ($day->getTimestamp() <= $now || !empty($range['aggregate_period'])) {
        for ($offset = $window_days - 1; $offset >= 0; $offset--) {
          $sample_key = $day->modify('-'.$offset.' days')->format('Y-m-d');
          foreach ($samples[$sample_key][$group] ?? [] as $job => $sample) $jobs[$job] = $sample;
        }
      }
    }
    $point['counts'][$group] = count($jobs);
    $point['partial_counts'][$group] = count(array_filter($jobs, function($job){ return $job['partial']; }));
    $point[$group] = $jobs ? array_sum(array_column($jobs, 'hours')) / count($jobs) : null;
  }
  unset($point);
  return array_values($points);
}

function rumble_reporting_queue_comparison(array $rows, array $range, $now = null){
  $now = $now === null ? time() : (int) $now;
  $timezone = $range['timezone'] ?? new DateTimeZone('UTC');
  $start = (new DateTimeImmutable('@'.$range['start_ts']))->setTimezone($timezone)->setTime(0, 0);
  $end = (new DateTimeImmutable('@'.$range['end_ts']))->setTimezone($timezone)->setTime(0, 0);
  $days = (int) $start->diff($end)->format('%a') + 1;
  $previous_start = $start->modify('-'.$days.' days');
  $previous_end = $start->modify('-1 day');
  $result = [];
  foreach (['current' => [$start, $end], 'previous' => [$previous_start, $previous_end]] as $period => $dates) {
    // A single endpoint aggregates unique jobs across the full calendar range.
    $period_range = array_replace($range, ['aggregate_period' => true, 'start_ts' => $dates[1]->getTimestamp(), 'end_ts' => $dates[1]->setTime(23, 59, 59)->getTimestamp()]);
    $points = rumble_reporting_queue_departures($rows, $period_range, $now, $days);
    $result[$period] = $points[0];
    $result[$period]['start'] = $dates[0]->format('Y-m-d');
    $result[$period]['end'] = $dates[1]->format('Y-m-d');
  }
  return $result;
}

function rumble_reporting_render_queue_daily(array $points, $departures = false, array $comparison = [], $decor_filter = null){
  $series = rumble_reporting_queue_series();
  foreach ($points as &$point) foreach ($series as $key => $_) {
    if (!array_key_exists($key, $point)) $point[$key] = null;
  }
  unset($point);
  // Leave each total line at its last nonzero value instead of drawing a
  // trailing empty tail. Keep interior zeroes so historical clear-outs show.
  if (!$departures) foreach ($series as $key => $_) {
    for ($i = count($points) - 1; $i >= 0; $i--) {
      if ($points[$i][$key] === null) continue;
      if ((float) $points[$i][$key] !== 0.0) break;
      $points[$i][$key] = null;
    }
  }
  // Reporting datasets retain days; convert only this chart's display values.
  foreach ($points as &$point) foreach ($series as $key => $_) {
    if ($point[$key] !== null) $point[$key] /= 24;
  }
  unset($point);
  $max = 1;
  foreach ($points as $point) foreach ($series as $key => $_) $max = max($max, (float) ($point[$key] ?? 0));
  $width = max(700, count($points) * 18);
  ?>
  <section class="rumble-panel rumble-reporting-screen" data-rumble-queue-chart>
    <h2><?php echo $departures ? 'Queue performance · selected date range' : 'Daily average TOTAL time in each queue'; ?></h2>
    <?php if ($decor_filter) rumble_reporting_render_decor_filter($departures ? 'queue_performance' : 'queue_age', $decor_filter['filters'], $decor_filter['range']); ?>
    <?php if ($departures): ?>
    <p class="rumble-report-note">Production status lines measure time in that status only; Production total combines all production statuses. Each date shows the average queue time for jobs that left that queue that day within the selected date range. Lower means faster movement. Each job counts once per queue per day, using its latest departure. The comparison below counts each job once per queue in each period, using its latest departure in that period. Investigation pauses and payment waits are excluded. Queue time before the selected range is included. Times are elapsed days (24 hours per day), including weekends. Partial histories may understate durations; hover or focus on a point for job counts and partial-history counts. Lines connect dates with departures across intervening days without departures, including weekends. Only dates with departures have data points; future dates remain blank. Clearing old jobs can temporarily raise the average.</p>
    <?php if ($comparison): ?>
    <p class="rumble-report-note">Selected range <?php echo esc_html($comparison['current']['start'].' through '.$comparison['current']['end']); ?> compared with <?php echo esc_html($comparison['previous']['start'].' through '.$comparison['previous']['end']); ?>. Counts are unique jobs in each period.</p>
    <div class="rumble-summary-grid">
      <?php foreach ($series as $key => $item):
        $current = ($comparison['current'][$key] ?? null) === null ? null : $comparison['current'][$key] / 24;
        $previous = ($comparison['previous'][$key] ?? null) === null ? null : $comparison['previous'][$key] / 24;
        $change = 'Need data in both periods';
        if ($current !== null && $previous !== null) {
          if ($previous > 0) {
            $percent = round(abs($current - $previous) / $previous * 100, 1);
            $change = $percent == 0 ? 'No change' : $percent.'% '.($current < $previous ? 'faster' : 'slower');
          } else $change = $current == 0 ? 'No change' : 'Longer queue time';
        }
      ?>
      <div class="rumble-summary-card"><span><?php echo esc_html($item[0]); ?></span><strong><?php echo esc_html($change); ?></strong><em><?php echo esc_html(($previous === null ? 'No data' : round($previous, 2).' days').' → '.($current === null ? 'No data' : round($current, 2).' days')); ?></em><em><?php echo esc_html(($comparison['previous']['counts'][$key] ?? 0).' jobs → '.($comparison['current']['counts'][$key] ?? 0).' jobs'); ?></em><em><?php echo esc_html(($comparison['previous']['partial_counts'][$key] ?? 0).' → '.($comparison['current']['partial_counts'][$key] ?? 0).' jobs with partial history'); ?></em></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php else: ?>
    <p class="rumble-report-note">Production status lines measure time in that status only; Production total combines all production statuses. End-of-day combined accumulated queue time of all jobs still in each queue; today is measured as of now. Days add up as jobs wait. Leaving a queue removes all of that job’s accumulated time from that queue’s total, so clearing jobs can produce a sharp drop. This is a total across jobs, not a per-job average. Investigating pauses all clocks and removes the job while paused; returning resumes its recorded queue time. Invoicing and customer payment waits are separate and excluded. Draft / quote includes design approval. Times are elapsed days (24 hours per day), including weekends. Earlier status-change records are included as partial histories: only observed intervals count, so totals may be lower bounds. Point details show job counts and partial-history counts. Missing intervals are excluded; empty queues within the timeline show zero. Trailing zero points are omitted so each line ends at its last nonzero value; future dates show gaps.</p>
    <?php endif; ?>
    <fieldset class="rumble-queue-lines">
      <legend>Display queue lines</legend>
      <?php foreach ($series as $key => $item): ?>
        <label style="color:<?php echo esc_attr($item[1]); ?>"><input type="checkbox" data-rumble-queue-toggle="<?php echo esc_attr($key); ?>" checked> <?php echo esc_html($item[0]); ?></label>
      <?php endforeach; ?>
    </fieldset>
    <div class="rumble-trend-scroll" tabindex="0" aria-label="<?php echo $departures ? 'Daily queue averages; scroll for all dates' : 'Daily queue totals; scroll for all dates'; ?>">
      <svg class="rumble-trend" style="min-width:<?php echo esc_attr((string) $width); ?>px" viewBox="0 0 <?php echo esc_attr((string) $width); ?> 265" role="img" aria-label="<?php echo $departures ? 'Daily queue and production status averages in days' : 'Daily queue and production status totals in days'; ?>">
        <title><?php echo $departures ? 'Daily average queue time per departing job in days' : 'Daily total accumulated queue time in days'; ?></title>
        <text x="55" y="15"><?php echo $departures ? 'Average days in queue' : 'Total days in queue'; ?></text>
        <?php for ($tick = 0; $tick <= 4; $tick++): $y = 205 - $tick * 42; ?>
          <line x1="55" x2="<?php echo esc_attr((string) ($width - 25)); ?>" y1="<?php echo esc_attr((string) $y); ?>" y2="<?php echo esc_attr((string) $y); ?>" class="rumble-trend-grid" />
          <text data-queue-tick="<?php echo esc_attr((string) $tick); ?>" x="48" y="<?php echo esc_attr((string) ($y + 4)); ?>" text-anchor="end"><?php echo esc_html((string) round($max * $tick / 4, 2)); ?></text>
        <?php endfor; ?>
        <?php foreach ($series as $key => $item): $previous = null; ?>
          <g data-queue-series="<?php echo esc_attr($key); ?>">
          <?php foreach ($points as $i => $point):
            $x = 65 + $i * ($width - 100) / max(1, count($points) - 1);
            if ($point[$key] === null) {
              if (!$departures) $previous = null;
              continue;
            }
            $y = 205 - $point[$key] / $max * 168;
            if ($previous !== null): ?>
              <line data-queue-from="<?php echo esc_attr((string) $previous[2]); ?>" data-queue-to="<?php echo esc_attr((string) $point[$key]); ?>" x1="<?php echo esc_attr((string) $previous[0]); ?>" y1="<?php echo esc_attr((string) $previous[1]); ?>" x2="<?php echo esc_attr((string) $x); ?>" y2="<?php echo esc_attr((string) $y); ?>" stroke="<?php echo esc_attr($item[1]); ?>" stroke-width="3" />
            <?php endif; ?>
            <circle data-queue-value="<?php echo esc_attr((string) $point[$key]); ?>" tabindex="0" cx="<?php echo esc_attr((string) $x); ?>" cy="<?php echo esc_attr((string) $y); ?>" r="4" fill="<?php echo esc_attr($item[1]); ?>"><title><?php echo esc_html($point['key'].' · '.$item[0].': '.round($point[$key], 2).' days · '.$point['counts'][$key].' jobs'.(!empty($point['partial_counts'][$key]) ? ' · '.$point['partial_counts'][$key].' with partial history (recorded time only)' : '')); ?></title></circle>
            <?php $previous = [$x, $y, $point[$key]];
          endforeach; ?>
          </g>
        <?php endforeach;
        foreach ($points as $i => $point): if ($i % max(1, (int) ceil(count($points) / 16)) !== 0 && $i !== count($points) - 1) continue;
          $x = 65 + $i * ($width - 100) / max(1, count($points) - 1); ?>
          <text x="<?php echo esc_attr((string) $x); ?>" y="235" text-anchor="middle"><?php echo esc_html($point['label']); ?></text>
        <?php endforeach; ?>
        <text x="<?php echo esc_attr((string) ($width / 2)); ?>" y="258" text-anchor="middle">Date</text>
      </svg>
    </div>
  </section>
  <?php
}

function rumble_reporting_median(array $values){
  if (!$values) return 0;
  sort($values, SORT_NUMERIC);
  $count = count($values);
  $mid = (int) floor($count / 2);
  if ($count % 2) return (float) $values[$mid];
  return ((float) $values[$mid - 1] + (float) $values[$mid]) / 2;
}

function rumble_reporting_dataset(array $rows, array $range){
  $daily = rumble_reporting_empty_daily_series($range);
  $active_statuses = rumble_reporting_active_statuses();
  $ready_statuses = ['ready-pickup', 'ready-ship', 'ready-delivery'];
  $entered = [];
  $completed = [];
  $active = [];
  $status_summary = [];
  $assignee_summary = [];
  $age_buckets = [
    '0-2d' => ['label' => '0-2 days', 'count' => 0],
    '3-7d' => ['label' => '3-7 days', 'count' => 0],
    '8-14d' => ['label' => '8-14 days', 'count' => 0],
    '15d+' => ['label' => '15+ days', 'count' => 0],
    'paused' => ['label' => 'Production clock paused', 'count' => 0],
  ];

  foreach ($active_statuses as $status) {
    $status_summary[$status] = [
      'status' => $status,
      'label' => function_exists('rumble_order_status_label') ? rumble_order_status_label($status) : wc_get_order_status_name($status),
      'count' => 0,
      'total_hours' => 0,
      'oldest_hours' => 0,
      'aged_7' => 0,
      'aged_14' => 0,
    ];
  }

  foreach ($rows as $row) {
    $created_key = wp_date('Y-m-d', $row['created_ts']);
    if (rumble_reporting_in_range($row['created_ts'], $range)) {
      $entered[] = $row;
      if (isset($daily[$created_key])) $daily[$created_key]['entered']++;
    }

    if ($row['completed_ts'] > 0 && rumble_reporting_in_range($row['completed_ts'], $range)) {
      $completed[] = $row;
      $completed_key = wp_date('Y-m-d', $row['completed_ts']);
      if (isset($daily[$completed_key])) $daily[$completed_key]['completed']++;
    }

    if (!$row['is_active']) continue;

    $active[] = $row;
    if (isset($status_summary[$row['status']])) {
      $status_summary[$row['status']]['count']++;
      $status_summary[$row['status']]['total_hours'] += $row['status_hours'];
      $status_summary[$row['status']]['oldest_hours'] = max($status_summary[$row['status']]['oldest_hours'], $row['status_hours']);
      if ($row['aging_days'] >= 7) $status_summary[$row['status']]['aged_7']++;
      if ($row['aging_days'] >= 14) $status_summary[$row['status']]['aged_14']++;
    }

    if (rumble_order_clock_group($row['status']) !== 'production') $age_buckets['paused']['count']++;
    elseif ($row['aging_days'] >= 15) $age_buckets['15d+']['count']++;
    elseif ($row['aging_days'] >= 8) $age_buckets['8-14d']['count']++;
    elseif ($row['aging_days'] >= 3) $age_buckets['3-7d']['count']++;
    else $age_buckets['0-2d']['count']++;

    $owners = $row['assignees'] ?: ['Unassigned'];
    foreach ($owners as $owner) {
      if (!isset($assignee_summary[$owner])) {
        $assignee_summary[$owner] = [
          'name' => $owner,
          'orders' => 0,
          'aged_7' => 0,
          'aged_14' => 0,
          'longest_order' => null,
        ];
      }
      $assignee_summary[$owner]['orders']++;
      if ($row['aging_days'] >= 7) $assignee_summary[$owner]['aged_7']++;
      if ($row['aging_days'] >= 14) $assignee_summary[$owner]['aged_14']++;
      if (!$assignee_summary[$owner]['longest_order'] || $row['status_hours'] > $assignee_summary[$owner]['longest_order']['status_hours']) {
        $assignee_summary[$owner]['longest_order'] = $row;
      }
    }
  }

  foreach ($status_summary as &$status_row) {
    $status_row['average_hours'] = $status_row['count'] ? $status_row['total_hours'] / $status_row['count'] : 0;
  }
  unset($status_row);

  $status_summary = array_values(array_filter($status_summary, function($row){
    return $row['count'] > 0;
  }));
  usort($status_summary, function($a, $b){
    if ($a['count'] !== $b['count']) return $b['count'] <=> $a['count'];
    return $b['average_hours'] <=> $a['average_hours'];
  });

  $assignee_summary = array_values($assignee_summary);
  usort($assignee_summary, function($a, $b){
    if ($a['aged_7'] !== $b['aged_7']) return $b['aged_7'] <=> $a['aged_7'];
    if ($a['orders'] !== $b['orders']) return $b['orders'] <=> $a['orders'];
    return strcasecmp($a['name'], $b['name']);
  });

  usort($active, function($a, $b){
    return $b['status_hours'] <=> $a['status_hours'];
  });
  usort($completed, function($a, $b){
    return $b['cycle_hours'] <=> $a['cycle_hours'];
  });

  $cycle_hours = array_values(array_filter(array_map(function($row){
    return $row['cycle_hours'] > 0 ? $row['cycle_hours'] : null;
  }, $completed)));

  return [
    'performance' => rumble_reporting_performance($rows, $range, array_values($daily)),
    'queue_daily' => rumble_reporting_queue_daily($rows, $range),
    'queue_departures' => rumble_reporting_queue_departures($rows, $range),
    'queue_comparison' => rumble_reporting_queue_comparison($rows, $range),
    'daily' => array_values($daily),
    'entered' => $entered,
    'completed' => $completed,
    'active' => $active,
    'status_summary' => $status_summary,
    'assignee_summary' => $assignee_summary,
    'age_buckets' => array_values($age_buckets),
    'summary' => [
      'entered' => count($entered),
      'completed' => count($completed),
      'net_flow' => count($entered) - count($completed),
      'active' => count($active),
      'aged_7' => count(array_filter($active, function($row){ return $row['aging_days'] >= 7; })),
      'aged_14' => count(array_filter($active, function($row){ return $row['aging_days'] >= 14; })),
      'ready_queue' => count(array_filter($active, function($row) use ($ready_statuses){ return in_array($row['status'], $ready_statuses, true); })),
      'avg_cycle_hours' => $cycle_hours ? array_sum($cycle_hours) / count($cycle_hours) : 0,
      'median_cycle_hours' => rumble_reporting_median($cycle_hours),
      'completion_rate' => count($entered) ? (count($completed) / count($entered)) * 100 : 0,
    ],
  ];
}


// Completion cohorts keep open jobs from distorting finished-job averages.
function rumble_reporting_performance(array $rows, array $range, array $daily){
  $timezone = $range['timezone'] ?? new DateTimeZone('UTC');
  $start = (new DateTimeImmutable('@'.$range['start_ts']))->setTimezone($timezone)->setTime(0, 0);
  $end = (new DateTimeImmutable('@'.$range['end_ts']))->setTimezone($timezone);
  $weeks = [];
  for ($cursor = $start; $cursor <= $end; $cursor = $cursor->modify('+7 days')) {
    $weeks[] = ['label' => $cursor->format('M j'), 'start' => $cursor->getTimestamp(), 'end' => $cursor->modify('+7 days')->getTimestamp(), 'count' => 0, 'excluded' => 0, 'values' => [], 'sales' => []];
  }
  $groups = ['preproduction', 'production', 'fulfillment', 'invoicing', 'payment', 'investigation'];
  $samples = []; $halves = [[], []]; $excluded = 0;
  $midpoint = $range['start_ts'] + ($range['end_ts'] - $range['start_ts'] + 1) / 2;
  foreach ($rows as $row) {
    if ($row['is_active'] || !rumble_reporting_in_range($row['completed_ts'], $range)) continue;
    foreach ($weeks as &$week) {
      if ($row['completed_ts'] < $week['start'] || $row['completed_ts'] >= $week['end']) continue;
      $currency = $row['currency'] ?? '';
      if ($currency !== '') $week['sales'][$currency] = ($week['sales'][$currency] ?? 0) + ($row['order_value'] ?? 0);
      if (empty($row['clock_recorded']) || !empty($row['clock_partial_history'])) { $excluded++; $week['excluded']++; break; }
      $status = $row['status_seconds'] ?? [];
      $values = $row['clock_seconds'];
      $values['invoicing'] = $status['pending'] ?? 0;
      $values['payment'] = $status['waiting-payment'] ?? 0;
      $values['investigation'] = $status['investigating'] ?? 0;
      foreach ($groups as $group) $week['values'][$group][] = ($values[$group] ?? 0) / HOUR_IN_SECONDS;
      $week['count']++;
      $samples[] = $values['production'] / HOUR_IN_SECONDS;
      $halves[$row['completed_ts'] < $midpoint ? 0 : 1][] = $values['production'] / HOUR_IN_SECONDS;
      break;
    }
    unset($week);
  }
  foreach ($weeks as &$week) {
    foreach ($groups as $group) {
      $values = $week['values'][$group] ?? [];
      $week[$group] = $values ? array_sum($values) / count($values) : null;
    }
    unset($week['values']);
  }
  unset($week);
  $change = 'Need more data';
  if ($halves[0] && $halves[1]) {
    $before = array_sum($halves[0]) / count($halves[0]);
    $after = array_sum($halves[1]) / count($halves[1]);
    $change = $before > 0 ? (($after > $before ? '+' : '').round(($after - $before) / $before * 100, 1).'%') : ($after == 0 ? 'No change' : 'Up from 0h');
  }
  $net = 0; $pressure = [];
  foreach ($daily as $point) { $net += $point['entered'] - $point['completed']; $pressure[] = ['label' => $point['label'], 'value' => $net]; }
  return ['weeks' => $weeks, 'pressure' => $pressure, 'sample_count' => count($samples), 'excluded' => $excluded, 'production_average' => $samples ? array_sum($samples) / count($samples) : 0, 'production_median' => rumble_reporting_median($samples), 'change_label' => $change, 'half_samples' => array_map('count', $halves)];
}

// Native SVG charts: no remote scripts, readable at phone widths, exact values on focus.
function rumble_reporting_render_trend(array $points, $key, $unit, $title){
  $values = array_column($points, $key);
  $numeric = array_filter($values, 'is_numeric');
  if (!$numeric) { echo '<p class="rumble-report-empty">No fully tracked completed jobs in this range yet.</p>'; return; }
  $min = min(0, min($numeric)); $max = max(1, max($numeric));
  $height = 170; $width = max(560, count($points) * 54);
  ?>
  <div class="rumble-trend-scroll" tabindex="0" aria-label="<?php echo esc_attr($title.'; scroll for all dates'); ?>">
    <svg class="rumble-trend" viewBox="0 0 <?php echo esc_attr((string) $width); ?> 240" role="img" aria-label="<?php echo esc_attr($title.' ('.$unit.')'); ?>">
      <title><?php echo esc_html($title); ?></title>
      <?php for ($tick = 0; $tick <= 4; $tick++): $v = $min + ($max - $min) * $tick / 4; $y = 195 - $tick * $height / 4; ?>
        <line x1="55" x2="<?php echo esc_attr((string) ($width - 25)); ?>" y1="<?php echo esc_attr((string) $y); ?>" y2="<?php echo esc_attr((string) $y); ?>" class="rumble-trend-grid" />
        <text x="48" y="<?php echo esc_attr((string) ($y + 4)); ?>" text-anchor="end"><?php echo esc_html((string) round($v, 1)); ?></text>
      <?php endfor; ?>
      <?php $previous = null; foreach ($points as $i => $point):
        $x = 65 + $i * ($width - 100) / max(1, count($points) - 1);
        $value = $point[$key] ?? null;
        if ($value !== null) {
          $y = 195 - ($value - $min) / ($max - $min) * $height;
          if ($previous !== null) { ?>
            <line x1="<?php echo esc_attr((string) $previous[0]); ?>" y1="<?php echo esc_attr((string) $previous[1]); ?>" x2="<?php echo esc_attr((string) $x); ?>" y2="<?php echo esc_attr((string) $y); ?>" class="rumble-trend-line" />
          <?php } ?>
          <circle tabindex="0" cx="<?php echo esc_attr((string) $x); ?>" cy="<?php echo esc_attr((string) $y); ?>" r="5" class="rumble-trend-point"><title><?php echo esc_html($point['label'].': '.round($value, 1).' '.$unit.(isset($point['count']) ? ' · '.$point['count'].' jobs' : '')); ?></title></circle>
          <text x="<?php echo esc_attr((string) $x); ?>" y="<?php echo esc_attr((string) max(14, $y - 12)); ?>" text-anchor="middle"><?php echo esc_html((string) round($value, 1)); ?></text>
          <?php $previous = [$x, $y];
        } else { $previous = null; } ?>
        <text x="<?php echo esc_attr((string) $x); ?>" y="220" text-anchor="middle"><?php echo esc_html($point['label']); ?></text>
      <?php endforeach; ?>
    </svg>
  </div>
  <?php
}

function rumble_reporting_render_performance(array $performance){
  $charts = [
    'production' => ['Production time · #2', 'Order Goods, On Order and Processing. Lower is faster. Customer payment delays and investigations are excluded.'],
    'preproduction' => ['Draft / quote time · #1', 'Draft, design approval and quote time before production. Lower is faster.'],
    'fulfillment' => ['Ready to handoff time · #3', 'Ready for pickup, delivery or shipping until the job leaves these statuses. Lower means faster handoff.'],
    'invoicing' => ['Needs invoicing delay', 'Time awaiting an invoice, separated from production.'],
    'payment' => ['Customer payment delay', 'Waiting for payment is measured here and does not increase shop production time.'],
    'investigation' => ['Investigation pause time', 'Investigating stops all three shop clocks. These hours show how much time jobs spend paused.'],
  ]; ?>
  <section class="rumble-panel rumble-reporting-screen">
    <div class="rumble-section-head"><div><p class="rumble-eyebrow">Shop performance</p><h2>Are jobs getting faster?</h2></div></div>
    <p class="rumble-report-note">Weekly averages by completion date, including repeated visits to a status. <?php echo esc_html((string) $performance['sample_count']); ?> fully tracked jobs; <?php echo esc_html((string) $performance['excluded']); ?> jobs excluded for incomplete history. Comparison samples: <?php echo esc_html(implode(' / ', $performance['half_samples'])); ?> jobs in the first / second half. Empty weeks are gaps, not zero time.</p>
    <p class="rumble-report-note">Median production time: <?php echo esc_html($performance['sample_count'] ? rumble_reporting_duration_label($performance['production_median']) : 'n/a'); ?>. Use the median alongside the average to spot unusually slow jobs.</p>
  </section>
  <section class="rumble-report-chart-grid">
  <?php foreach ($charts as $key => $chart): ?>
    <section class="rumble-panel rumble-reporting-screen"><h2><?php echo esc_html($chart[0]); ?></h2><p class="rumble-report-note"><?php echo esc_html($chart[1]); ?> Values in hours; dates mark the start of each seven-day bucket.</p><?php rumble_reporting_render_trend($performance['weeks'], $key, 'hours', $chart[0]); ?></section>
  <?php endforeach; ?>
  </section>
  <section class="rumble-panel rumble-reporting-screen"><h2>Backlog growth over time</h2><p class="rumble-report-note">Cumulative orders in minus orders out since the range started. Rising means more work is arriving than leaving; falling means the queue is shrinking. This is change during the range, not historical queue size.</p><?php rumble_reporting_render_trend($performance['pressure'], 'value', 'orders', 'Backlog change'); ?></section>
  <?php
  $currencies = [];
  foreach ($performance['weeks'] as $week) foreach ($week['sales'] as $currency => $value) $currencies[$currency] = true;
  foreach ($currencies as $currency => $_) {
    $points = array_map(function($week) use ($currency){ return ['label' => $week['label'], 'value' => $week['sales'][$currency] ?? 0]; }, $performance['weeks']); ?>
    <section class="rumble-panel rumble-reporting-screen"><h2>Completed job value · <?php echo esc_html($currency); ?></h2><p class="rumble-report-note">Weekly order totals for completed jobs, including tax and shipping. This measures work leaving the shop, not cash collected or profit. Profit requires reliable material and labor costs; faster timing alone does not prove higher profit. The last bucket may contain fewer than seven days.</p><?php rumble_reporting_render_trend($points, 'value', $currency, 'Completed job value'); ?></section>
  <?php }
}

function rumble_reporting_bar_width($value, $max){
  $value = max(0, (float) $value);
  $max = max(1, (float) $max);
  return min(100, max(4, ($value / $max) * 100));
}

function rumble_reporting_render_flow_chart(array $daily){
  $max = 0;
  foreach ($daily as $point) {
    $max = max($max, (int) $point['entered'], (int) $point['completed']);
  }
  $max = max(1, $max);
  $label_every = max(1, (int) ceil(count($daily) / 8));
  ?>
  <div class="rumble-report-chart">
    <div class="rumble-report-legend" aria-hidden="true">
      <span><i class="is-entered"></i>Orders in</span>
      <span><i class="is-completed"></i>Orders out</span>
    </div>
    <div class="rumble-report-flow" role="img" aria-label="Orders in versus orders out for the selected date range">
      <?php foreach ($daily as $index => $point): ?>
        <?php
        $entered_height = ((int) $point['entered'] / $max) * 100;
        $completed_height = ((int) $point['completed'] / $max) * 100;
        ?>
        <div class="rumble-report-flow-day">
          <div class="rumble-report-flow-bars">
            <span class="rumble-report-flow-bar is-entered" style="height:<?php echo esc_attr((string) $entered_height); ?>%" title="<?php echo esc_attr($point['label'].': '.$point['entered'].' orders in'); ?>"><b><?php echo esc_html((string) $point['entered']); ?></b></span>
            <span class="rumble-report-flow-bar is-completed" style="height:<?php echo esc_attr((string) $completed_height); ?>%" title="<?php echo esc_attr($point['label'].': '.$point['completed'].' orders out'); ?>"><b><?php echo esc_html((string) $point['completed']); ?></b></span>
          </div>
          <span class="rumble-report-flow-label"><?php echo $index % $label_every === 0 || $index === count($daily) - 1 ? esc_html($point['short_label']) : '&nbsp;'; ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php
}

function rumble_reporting_render_bar_list(array $rows, $value_key, $meta_callback, $fill_class = ''){
  $max = 0;
  foreach ($rows as $row) {
    $max = max($max, (float) ($row[$value_key] ?? 0));
  }
  $max = max(1, $max);
  ?>
  <div class="rumble-report-bars">
    <?php foreach ($rows as $row): ?>
      <div class="rumble-report-bar-row">
        <div class="rumble-report-bar-copy">
          <strong><?php echo esc_html((string) ($row['label'] ?? '')); ?></strong>
          <span><?php echo esc_html((string) call_user_func($meta_callback, $row)); ?></span>
        </div>
        <div class="rumble-report-bar-track">
          <span class="rumble-report-bar-fill <?php echo esc_attr($fill_class); ?>" style="width:<?php echo esc_attr((string) rumble_reporting_bar_width((float) ($row[$value_key] ?? 0), $max)); ?>%"></span>
        </div>
        <div class="rumble-report-bar-value"><?php echo esc_html((string) ($row[$value_key] ?? 0)); ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php
}

function rumble_reporting_ai_settings(){
  $key = defined('RUMBLE_OPENAI_API_KEY') ? (string) get_option(RUMBLE_OPENAI_API_KEY, '') : '';
  $model = defined('RUMBLE_OPENAI_MODEL') ? trim((string) get_option(RUMBLE_OPENAI_MODEL, 'gpt-4.1-mini')) : 'gpt-4.1-mini';
  if ($model === '') $model = 'gpt-4.1-mini';
  return ['key' => $key, 'model' => $model];
}

function rumble_reporting_ai_payload(array $range, array $data){
  return [
    'stage_performance' => $data['performance'],
    'date_range' => $range['label'],
    'days' => $range['days'],
    'summary' => $data['summary'],
    'daily_flow' => array_map(function($point){
      return [
        'date' => $point['key'],
        'entered' => (int) $point['entered'],
        'completed' => (int) $point['completed'],
      ];
    }, $data['daily']),
    'backlog_by_status' => array_map(function($row){
      return [
        'status' => $row['label'],
        'count' => (int) $row['count'],
        'avg_hours' => round((float) $row['average_hours'], 1),
        'oldest_hours' => round((float) $row['oldest_hours'], 1),
        'aged_7' => (int) $row['aged_7'],
        'aged_14' => (int) $row['aged_14'],
      ];
    }, array_slice($data['status_summary'], 0, 8)),
    'aging_buckets' => array_map(function($row){
      return ['bucket' => $row['label'], 'count' => (int) $row['count']];
    }, $data['age_buckets']),
    'assignee_load' => array_map(function($row){
      return [
        'name' => $row['name'],
        'orders' => (int) $row['orders'],
        'aged_7' => (int) $row['aged_7'],
        'aged_14' => (int) $row['aged_14'],
      ];
    }, array_slice($data['assignee_summary'], 0, 6)),
    'slow_completed_examples' => array_map(function($row){
      return [
        'order_number' => (string) $row['order_number'],
        'customer' => (string) $row['customer'],
        'cycle_hours' => round((float) $row['cycle_hours'], 1),
      ];
    }, array_slice($data['completed'], 0, 5)),
    'oldest_open_examples' => array_map(function($row){
      return [
        'order_number' => (string) $row['order_number'],
        'customer' => (string) $row['customer'],
        'status' => (string) $row['status_label'],
        'status_hours' => round((float) $row['status_hours'], 1),
        'production_hours' => round((float) $row['production_hours'], 1),
      ];
    }, array_slice($data['active'], 0, 5)),
  ];
}

function rumble_reporting_ai_extract_text(array $decoded){
  if (!empty($decoded['output_text']) && is_string($decoded['output_text'])) {
    return trim($decoded['output_text']);
  }
  foreach ((array) ($decoded['output'] ?? []) as $output) {
    foreach ((array) ($output['content'] ?? []) as $content) {
      if (!empty($content['text']) && is_string($content['text'])) {
        return trim($content['text']);
      }
    }
  }
  if (!empty($decoded['choices'][0]['message']['content']) && is_string($decoded['choices'][0]['message']['content'])) {
    return trim($decoded['choices'][0]['message']['content']);
  }
  return '';
}

function rumble_reporting_ai_request(string $api_key, string $model, array $payload){
  $system = 'You are an operations analyst for a custom apparel and order-fulfillment shop. Read the metrics like a practical human manager. Write exactly one short paragraph in plain English. Focus on throughput, backlog pressure, bottlenecks, and whether the team appears to be catching up or falling behind. Use only the provided data. Do not mention that you are an AI. Do not use bullet points.';
  $user = "Analyze this Rumble reporting dataset for the selected date range and write one concise paragraph for the shop owner.\n\nDataset JSON:\n".wp_json_encode($payload, JSON_PRETTY_PRINT);

  $response = wp_remote_post('https://api.openai.com/v1/responses', [
    'timeout' => 45,
    'headers' => [
      'Authorization' => 'Bearer '.$api_key,
      'Content-Type' => 'application/json',
    ],
    'body' => wp_json_encode([
      'model' => $model,
      'input' => [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => $user],
      ],
      'max_output_tokens' => 220,
      'temperature' => 0.4,
    ]),
  ]);

  if (is_wp_error($response)) {
    return new WP_Error('rumble_openai_request_failed', $response->get_error_message());
  }

  $status = (int) wp_remote_retrieve_response_code($response);
  $raw = (string) wp_remote_retrieve_body($response);
  $decoded = json_decode($raw, true);
  if ($status < 200 || $status >= 300) {
    $message = is_array($decoded)
      ? (string) ($decoded['error']['message'] ?? $decoded['message'] ?? 'OpenAI request failed.')
      : 'OpenAI request failed.';
    return new WP_Error('rumble_openai_http_error', $message, ['status' => $status]);
  }

  $text = is_array($decoded) ? rumble_reporting_ai_extract_text($decoded) : '';
  if ($text === '') {
    return new WP_Error('rumble_openai_empty_response', 'OpenAI returned an empty analysis.');
  }

  return $text;
}

function rumble_reporting_ai_analysis(array $range, array $data, $force_refresh = false){
  $settings = rumble_reporting_ai_settings();
  if ($settings['key'] === '') {
    return [
      'status' => 'missing_config',
      'message' => current_user_can('manage_options')
        ? 'Add an OpenAI API key in WP Admin > Rumble > Integrations to enable AI Analysis on this page.'
        : 'AI Analysis is not configured yet. An admin can add an OpenAI API key in WP Admin > Rumble > Integrations.',
    ];
  }

  if (!$data['daily'] || (!$data['summary']['entered'] && !$data['summary']['completed'] && !$data['summary']['active'])) {
    return [
      'status' => 'no_data',
      'message' => 'There is not enough reporting data in this date range for AI Analysis yet.',
    ];
  }

  $payload = rumble_reporting_ai_payload($range, $data);
  $cache_key = 'rumble_ai_reporting_'.md5($settings['model'].'|'.wp_json_encode($payload));
  $cached = get_transient($cache_key);
  if (!$force_refresh && is_array($cached) && !empty($cached['text'])) {
    return [
      'status' => 'ready',
      'text' => (string) $cached['text'],
      'cached' => true,
      'generated_at' => (int) ($cached['generated_at'] ?? 0),
      'model' => $settings['model'],
    ];
  }

  $result = rumble_reporting_ai_request($settings['key'], $settings['model'], $payload);
  if (is_wp_error($result)) {
    return [
      'status' => 'error',
      'message' => $result->get_error_message(),
      'model' => $settings['model'],
    ];
  }

  $stored = [
    'text' => $result,
    'generated_at' => time(),
  ];
  set_transient($cache_key, $stored, 30 * MINUTE_IN_SECONDS);

  return [
    'status' => 'ready',
    'text' => $result,
    'cached' => false,
    'generated_at' => $stored['generated_at'],
    'model' => $settings['model'],
  ];
}

function rumble_record_status_change_start($order_id, $old_status, $new_status, $order){
  if (!$order instanceof WC_Order) return;
  $now = current_time('timestamp');
  $history = $order->get_meta('_rumble_status_history');
  $history = is_array($history) ? $history : [];
  $history[] = [
    'from' => sanitize_key($old_status),
    'to' => sanitize_key($new_status),
    'at' => $now,
    'at_utc' => time(),
    'user_id' => get_current_user_id(),
  ];
  // Preserve every interval, including repeated visits to Investigating.
  $interval = rumble_order_clock_transition($order, sanitize_key($old_status), sanitize_key($new_status));
  if ($interval) $history[count($history) - 1] = array_merge($history[count($history) - 1], $interval);
  $order->update_meta_data('_rumble_status_started_at', $now);
  $order->update_meta_data('_rumble_status_history', $history);
  $order->save_meta_data();
}
add_action('woocommerce_order_status_changed', 'rumble_record_status_change_start', 10, 4);
add_action('woocommerce_order_status_changed', 'rumble_reporting_bump_cache_salt', 20);

function rumble_render_reporting_screen(){
  if (!rumble_current_user_can_reporting()) {
    wp_die('You do not have access to Rumble reporting.', 'Rumble Access Denied', ['response' => 403]);
  }

  $range = rumble_reporting_requested_range();
  $force_refresh = current_user_can('manage_options')
    && isset($_GET['refresh_report'])
    && wp_verify_nonce((string) ($_GET['_rumble_report_nonce'] ?? ''), 'rumble_refresh_report');
  $bundle = rumble_reporting_bundle($range, $force_refresh);
  $data = $bundle['data'];
  $decor_filters = rumble_reporting_decor_filters($bundle['rows']);
  $decor_context = ['filters' => $decor_filters, 'range' => $range];
  $age_rows = rumble_reporting_filter_decor_rows($bundle['rows'], $decor_filters['queue_age']);
  $performance_rows = rumble_reporting_filter_decor_rows($bundle['rows'], $decor_filters['queue_performance']);
  $flow_rows = rumble_reporting_filter_decor_rows($bundle['rows'], $decor_filters['order_flow']);
  $flow_daily = rumble_reporting_empty_daily_series($range);
  foreach ($flow_rows as $row) {
    foreach (['created_ts' => 'entered', 'completed_ts' => 'completed'] as $timestamp => $metric) {
      if ($row[$timestamp] > 0 && rumble_reporting_in_range($row[$timestamp], $range)) {
        $key = wp_date('Y-m-d', $row[$timestamp]);
        if (isset($flow_daily[$key])) $flow_daily[$key][$metric]++;
      }
    }
  }
  $summary = $data['summary'];
  $performance = $data['performance'];
  $refresh_ai = current_user_can('manage_options')
    && isset($_GET['refresh_ai'])
    && wp_verify_nonce((string) ($_GET['_rumble_ai_nonce'] ?? ''), 'rumble_refresh_ai');
  $ai_analysis = rumble_reporting_ai_analysis($range, $data, $refresh_ai);
  $refresh_ai_url = add_query_arg([
    'start_date' => $range['start'],
    'end_date' => $range['end'],
    'refresh_ai' => 1,
    '_rumble_ai_nonce' => wp_create_nonce('rumble_refresh_ai'),
  ], home_url('/rumble/reporting/'));
  ?>
      <section class="rumble-hero" aria-labelledby="rumble-reporting-title">
        <div>
          <p class="rumble-eyebrow">Operations reporting</p>
          <h1 id="rumble-reporting-title">Reporting</h1>
        </div>
        <form class="rumble-report-filter" method="get" action="<?php echo esc_url(home_url('/rumble/reporting/')); ?>">
          <label>
            <span>Start date</span>
            <input type="date" name="start_date" value="<?php echo esc_attr($range['start']); ?>">
          </label>
          <label>
            <span>End date</span>
            <input type="date" name="end_date" value="<?php echo esc_attr($range['end']); ?>">
          </label>
          <?php foreach ($decor_filters as $section => $filter): foreach ($filter['selected'] ?: [''] as $method): ?>
            <input type="hidden" name="<?php echo esc_attr($section.'_decor[]'); ?>" value="<?php echo esc_attr($method); ?>">
          <?php endforeach; endforeach; ?>
          <button type="submit">Update</button>
        </form>
      </section>

      <section class="rumble-panel rumble-reporting-screen rumble-report-summary-panel" aria-label="Reporting summary">
        <p class="rumble-report-note">Production aging counts only Order Goods, On Order and Processing. Investigating pauses all clocks. Precise queue clocks started <?php echo esc_html(wp_date('M j, Y g:i a', rumble_order_clock_rollout())); ?>; the daily graph also recovers earlier recorded status intervals and labels partial histories. Payment waits are measured separately. Stage trends use completed jobs with full recorded history; partial jobs are excluded. Times are elapsed calendar hours, including weekends.</p>
        <div class="rumble-summary-grid rumble-report-summary rumble-report-summary--wide">
          <div class="rumble-summary-card"><span>Date Range</span><strong><?php echo esc_html((string) $range['days']); ?></strong><em><?php echo esc_html($range['label']); ?></em></div>
          <div class="rumble-summary-card"><span>Orders In</span><strong><?php echo esc_html((string) $summary['entered']); ?></strong><em>Created during range</em></div>
          <div class="rumble-summary-card"><span>Orders Out</span><strong><?php echo esc_html((string) $summary['completed']); ?></strong><em>Completed during range</em></div>
          <div class="rumble-summary-card <?php echo $summary['net_flow'] > 0 ? 'is-danger' : ''; ?>"><span>Backlog change</span><strong><?php echo esc_html(($summary['net_flow'] > 0 ? '+' : '').(string) $summary['net_flow']); ?></strong><em><?php echo $summary['net_flow'] > 0 ? 'More came in than went out' : ($summary['net_flow'] < 0 ? 'More went out than came in' : 'In and out were even'); ?></em></div>
          <div class="rumble-summary-card <?php echo $summary['aged_7'] ? 'is-risk' : ''; ?>"><span>Open Backlog</span><strong><?php echo esc_html((string) $summary['active']); ?></strong><em><?php echo esc_html((string) $summary['aged_7']); ?> have 7+ days on the production clock</em></div>
          <div class="rumble-summary-card <?php echo $summary['ready_queue'] ? 'is-waiting' : ''; ?>"><span>Ready Queue</span><strong><?php echo esc_html((string) $summary['ready_queue']); ?></strong><em>Ready for pickup, shipping or delivery</em></div>
          <div class="rumble-summary-card"><span>Avg production time · #2</span><strong><?php echo esc_html($performance['sample_count'] ? rumble_reporting_duration_label($performance['production_average']) : 'n/a'); ?></strong><em><?php echo esc_html((string) $performance['sample_count']); ?> fully tracked completed jobs</em></div>
          <div class="rumble-summary-card"><span>Production trend</span><strong><?php echo esc_html($performance['change_label']); ?></strong><em>Second half vs first half of selected range; lower is faster</em></div>
        </div>
      </section>

      <?php rumble_reporting_render_queue_daily($age_rows === $bundle['rows'] ? $data['queue_daily'] : rumble_reporting_queue_daily($age_rows, $range), false, [], $decor_context); ?>
      <?php rumble_reporting_render_queue_daily($performance_rows === $bundle['rows'] ? $data['queue_departures'] : rumble_reporting_queue_departures($performance_rows, $range), true, $performance_rows === $bundle['rows'] ? $data['queue_comparison'] : rumble_reporting_queue_comparison($performance_rows, $range), $decor_context); ?>

      <section class="rumble-panel rumble-reporting-screen">
        <div class="rumble-section-head">
          <div>
            <h2>Orders in vs orders out</h2>
        <p class="rumble-report-note">Historical completion dates are recovered from order notes for jobs restored during the August 17 status repair, so the repair does not count as new output.</p>
          </div>
        </div>
        <p class="rumble-report-note">If the blue bars keep beating the green bars, backlog pressure is growing even if the shop feels busy all day.</p>
        <?php rumble_reporting_render_decor_filter('order_flow', $decor_filters, $range); ?>
        <?php rumble_reporting_render_flow_chart(array_values($flow_daily)); ?>
      </section>

      <section class="rumble-report-chart-grid">
        <section class="rumble-panel rumble-reporting-screen">
          <div class="rumble-section-head">
            <div>
              <p class="rumble-eyebrow">Backlog</p>
              <h2>Current backlog by status</h2>
            </div>
          </div>
          <?php if ($data['status_summary']): ?>
            <?php rumble_reporting_render_bar_list($data['status_summary'], 'count', function($row){
              return $row['count'].' open · avg '.rumble_reporting_duration_label($row['average_hours']).' · oldest '.rumble_reporting_duration_label($row['oldest_hours']);
            }, 'is-backlog'); ?>
          <?php else: ?>
            <p class="rumble-report-empty">No active orders are in the live backlog right now.</p>
          <?php endif; ?>
        </section>

        <section class="rumble-panel rumble-reporting-screen">
          <div class="rumble-section-head">
            <div>
              <p class="rumble-eyebrow">Aging</p>
              <h2>Production clock age of the live queue</h2>
            </div>
          </div>
          <?php rumble_reporting_render_bar_list($data['age_buckets'], 'count', function($row){
            return $row['count'].' active orders in this aging bucket';
          }, 'is-aging'); ?>
        </section>
      </section>

      <section class="rumble-panel rumble-reporting-screen">
        <div class="rumble-section-head">
          <div>
            <p class="rumble-eyebrow">Status pressure</p>
            <h2>Where work is stacking up</h2>
          </div>
        </div>
        <div class="rumble-status-table-wrap">
          <table class="rumble-status-table rumble-report-table">
            <thead><tr><th>Status</th><th>Active Now</th><th>Average In Status</th><th>Oldest In Status</th><th>Production 7+ Days</th><th>Production 14+ Days</th></tr></thead>
            <tbody>
              <?php foreach ($data['status_summary'] as $item): ?>
                <tr class="<?php echo $item['aged_14'] ? 'is-danger' : ($item['aged_7'] ? 'is-risk' : ''); ?>">
                  <td><strong><?php echo esc_html($item['label']); ?></strong></td>
                  <td><?php echo esc_html((string) $item['count']); ?></td>
                  <td><?php echo esc_html(rumble_reporting_duration_label($item['average_hours'])); ?></td>
                  <td><?php echo esc_html(rumble_reporting_duration_label($item['oldest_hours'])); ?></td>
                  <td><?php echo esc_html((string) $item['aged_7']); ?></td>
                  <td><?php echo esc_html((string) $item['aged_14']); ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$data['status_summary']): ?>
                <tr><td colspan="6">No live backlog found.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="rumble-panel rumble-reporting-screen">
        <div class="rumble-section-head">
          <div>
            <p class="rumble-eyebrow">AI analysis</p>
            <h2>AI Analysis</h2>
          </div>
          <?php if ($ai_analysis['status'] !== 'missing_config' && $ai_analysis['status'] !== 'no_data' && current_user_can('manage_options')): ?>
            <a href="<?php echo esc_url($refresh_ai_url); ?>"><?php echo $ai_analysis['status'] === 'ready' ? 'Refresh Analysis' : 'Generate Analysis'; ?></a>
          <?php endif; ?>
        </div>
        <?php if ($ai_analysis['status'] === 'ready'): ?>
          <p class="rumble-ai-analysis-copy"><?php echo esc_html($ai_analysis['text']); ?></p>
        <?php else: ?>
          <p class="rumble-ai-analysis-empty"><?php echo esc_html((string) ($ai_analysis['message'] ?? 'AI Analysis is unavailable right now.')); ?></p>
        <?php endif; ?>
      </section>
  <?php
}
