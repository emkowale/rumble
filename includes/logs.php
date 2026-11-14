<?php
if (!defined('ABSPATH')) exit;

define('RUMBLE_LOGS_DB_VERSION', '1');

function rumble_logs_table_name(){
  global $wpdb;
  return $wpdb->prefix.'rumble_logs';
}

function rumble_logs_install(){
  global $wpdb;
  $table = rumble_logs_table_name();
  $charset_collate = $wpdb->get_charset_collate();

  require_once ABSPATH.'wp-admin/includes/upgrade.php';
  dbDelta("CREATE TABLE {$table} (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    created_at datetime NOT NULL,
    user_id bigint(20) unsigned NOT NULL DEFAULT 0,
    user_login varchar(191) NOT NULL DEFAULT '',
    user_name varchar(191) NOT NULL DEFAULT '',
    action varchar(80) NOT NULL DEFAULT '',
    object_type varchar(80) NOT NULL DEFAULT '',
    object_id bigint(20) unsigned NOT NULL DEFAULT 0,
    summary text NOT NULL,
    ip_address varchar(45) NOT NULL DEFAULT '',
    user_agent varchar(255) NOT NULL DEFAULT '',
    url text NOT NULL,
    details longtext NULL,
    PRIMARY KEY  (id),
    KEY created_at (created_at),
    KEY user_id (user_id),
    KEY action (action),
    KEY object_lookup (object_type, object_id)
  ) {$charset_collate};");

  update_option('rumble_logs_db_version', RUMBLE_LOGS_DB_VERSION, false);
}

function rumble_logs_maybe_install(){
  if (get_option('rumble_logs_db_version') !== RUMBLE_LOGS_DB_VERSION) {
    rumble_logs_install();
  }
}
add_action('init', 'rumble_logs_maybe_install', 5);

function rumble_logs_maybe_flush_routes(){
  if (get_option('rumble_logs_route_version') === '1') return;
  flush_rewrite_rules(false);
  update_option('rumble_logs_route_version', '1', false);
}
add_action('init', 'rumble_logs_maybe_flush_routes', 20);

function rumble_log_event($action, $summary = '', array $context = []){
  global $wpdb;
  $allow_system = !empty($context['allow_system']);
  unset($context['allow_system']);
  if (!function_exists('is_user_logged_in') || (!is_user_logged_in() && !$allow_system)) return false;
  rumble_logs_maybe_install();

  $user = is_user_logged_in() ? wp_get_current_user() : null;
  $details = $context['details'] ?? [];
  unset($context['details']);
  if ($context) $details = array_merge((array) $details, $context);

  $url = '';
  if (!empty($_SERVER['HTTP_HOST']) || !empty($_SERVER['REQUEST_URI'])) {
    $scheme = is_ssl() ? 'https://' : 'http://';
    $url = $scheme.sanitize_text_field((string) ($_SERVER['HTTP_HOST'] ?? '')).esc_url_raw((string) ($_SERVER['REQUEST_URI'] ?? ''));
  }

  return $wpdb->insert(rumble_logs_table_name(), [
    'created_at' => current_time('mysql'),
    'user_id' => $user && $user->exists() ? (int) $user->ID : 0,
    'user_login' => $user && $user->exists() ? sanitize_text_field($user->user_login) : '',
    'user_name' => $user && $user->exists() ? sanitize_text_field($user->display_name ?: $user->user_login) : '',
    'action' => sanitize_key($action),
    'object_type' => sanitize_key($context['object_type'] ?? ''),
    'object_id' => absint($context['object_id'] ?? 0),
    'summary' => sanitize_text_field($summary),
    'ip_address' => sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')),
    'user_agent' => substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255),
    'url' => $url,
    'details' => $details ? wp_json_encode($details) : null,
  ], ['%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s']);
}

function rumble_logs_record_rumble_access($screen){
  if (!is_user_logged_in()) return;
  $user = wp_get_current_user();
  if (!$user || !$user->exists()) return;

  $token = function_exists('wp_get_session_token') ? wp_get_session_token() : '';
  $session_key = $token ? hash('sha256', $token) : 'user-'.$user->ID.'-'.gmdate('Y-m-d');
  $meta_key = '_rumble_last_logged_session';
  if ((string) get_user_meta($user->ID, $meta_key, true) === $session_key) return;

  update_user_meta($user->ID, $meta_key, $session_key);
  rumble_log_event('login', 'Logged in to Rumble.', [
    'object_type' => 'screen',
    'details' => ['screen' => sanitize_key($screen ?: 'dashboard')],
  ]);
}

function rumble_logs_current_user_is_eric(){
  // The log contains private notes and operational details. Keep it aligned
  // with the Accounting audience so the Office menu and direct route use the
  // same access rule.
  return function_exists('rumble_accounting_can_access')
    ? rumble_accounting_can_access()
    : false;
}

function rumble_logs_order_link($order_id, $label){
  $order_id = absint($order_id);
  $label = (string) $label;
  if ($order_id <= 0 || !function_exists('rumble_job_details_url')) return esc_html($label);
  return '<a href="'.esc_url(rumble_job_details_url($order_id)).'">'.esc_html($label).'</a>';
}

function rumble_logs_render_object_cell(array $row){
  $object_type = sanitize_key($row['object_type'] ?? '');
  $object_id = absint($row['object_id'] ?? 0);
  $label = trim(($object_type ?: '').' #'.($object_id ?: ''));
  if ($label === '') return '';
  if ($object_type === 'order' && $object_id > 0) {
    return esc_html($object_type).' '.rumble_logs_order_link($object_id, '#'.$object_id);
  }
  return esc_html($label);
}

function rumble_logs_render_summary(array $row){
  $summary = (string) ($row['summary'] ?? '');
  if ($summary === '') return '';

  $object_type = sanitize_key($row['object_type'] ?? '');
  $object_id = absint($row['object_id'] ?? 0);
  if ($object_type !== 'order' || $object_id <= 0) return esc_html($summary);

  $order = function_exists('wc_get_order') ? wc_get_order($object_id) : null;
  $order_number = $order ? (string) $order->get_order_number() : (string) $object_id;
  $needle = '#'.$order_number;
  $parts = explode($needle, $summary);
  if (count($parts) < 2) return esc_html($summary);

  $linked = esc_html(array_shift($parts));
  foreach ($parts as $part) {
    $linked .= rumble_logs_order_link($object_id, $needle).esc_html($part);
  }
  return $linked;
}

function rumble_logs_parse_date_input($value, DateTimeZone $timezone, DateTimeImmutable $fallback){
  $value = is_string($value) ? trim($value) : '';
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return $fallback;
  $date = DateTimeImmutable::createFromFormat('Y-m-d', $value, $timezone);
  return $date instanceof DateTimeImmutable ? $date : $fallback;
}

function rumble_logs_requested_range(){
  $timezone = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone(wp_timezone_string() ?: 'UTC');
  $today = new DateTimeImmutable(current_time('Y-m-d'), $timezone);
  $default_end = $today;
  $default_start = $today->modify('-29 days');

  $start = rumble_logs_parse_date_input($_GET['start_date'] ?? '', $timezone, $default_start);
  $end = rumble_logs_parse_date_input($_GET['end_date'] ?? '', $timezone, $default_end);

  if ($start > $end) {
    $tmp = $start;
    $start = $end;
    $end = $tmp;
  }

  return [
    'start' => $start->format('Y-m-d'),
    'end' => $end->format('Y-m-d'),
    'start_sql' => $start->setTime(0, 0, 0)->format('Y-m-d H:i:s'),
    'end_sql' => $end->setTime(23, 59, 59)->format('Y-m-d H:i:s'),
    'days' => ((int) $start->diff($end)->format('%a')) + 1,
    'label' => $start->format('M j, Y').' - '.$end->format('M j, Y'),
  ];
}

function rumble_render_logs_screen(){
  if (!rumble_logs_current_user_is_eric()) {
    wp_die('You do not have access to Rumble logs.', 'Rumble Access Denied', ['response' => 403]);
  }

  global $wpdb;
  $table = rumble_logs_table_name();
  rumble_logs_maybe_install();

  $range = rumble_logs_requested_range();
  $search = rumble_clean($_GET['s'] ?? '');
  $where = ['created_at BETWEEN %s AND %s'];
  $params = [$range['start_sql'], $range['end_sql']];

  if ($search !== '') {
    $like = '%'.$wpdb->esc_like($search).'%';
    $where[] = '(summary LIKE %s OR action LIKE %s OR object_type LIKE %s OR CAST(object_id AS CHAR) LIKE %s OR user_login LIKE %s OR user_name LIKE %s OR ip_address LIKE %s)';
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
  }

  $sql = "SELECT * FROM {$table} WHERE ".implode(' AND ', $where)." ORDER BY created_at DESC, id DESC LIMIT 200";
  $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);
  ?>
  <section class="rumble-log-screen">
    <div class="rumble-hero">
      <div>
        <p class="rumble-eyebrow">Operations log</p>
        <h1>Log</h1>
        <p class="rumble-hero-job-name">Default view is the last 30 days. Use the date range to narrow the log before searching keywords.</p>
      </div>
    </div>
    <div class="rumble-panel">
      <form class="rumble-report-filter rumble-log-filter" method="get" action="<?php echo esc_url(home_url('/rumble/logs/')); ?>">
        <label>
          <span>Start date</span>
          <input type="date" name="start_date" value="<?php echo esc_attr($range['start']); ?>">
        </label>
        <label>
          <span>End date</span>
          <input type="date" name="end_date" value="<?php echo esc_attr($range['end']); ?>">
        </label>
        <label class="rumble-log-filter-search">
          <span>Search</span>
          <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="User, action, order number, IP...">
        </label>
        <button type="submit">Update</button>
        <?php if ($search !== '' || $range['days'] !== 30): ?>
          <a href="<?php echo esc_url(home_url('/rumble/logs/')); ?>">Clear</a>
        <?php endif; ?>
      </form>
      <div class="rumble-log-count">Showing newest <?php echo esc_html((string) count($rows)); ?> matching entries for <?php echo esc_html($range['label']); ?>.</div>
      <div class="rumble-status-table-wrap">
        <table class="rumble-status-table rumble-log-table">
          <thead>
            <tr>
              <th>Time</th>
              <th>User</th>
              <th>Action</th>
              <th>Item</th>
              <th>Summary</th>
              <th>IP</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="6">No log entries found.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $row): ?>
              <tr>
                <td><?php echo esc_html(mysql2date('M j, Y g:i a', $row['created_at'])); ?></td>
                <td>
                  <strong><?php echo esc_html($row['user_name'] ?: $row['user_login'] ?: 'Unknown'); ?></strong>
                  <?php if (!empty($row['user_login']) && $row['user_login'] !== $row['user_name']): ?>
                    <span><?php echo esc_html($row['user_login']); ?></span>
                  <?php endif; ?>
                </td>
                <td><?php echo esc_html(ucwords(str_replace('_', ' ', $row['action']))); ?></td>
                <td><?php echo rumble_logs_render_object_cell($row); ?></td>
                <td>
                  <?php echo rumble_logs_render_summary($row); ?>
                  <?php if (!empty($row['details'])): ?>
                    <details class="rumble-log-details">
                      <summary>Details</summary>
                      <pre><?php echo esc_html(wp_json_encode(json_decode($row['details'], true), JSON_PRETTY_PRINT)); ?></pre>
                    </details>
                  <?php endif; ?>
                </td>
                <td><?php echo esc_html($row['ip_address']); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
  <?php
}
