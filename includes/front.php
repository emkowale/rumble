<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/order-customer-fields.php';

function rumble_register_route(){
  add_rewrite_tag('%rumble%', '1');
  add_rewrite_tag('%rumble_screen%', '([^&]+)');
  add_rewrite_rule('^rumble/?$', 'index.php?rumble=1', 'top');
  add_rewrite_rule('^rumble/(repeats|new-order|job-details|order-details|status-details|work-orders|invoice|invoice-reporting|reporting|purchasing|logs|text-opt-ins|accounting)/?$', 'index.php?rumble=1&rumble_screen=$matches[1]', 'top');
}
add_action('init', 'rumble_register_route');

function rumble_maybe_flush_admin_route(){
  if (get_option('rumble_route_version') === '6') return;
  flush_rewrite_rules(false);
  update_option('rumble_route_version', '6', false);
}
add_action('init', 'rumble_maybe_flush_admin_route', 30);

add_filter('query_vars', function($vars){
  $vars[] = 'rumble';
  $vars[] = 'rumble_screen';
  return $vars;
});

add_action('template_redirect', function(){
  global $wp_query;
  $invoice_pdf_token = sanitize_text_field(wp_unslash($_GET['rumble_invoice_pdf'] ?? ''));
  if ($invoice_pdf_token !== '' && function_exists('rumble_invoice_output_pdf')) {
    nocache_headers();
    rumble_invoice_output_pdf($invoice_pdf_token);
    exit;
  }
  $invoice_payment_token = sanitize_text_field(wp_unslash($_POST['rumble_invoice_pay'] ?? ''));
  if ($invoice_payment_token !== '' && function_exists('rumble_invoice_begin_payment')) {
    rumble_invoice_begin_payment($invoice_payment_token, sanitize_key(wp_unslash($_POST['amount_choice'] ?? 'full')));
    exit;
  }
  $invoice_token = sanitize_text_field(wp_unslash($_GET['rumble_invoice_view'] ?? ''));
  if ($invoice_token !== '' && function_exists('rumble_render_public_invoice_view')) {
    nocache_headers();
    rumble_render_public_invoice_view($invoice_token);
    exit;
  }
  $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
  $is_rumble_path = in_array($path, ['rumble', 'rumble/repeats', 'rumble/new-order', 'rumble/job-details', 'rumble/order-details', 'rumble/status-details', 'rumble/work-orders', 'rumble/invoice', 'rumble/invoice-reporting', 'rumble/reporting', 'rumble/purchasing', 'rumble/logs', 'rumble/text-opt-ins', 'rumble/accounting'], true);
  if (!isset($wp_query->query_vars['rumble']) && !$is_rumble_path) return;
  if (!is_user_logged_in()) auth_redirect();
  if (!rumble_current_user_can_access()) wp_die('You do not have access to Rumble.', 'Rumble Access Denied', ['response' => 403]);
  if ($screen === 'status-details' && ($_POST['action'] ?? '') === 'rumble_import_prospects') {
    $result = rumble_import_prospects_dump($_POST['prospects_dump'] ?? '', $_POST['_wpnonce'] ?? '');
    $redirect = add_query_arg(['status' => 'prospects', 'prospects_imported' => absint($result['created'] ?? 0), 'prospects_skipped' => absint($result['skipped'] ?? 0)], home_url('/rumble/status-details/'));
    wp_safe_redirect($redirect);
    exit;
  }
  $screen = isset($wp_query->query_vars['rumble_screen']) ? (string) $wp_query->query_vars['rumble_screen'] : '';
  if ($screen === '' && $path === 'rumble/repeats') $screen = 'repeats';
  if ($screen === '' && $path === 'rumble/new-order') $screen = 'new-order';
  if ($screen === '' && $path === 'rumble/job-details') $screen = 'job-details';
  if ($screen === '' && $path === 'rumble/order-details') $screen = 'job-details';
  if ($screen === '' && $path === 'rumble/status-details') $screen = 'status-details';
  if ($screen === '' && $path === 'rumble/work-orders') $screen = 'work-orders';
  if ($screen === '' && $path === 'rumble/invoice') $screen = 'invoice';
  if ($screen === '' && $path === 'rumble/invoice-reporting') $screen = 'invoice-reporting';
  if ($screen === '' && $path === 'rumble/reporting') $screen = 'reporting';
  if ($screen === '' && $path === 'rumble/purchasing') $screen = 'purchasing';
  if ($screen === '' && $path === 'rumble/logs') $screen = 'logs';
  if ($screen === '' && $path === 'rumble/text-opt-ins') $screen = 'text-opt-ins';
  if ($screen === '' && $path === 'rumble/accounting') $screen = 'accounting';
  if ($screen === 'accounting' && !rumble_accounting_can_access()) wp_die('Accounting is available to Eric only.', 'Rumble Access Denied', ['response' => 403]);
  if ($screen === 'order-details') $screen = 'job-details';
  if (!in_array($screen, ['repeats', 'new-order', 'job-details', 'status-details', 'work-orders', 'invoice', 'invoice-reporting', 'reporting', 'purchasing', 'logs', 'text-opt-ins', 'accounting'], true)) $screen = 'dashboard';
  if ($screen === 'invoice' && !rumble_invoices_current_user_can_view()) wp_die('You do not have access to Rumble invoices.', 'Rumble Access Denied', ['response' => 403]);
  if ($screen === 'invoice-reporting' && !rumble_invoice_reporting_current_user_can_access()) wp_die('You do not have access to Rumble invoice reporting.', 'Rumble Access Denied', ['response' => 403]);
  if ($screen === 'reporting' && !rumble_current_user_can_reporting()) wp_die('You do not have access to Rumble reporting.', 'Rumble Access Denied', ['response' => 403]);
  if ($screen === 'purchasing' && !rumble_current_user_can_access()) wp_die('You do not have access to Rumble purchasing.', 'Rumble Access Denied', ['response' => 403]);
  if ($screen === 'logs' && !rumble_logs_current_user_is_eric()) wp_die('You do not have access to Rumble logs.', 'Rumble Access Denied', ['response' => 403]);
  if (function_exists('rumble_logs_record_rumble_access')) rumble_logs_record_rumble_access($screen);
  if (function_exists('show_admin_bar')) show_admin_bar(false);
  status_header(200); nocache_headers();
  echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
  echo '<style id="rumble-admin-bar-reset">html{margin-top:0!important;}body{margin-top:0!important;}#wpadminbar{display:none!important;}</style>';
  wp_head();
  echo '<style id="rumble-admin-bar-reset-late">html{margin-top:0!important;}body{margin-top:0!important;padding-top:0!important;}#wpadminbar{display:none!important;}</style>';
  echo '<body class="rumble-kiosk">';
  rumble_render_app_screen($screen);
  wp_footer();
  echo '</body></html>';
  exit;
});

function rumble_render_app_screen($screen){
  $current_user = wp_get_current_user();
  $logo_url = rumble_logo_url();
  $user_name = $current_user && $current_user->exists()
    ? (rumble_clean(get_user_meta($current_user->ID, 'first_name', true)) ?: rumble_clean(strtok((string) ($current_user->display_name ?: $current_user->user_login), ' ')))
    : 'User';
  ?>
  <div class="rumble-app">
    <?php rumble_render_appbar($logo_url, $user_name, $screen); ?>
    <main class="rumble-main">
      <?php
      if ($screen === 'repeats') {
        rumble_render_repeats_screen();
      } elseif ($screen === 'new-order') {
        rumble_render_new_order_screen($logo_url);
      } elseif ($screen === 'job-details') {
        rumble_render_job_details_screen();
      } elseif ($screen === 'status-details') {
        rumble_render_status_details_screen();
      } elseif ($screen === 'work-orders') {
        rumble_render_work_orders_screen();
      } elseif ($screen === 'invoice') {
        rumble_render_invoices_screen();
      } elseif ($screen === 'invoice-reporting') {
        rumble_render_invoice_reporting_screen();
      } elseif ($screen === 'reporting') {
        rumble_render_reporting_screen();
      } elseif ($screen === 'purchasing') {
        rumble_render_purchasing_screen();
      } elseif ($screen === 'text-opt-ins') {
        rumble_render_text_opt_ins_screen();
      } elseif ($screen === 'accounting') {
        rumble_render_accounting_screen();
      } elseif ($screen === 'logs') {
        rumble_render_logs_screen();
      } else {
        rumble_render_dashboard_screen();
      }
      ?>
    </main>
  </div>
  <?php
}

function rumble_render_appbar($logo_url, $user_name, $screen){
  $links = [
    'dashboard' => ['label' => 'Dashboard', 'url' => home_url('/rumble/')],
    'new-order' => ['label' => 'New Order', 'url' => home_url('/rumble/new-order/')],
    'repeats' => ['label' => 'Repeats', 'url' => home_url('/rumble/repeats/')],
  ];
  $office_links = [
    'work-orders' => ['label' => 'Print Work Orders', 'url' => home_url('/rumble/work-orders/')],
  ];
  if (rumble_invoices_current_user_can_view()) $office_links['invoice'] = ['label' => 'Invoices', 'url' => home_url('/rumble/invoice/')];
  if (function_exists('rumble_accounting_can_access') && rumble_accounting_can_access()) $office_links['accounting'] = ['label' => 'Accounting', 'url' => home_url('/rumble/accounting/')];
  $office_links['text-opt-ins'] = ['label' => 'Text Opt Ins', 'url' => home_url('/rumble/text-opt-ins/')];
  $office_links['purchasing'] = ['label' => 'Vendor Ordering', 'url' => home_url('/rumble/purchasing/')];
  if (rumble_invoice_reporting_current_user_can_access()) $office_links['invoice-reporting'] = ['label' => 'Invoice Reporting', 'url' => home_url('/rumble/invoice-reporting/')];
  if (rumble_logs_current_user_is_eric()) $office_links['logs'] = ['label' => 'Log', 'url' => home_url('/rumble/logs/')];
  if (rumble_current_user_can_reporting()) $office_links['reporting'] = ['label' => 'Reporting', 'url' => home_url('/rumble/reporting/')];
  ?>
  <header class="rumble-appbar">
    <a class="rumble-brand" href="<?php echo esc_url(home_url('/rumble/')); ?>" aria-label="Rumble dashboard">
      <?php if ($logo_url): ?>
        <img src="<?php echo esc_url($logo_url); ?>" alt="The Bear Traxs">
      <?php endif; ?>
      <span>Rumble</span>
    </a>
    <div class="rumble-search">
      <span class="screen-reader-text">Search Rumble</span>
      <input type="search" placeholder="Search non-completed orders: PO numbers, names, items, designs, notes..." autocomplete="off" data-rumble-search aria-expanded="false" aria-controls="rumble-search-results">
      <div class="rumble-search-results" id="rumble-search-results" hidden>
        <table>
          <thead>
            <tr>
              <th>Type</th>
              <th>Customer</th>
              <th>Job</th>
              <th>Status</th>
              <th>Due</th>
            </tr>
          </thead>
          <tbody></tbody>
        </table>
      </div>
    </div>
    <nav class="rumble-nav" aria-label="Rumble navigation">
      <div class="rumble-nav-menu">
      <?php foreach ($links as $key => $link): ?>
        <a class="rumble-nav-link <?php echo $screen === $key ? 'is-active' : ''; ?>" href="<?php echo esc_url($link['url']); ?>"<?php echo $screen === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html($link['label']); ?></a>
      <?php endforeach; ?>
        <details class="rumble-office" data-rumble-office>
          <summary class="rumble-nav-link <?php echo isset($office_links[$screen]) ? 'is-active' : ''; ?>">Office <span aria-hidden="true">▾</span></summary>
          <div class="rumble-office-menu">
          <?php foreach ($office_links as $key => $link): ?>
            <a class="rumble-nav-link <?php echo $screen === $key ? 'is-active' : ''; ?>" href="<?php echo esc_url($link['url']); ?>"<?php echo $screen === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html($link['label']); ?></a>
          <?php endforeach; ?>
          </div>
        </details>
      </div>
    </nav>
    <a class="rumble-current-user" href="<?php echo esc_url(wp_logout_url(home_url('/rumble/'))); ?>" aria-label="<?php echo esc_attr('Log out as ' . $user_name); ?>" title="Log out"><span>logged in:</span><strong><?php echo esc_html($user_name); ?></strong></a>
  </header>
  <?php
}

function rumble_render_repeats_screen($completed = true){
  $heading = $completed ? 'Completed Orders' : 'Non-Completed Orders';
  $search_url = $completed ? home_url('/rumble/repeats/') : add_query_arg('status', 'search_results', home_url('/rumble/status-details/'));
  $search_action = $completed ? 'rumble_completed_order_search' : 'rumble_search';
  $search_term = rumble_clean(wp_unslash($_GET['q'] ?? $_GET['term'] ?? ''));
  $show_results = $search_term !== '';
  $page = max(1, absint($_GET['search_page'] ?? 1));
  $total = $show_results && strlen($search_term) >= 2 ? count(rumble_completed_order_search_ids($search_term, $completed)) : 0;
  $results = $show_results ? rumble_completed_order_search($search_term, 30, ($page - 1) * 30, $completed) : [];
  ?>
  <section class="rumble-hero" aria-labelledby="rumble-repeats-title">
    <div>
      <h1 id="rumble-repeats-title"><?php echo esc_html($show_results ? ($completed ? $heading.' Search Results' : 'Search Results') : ($completed ? 'Repeats' : 'Search Orders')); ?></h1>
    </div>
  </section>

  <section class="rumble-panel rumble-repeats-screen rumble-status-detail-screen">
    <?php if ($completed): ?>
    <div class="rumble-section-head">
      <div>
        <h2><?php echo esc_html('Search '.$heading); ?></h2>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($completed): ?>
    <div class="rumble-repeat-search">
      <label>
        <span class="screen-reader-text"><?php echo esc_html('Search '.$heading); ?></span>
        <input type="search" value="<?php echo esc_attr($search_term); ?>" placeholder="Search any part of an order: PO numbers, names, items, designs, notes..." autocomplete="off" data-rumble-search data-rumble-search-action="<?php echo esc_attr($search_action); ?>" aria-expanded="false" aria-controls="rumble-repeat-search-results">
      </label>
      <div class="rumble-repeat-results rumble-search-results" id="rumble-repeat-search-results" hidden>
        <table>
          <thead>
            <tr>
              <th>Order</th>
              <th>Customer</th>
              <th>Job</th>
              <th>Status</th>
              <th>Due</th>
            </tr>
          </thead>
          <tbody>
            <tr class="is-empty"><td colspan="5">Enter at least 2 characters to search orders.</td></tr>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($show_results): ?>
      <p><?php echo esc_html($total.' '.($completed ? strtolower($heading) : 'orders').' matching “'.$search_term.'”'); ?></p>
      <div class="rumble-status-table-wrap">
        <table class="rumble-status-table">
          <thead><tr><th>Customer</th><th>Order</th><th>Order Date</th><th>Entered By</th><th>Due</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach ($results as $result):
              $result_url = $result['repeat_url'] ?: $result['url'];
              ?>
              <tr data-rumble-row-url="<?php echo esc_url($result_url); ?>" tabindex="0">
                <td><strong><?php echo esc_html($result['customer']); ?></strong><span>Order #<?php echo esc_html($result['order_number']); ?></span></td>
                <td>
                  <strong><?php echo esc_html($result['job_name'] ?: 'Order #'.$result['order_number']); ?></strong>
                  <span>Pieces: <b><?php echo esc_html((string) $result['total_qty']); ?></b></span>
                  <span>Status: <b><?php echo esc_html($result['status']); ?></b></span>
                </td>
                <td><?php echo esc_html($result['order_date'] ?: '-'); ?></td>
                <td><?php echo esc_html($result['assignee']); ?></td>
                <td><?php echo esc_html($result['due_date'] ?: 'Not set'); ?></td>
                <td><div class="rumble-status-actions"><a href="<?php echo esc_url($result_url); ?>"><?php echo esc_html($completed ? 'Repeat Order' : 'Open'); ?></a></div></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$results): ?><tr><td colspan="6">No matching orders.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($total > 30): ?>
        <nav aria-label="Search result pages"><?php echo paginate_links([
          'base' => str_replace('999999999', '%#%', add_query_arg(['q' => $search_term, 'search_page' => 999999999], $search_url)),
          'format' => '', 'current' => $page, 'total' => (int) ceil($total / 30),
        ]); ?></nav>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <?php
}

function rumble_render_purchasing_screen(){
  if (!rumble_current_user_can_access()) {
    wp_die('You do not have access to Rumble purchasing.', 'Rumble Access Denied', ['response' => 403]);
  }
  echo '<section class="rumble-purchasing-screen">';
  rumble_purchasing_render_content();
  echo '</section>';
}

function rumble_dashboard_data(){
  $orders = rumble_dashboard_orders();
  $quotes = rumble_dashboard_quotes();
  $today = current_time('Y-m-d');
  $todo_tasks = rumble_todo_tasks_for_current_user();

  $stage_defs = rumble_dashboard_stage_definitions();
  $stage_jobs = array_fill_keys(array_keys($stage_defs), []);

  foreach ($orders as $job) {
    $stage = rumble_dashboard_stage_for_job($job);
    if (isset($stage_jobs[$stage])) $stage_jobs[$stage][] = $job;
  }
  foreach ($quotes as $job) $stage_jobs['Quote'][] = $job;

  $stages = [];
  foreach ($stage_defs as $name => $ignored) {
    $jobs = $stage_jobs[$name];
    if (!$jobs) continue;
    usort($jobs, 'rumble_dashboard_sort_by_due');
    $stages[] = [
      'name' => $name,
      'slug' => rumble_dashboard_stage_slug($name),
      'url' => rumble_status_details_url(rumble_dashboard_stage_slug($name)),
      'count' => count($jobs),
      'oldest' => rumble_dashboard_oldest_label($jobs),
      'overdue' => count(array_filter($jobs, 'rumble_dashboard_job_is_overdue')),
      'jobs' => array_slice($jobs, 0, 4),
      'all_jobs' => $jobs,
    ];
  }

  $all_jobs = array_merge($orders, $quotes);

  $calendar = rumble_dashboard_production_calendar($all_jobs);

  return [
    'stages' => $stages,
    'my_work' => array_slice($todo_tasks, 0, 4),
    'assigned_to_me' => $todo_tasks,
    'assigned_to_me_url' => rumble_status_details_url('todo'),
    'calendar' => $calendar,
  ];
}

function rumble_dashboard_production_calendar(array $jobs){
  $calendar_jobs = array_values(array_filter($jobs, function($job){
    return !empty($job['production_raw']) && (($job['raw_status'] ?? '') === 'processing');
  }));
  $production_jobs = array_values(array_filter($jobs, function($job){
    return ($job['raw_status'] ?? '') === 'processing';
  }));

  $timezone = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone(wp_timezone_string() ?: 'UTC');
  $today = new DateTimeImmutable(current_time('Y-m-d'), $timezone);
  $today_weekday = (int) $today->format('N');
  $window_start = $today_weekday >= 6
    ? $today->modify('next monday')
    : $today->modify('-' . ($today_weekday - 1) . ' days');
  $display_end = $window_start->modify('+25 days');

  $jobs_by_date = [];
  $not_set = [];
  foreach ($calendar_jobs as $job) {
    $date = $job['production_raw'] ?? '';
    $jobs_by_date[$date][] = $job;
  }
  foreach ($production_jobs as $job) {
    if (($job['production_raw'] ?? '') === '') $not_set[] = $job;
  }
  usort($not_set, 'rumble_dashboard_sort_by_due');

  $days = [];
  for ($week = 0; $week < 4; $week++) {
    $week_start = $window_start->modify('+' . $week . ' week');
    for ($day_offset = 0; $day_offset < 5; $day_offset++) {
      $day = $week_start->modify('+' . $day_offset . ' day');
      $raw = $day->format('Y-m-d');
      $day_jobs = $jobs_by_date[$raw] ?? [];
      usort($day_jobs, 'rumble_dashboard_sort_by_due');
      $days[] = [
        'raw' => $raw,
        'label' => $day->format('D'),
        'date' => $day->format('M j'),
        'jobs' => $day_jobs,
      ];
    }
  }

  return [
    'month' => $window_start->format('M j') . ' - ' . $display_end->format('M j, Y'),
    'days' => $days,
    'not_set' => $not_set,
  ];
}
function rumble_dashboard_stage_definitions(){
  return [
    'Prospects' => ['prospect'],
    'Draft' => ['rumble-draft', 'checkout-draft', 'draft'],
    'Design Approval' => ['art-approval'],
    'Quote' => ['quote', 'rumble_quote'],
    'Needs Invoicing' => ['pending'],
    'Waiting for payment' => ['waiting-payment'],
    'Investigating' => ['investigating'],
    'Order Goods' => ['on-hold'],
    'On Order' => ['on-order'],
    'Processing' => ['processing'],
    'Ready for Pickup' => ['ready-pickup'],
    'Ready for Ship' => ['ready-ship'],
    'Ready for Delivery' => ['ready-delivery'],
  ];
}

function rumble_dashboard_stage_for_job($job){
  $status = $job['raw_status'] ?? '';
  if ($status === 'prospect') return 'Prospects';
  if (in_array($status, ['rumble-draft', 'checkout-draft', 'draft'], true)) return 'Draft';
  if ($status === 'art-approval') return 'Design Approval';
  if ($status === 'rumble_quote') return 'Quote';
  if ($status === 'quote') return 'Quote';
  if ($status === 'pending') return 'Needs Invoicing';
  if ($status === 'waiting-payment') return 'Waiting for payment';
  if ($status === 'investigating') return 'Investigating';
  if ($status === 'ecom') return 'Order Goods'; // Legacy popup imports.
  if ($status === 'on-hold') return 'Order Goods';
  if ($status === 'ready-pickup') return 'Ready for Pickup';
  if ($status === 'ready-ship') return 'Ready for Ship';
  if ($status === 'ready-delivery') return 'Ready for Delivery';
  if ($status === 'processing') return 'Processing';
  if ($status === 'on-order') return 'On Order';
  return 'Draft';
}

function rumble_dashboard_stage_slug($name){
  return sanitize_title($name);
}

function rumble_status_details_url($stage_slug){
  return add_query_arg('status', sanitize_title($stage_slug), home_url('/rumble/status-details/'));
}

function rumble_import_prospects_dump($raw, $nonce = ''){
  if (!wp_verify_nonce(sanitize_text_field(wp_unslash($nonce)), 'rumble_prospects_dump')) wp_die('Security check failed.', 'Rumble Access Denied', ['response' => 403]);
  if (!rumble_current_user_can_access() || !function_exists('wc_create_order')) wp_die('You do not have access to import prospects.', 'Rumble Access Denied', ['response' => 403]);
  $lines = preg_split('/\r\n|\r|\n/', wp_unslash((string) $raw));
  $city = '';
  $created = 0;
  $skipped = 0;
  $total = count($lines);
  for ($i = 0; $i < $total; $i++) {
    $line = trim((string) $lines[$i]);
    if (preg_match('/^(.+)\s+\(\d+\)$/', $line, $city_match)) { $city = rumble_clean($city_match[1]); continue; }
    $parts = array_map('trim', explode(' · ', $line));
    if (count($parts) !== 3 || !preg_match('/^[0-9+().\- ]{7,}$/', $parts[2])) continue;
    $description = trim((string) ($lines[$i + 1] ?? ''));
    $opening = trim((string) ($lines[$i + 3] ?? ''));
    if ($description === '' || $opening === '' || $city === '') continue;
    $key = hash('sha256', strtolower($city . '|' . $parts[0] . '|' . $parts[2]));
    $found = wc_get_orders(['limit' => 1, 'return' => 'objects', 'status' => array_keys(wc_get_order_statuses()), 'meta_key' => '_rumble_prospect_source_key', 'meta_value' => $key]);
    if ($found) { $skipped++; continue; }
    $order = wc_create_order(['created_via' => 'rumble_prospect_import']);
    if (is_wp_error($order)) continue;
    $order->set_status('prospect');
    $order->set_billing_company(rumble_clean($parts[0]));
    $order->set_billing_phone(sanitize_text_field($parts[2]));
    $order->set_billing_city($city);
    $order->set_customer_note(rumble_clean_multiline_note($description . "\n\n" . $opening));
    $order->update_meta_data('_rumble_job_name', rumble_clean($parts[0]));
    $order->update_meta_data('_rumble_prospect_source_key', $key);
    $order->update_meta_data('_rumble_prospect_city', $city);
    $order->update_meta_data('_rumble_prospect_industry', rumble_clean($parts[1]));
    $order->update_meta_data('_rumble_prospect_description', rumble_clean($description));
    $order->update_meta_data('_rumble_prospect_call_opening', rumble_clean($opening));
    $order->update_meta_data('_rumble_intake_state', 'prospect');
    $order->save();
    $created++;
    $i += 3;
  }
  return ['created' => $created, 'skipped' => $skipped];
}

function rumble_assigned_to_me_status_slug(){
  return 'assigned-to-' . sanitize_title(rumble_current_user_first_name());
}

function rumble_assigned_to_me_status_url(){
  return rumble_status_details_url(rumble_assigned_to_me_status_slug());
}

function rumble_assignment_name_key($name){
  $name = strtolower(remove_accents(rumble_clean($name)));
  return preg_replace('/\s+/', ' ', $name);
}

function rumble_current_user_assignment_names($user = null){
  $user = $user ?: wp_get_current_user();
  if (!$user || !$user->exists()) return [];

  $display_name = rumble_clean($user->display_name);
  $first_name = rumble_clean(get_user_meta($user->ID, 'first_name', true));
  $last_name = rumble_clean(get_user_meta($user->ID, 'last_name', true));
  $full_name = trim($first_name . ' ' . $last_name);
  $nickname = rumble_clean(get_user_meta($user->ID, 'nickname', true));
  $login = rumble_clean($user->user_login);
  $display_first = $display_name ? strtok($display_name, ' ') : '';

  $keys = [];
  foreach (array_filter([$display_name, $full_name, $first_name, $display_first, $nickname, $login]) as $name) {
    $key = rumble_assignment_name_key($name);
    if ($key !== '') $keys[$key] = true;
  }
  return array_keys($keys);
}

function rumble_order_todo_tasks($order){
  if (!$order instanceof WC_Order) return [];
  $raw = $order->get_meta('_rumble_todo_tasks');
  if (is_string($raw)) {
    $decoded = json_decode($raw, true);
    $raw = is_array($decoded) ? $decoded : [];
  }
  if (!is_array($raw)) return [];

  $tasks = [];
  foreach ($raw as $task) {
    if (!is_array($task)) continue;
    $id = sanitize_text_field((string) ($task['id'] ?? ''));
    $employee = rumble_clean($task['employee'] ?? '');
    $text = trim(wp_strip_all_tags((string) ($task['task'] ?? '')));
    if ($id === '' || $employee === '' || $text === '') continue;
    $tasks[] = [
      'id' => $id,
      'employee' => $employee,
      'task' => $text,
      'notes' => trim(wp_strip_all_tags((string) ($task['notes'] ?? ''))),
      'created_at' => rumble_clean($task['created_at'] ?? ''),
      'created_by' => rumble_clean($task['created_by'] ?? ''),
      'available_at' => rumble_clean($task['available_at'] ?? ''),
      'automation_key' => sanitize_key($task['automation_key'] ?? ''),
      'completed_at' => rumble_clean($task['completed_at'] ?? ''),
      'completed_by' => rumble_clean($task['completed_by'] ?? ''),
    ];
  }
  return $tasks;
}

function rumble_todo_task_options(){
  return [
    'Needs Film',
    'Needs Screens',
    'Needs Digitization',
    'Needs Mockups',
    'Other',
  ];
}

function rumble_order_open_todo_task($order, $task_id){
  $task_id = sanitize_text_field((string) $task_id);
  if ($task_id === '') return null;
  foreach (rumble_order_todo_tasks($order) as $task) {
    if ((string) ($task['id'] ?? '') === $task_id && empty($task['completed_at'])) return $task;
  }
  return null;
}

function rumble_todo_tasks_for_current_user(){
  if (!function_exists('wc_get_orders')) return [];
  $assignment_names = rumble_current_user_assignment_names();
  if (!$assignment_names) return [];

  $status_keys = function_exists('wc_get_order_statuses') ? array_keys(wc_get_order_statuses()) : ['wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed'];
  $statuses = [];
  foreach ($status_keys as $status_key) {
    $statuses[] = $status_key;
    $statuses[] = preg_replace('/^wc-/', '', (string) $status_key);
  }
  $statuses = array_values(array_unique(array_filter($statuses)));
  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => $statuses,
    'meta_key' => '_rumble_todo_tasks',
    'meta_compare' => 'EXISTS',
  ]);

  $items = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if ($order->get_status() === 'completed') continue;
    $job = rumble_dashboard_job_from_order($order);
    foreach (rumble_order_todo_tasks($order) as $task) {
      if (!empty($task['completed_at'])) continue;
      $available_at = 0;
      if (!empty($task['available_at'])) {
        $available_date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $task['available_at'], wp_timezone());
        $available_at = $available_date instanceof DateTimeImmutable ? $available_date->getTimestamp() : 0;
      }
      if ($available_at && $available_at > time()) continue;
      $employee_key = rumble_assignment_name_key($task['employee'] ?? '');
      if ($employee_key === '' || !in_array($employee_key, $assignment_names, true)) continue;
      $created = $task['created_at'] ? strtotime($task['created_at']) : 0;
      $items[] = [
        'customer' => $job['customer'],
        'title' => $task['task'],
        'job_name' => $job['job_name'] ?? '',
        'total_qty' => $job['total_qty'] ?? 0,
        'order_date' => $job['order_date'],
        'order_raw' => $job['order_raw'],
        'due_date' => $job['due_date'],
        'due_raw' => $job['due_raw'],
        'assignee' => $task['employee'],
        'status' => 'To Do',
        'raw_status' => 'todo',
        'tone' => $job['tone'] ?? 'normal',
        'url' => add_query_arg('todo_id', rawurlencode($task['id']), rumble_job_details_url($order->get_id())),
        'order_number' => (string) $order->get_id(),
        'type' => 'Order',
        'task_id' => $task['id'],
        'task_created_raw' => $created ? date('Y-m-d H:i:s', $created) : '',
      ];
    }
  }

  usort($items, function($a, $b){
    $a_created = $a['task_created_raw'] ?: '9999-12-31 23:59:59';
    $b_created = $b['task_created_raw'] ?: '9999-12-31 23:59:59';
    if ($a_created === $b_created) return rumble_dashboard_sort_by_due($a, $b);
    return strcmp($a_created, $b_created);
  });
  return $items;
}

function rumble_job_is_assigned_to_names($job, array $assignment_names){
  if (!$assignment_names) return false;
  foreach (($job['assignment_names'] ?? []) as $assigned_name) {
    $key = rumble_assignment_name_key($assigned_name);
    if ($key !== '' && in_array($key, $assignment_names, true)) return true;
  }
  return false;
}

function rumble_dashboard_orders(){
  if (!function_exists('wc_get_orders')) return [];
  if (function_exists('rumble_wc_bridge_maybe_refresh_popup_master_orders')) {
    rumble_wc_bridge_maybe_refresh_popup_master_orders();
  }
  $order_map = [];
  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => [
      'prospect',
      'wc-prospect',
      'rumble-draft',
      'wc-rumble-draft',
      'checkout-draft',
      'wc-checkout-draft',
      'draft',
      'wc-draft',
      'art-approval',
      'wc-art-approval',
      'quote',
      'wc-quote',
      'pending',
      'wc-pending',
      'waiting-payment',
      'wc-waiting-payment',
      'investigating',
      'wc-investigating',
      'ecom',
      'wc-ecom',
      'processing',
      'wc-processing',
      'on-hold',
      'wc-on-hold',
      'on-order',
      'wc-on-order',
      'ready-pickup',
      'wc-ready-pickup',
      'ready-ship',
      'wc-ready-ship',
      'ready-delivery',
      'wc-ready-delivery',
    ],
  ]);
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (absint($order->get_meta('_rumble_invoice_payment_for')) > 0) continue;
    if ((string) $order->get_meta('_rumble_popup_deferred') === '1') continue;
    if ((string) $order->get_meta('_rumble_popup_premature_master') === '1') continue;
    if (absint($order->get_meta('_rumble_popup_duplicate_of')) > 0) continue;
    if (function_exists('rumble_wc_bridge_is_consolidated_popup_source') && rumble_wc_bridge_is_consolidated_popup_source($order)) continue;
    $order_map[$order->get_id()] = $order;
  }

  $draft_orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => [
      'prospect',
      'wc-prospect',
      'rumble-draft',
      'wc-rumble-draft',
      'checkout-draft',
      'wc-checkout-draft',
      'draft',
      'wc-draft',
      'art-approval',
      'wc-art-approval',
      'quote',
      'wc-quote',
      'pending',
      'wc-pending',
      'waiting-payment',
      'wc-waiting-payment',
      'investigating',
      'wc-investigating',
      'ecom',
      'wc-ecom',
      'processing',
      'wc-processing',
      'on-hold',
      'wc-on-hold',
      'on-order',
      'wc-on-order',
      'ready-pickup',
      'wc-ready-pickup',
      'ready-ship',
      'wc-ready-ship',
      'ready-delivery',
      'wc-ready-delivery',
    ],
    'meta_key' => '_rumble_intake_state',
    'meta_value' => 'draft',
  ]);
  foreach ($draft_orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if ((string) $order->get_meta('_rumble_popup_deferred') === '1') continue;
    if ((string) $order->get_meta('_rumble_popup_premature_master') === '1') continue;
    if (absint($order->get_meta('_rumble_popup_duplicate_of')) > 0) continue;
    if (function_exists('rumble_wc_bridge_is_consolidated_popup_source') && rumble_wc_bridge_is_consolidated_popup_source($order)) continue;
    // A draft completed in WooCommerce is being intentionally archived. Do
    // not let stale Rumble draft metadata put it back on the active conveyor.
    if ($order->get_status() === 'completed') continue;
    $order_map[$order->get_id()] = $order;
  }

  $jobs = [];
  foreach ($order_map as $order) {
    // Do not backfill/sync every active order during dashboard render.
    // The sync path can perform expensive metadata and affiliate-store work,
    // which is enough to tip the authenticated /rumble/ screen into a 500.
    $jobs[] = rumble_dashboard_job_from_order($order);
  }
  return $jobs;
}

function rumble_popup_customer_search($term, $limit = 8){
  if (!function_exists('wc_get_order') || !function_exists('rumble_wc_bridge_resolve_popup_source_master')) return [];
  $term = rumble_completed_order_search_text(rumble_clean($term));
  if (strlen($term) < 2) return [];

  // Consolidated popup customer orders can be completed or cancelled after
  // transfer, so search them independently of the dashboard status filter.
  global $wpdb;
  $like = '%'.$wpdb->esc_like($term).'%';
  $popup_source_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT DISTINCT source.ID
     FROM {$wpdb->posts} source
     INNER JOIN {$wpdb->postmeta} relation ON relation.post_id=source.ID
       AND relation.meta_key='_rumble_popup_master_order_id'
     INNER JOIN {$wpdb->postmeta} searchable ON searchable.post_id=source.ID
     WHERE source.post_type='shop_order'
       AND (source.ID LIKE %s OR searchable.meta_value LIKE %s)
     ORDER BY source.ID DESC
     LIMIT %d",
    $like,
    $like,
    max(20, $limit * 10)
  ));
  $source_ids = array_values(array_unique(array_merge(
    array_map('absint', (array) $popup_source_ids),
    rumble_completed_order_search_ids($term, true),
    rumble_completed_order_search_ids($term, false)
  )));
  $matches = [];
  $seen = [];
  foreach ($source_ids as $source_id) {
    $source = wc_get_order($source_id);
    if (!$source instanceof WC_Order || !function_exists('rumble_wc_bridge_is_consolidated_popup_source') || !rumble_wc_bridge_is_consolidated_popup_source($source)) continue;
    $master = rumble_wc_bridge_resolve_popup_source_master($source);
    if (!$master instanceof WC_Order) continue;
    $master_id = (int) $master->get_id();
    $key = $master_id.'-'.$source->get_id();
    if (isset($seen[$key])) continue;
    $seen[$key] = true;
    $customer = trim($source->get_billing_first_name().' '.$source->get_billing_last_name());
    $source_number = $source->get_meta('_affiliate_meta_id') ?: $source->get_order_number();
    $matches[] = [
      'type' => 'Popup customer',
      'customer' => rumble_clean($customer) ?: 'Customer order',
      'job_name' => rumble_clean((string) $master->get_meta('_rumble_popup_master_store_name')) ?: 'Pop-up store order',
      'status' => rumble_order_status_label($master->get_status()),
      'due_date' => 'Customer #'.$source_number,
      'order_number' => $master->get_order_number(),
      'url' => rumble_job_details_url($master_id).'#customer-'.(int) $source->get_id(),
    ];
    if (count($matches) >= $limit) break;
  }
  return $matches;
}

function rumble_dashboard_search_jobs($term, $limit = 0){
  return rumble_completed_order_search($term, $limit, 0, false);
}

function rumble_dashboard_search($term, $limit = 30){
  $matches = rumble_popup_customer_search($term, min(8, $limit ?: 8));

  foreach (rumble_dashboard_search_jobs($term, $limit) as $job) {
    $matches[] = [
      'type' => $job['type'] ?? 'Order',
	      'customer' => $job['customer'] ?? '',
	      'title' => $job['title'] ?? '',
	      'job_name' => $job['job_name'] ?? '',
	      'status' => $job['status'] ?? '',
      'due_date' => $job['due_date'] ?: 'Not set',
      'order_number' => $job['order_number'] ?? '',
      'url' => $job['url'] ?? home_url('/rumble/'),
    ];
  }

  return $matches;
}

// Flatten stored arrays/JSON into readable text so partial names match even in
// nested design, garment, and originating customer records.
function rumble_completed_order_search_text($value){
  if ($value instanceof WC_Meta_Data) $value = $value->get_data();
  if (is_string($value)) {
    $decoded = json_decode($value, true);
    if (is_array($decoded)) $value = $decoded;
    elseif (is_serialized($value)) $value = unserialize($value, ['allowed_classes' => false]);
  }
  if (is_array($value)) {
    return implode(' ', array_map('rumble_completed_order_search_text', $value));
  }
  if (!is_scalar($value)) return '';
  return html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES, 'UTF-8');
}

// PO numbers live on purchasing posts, not on their linked customer orders.
// Both legacy POs and vendor carts maintain the same _order_ids relationship.
function rumble_order_search_po_order_ids($term){
  global $wpdb;
  $relationships = $wpdb->get_col($wpdb->prepare(
    "SELECT links.meta_value FROM {$wpdb->posts} po
     JOIN {$wpdb->postmeta} number ON number.post_id=po.ID AND number.meta_key='_po_number'
     JOIN {$wpdb->postmeta} links ON links.post_id=po.ID AND links.meta_key='_order_ids'
     WHERE po.post_type='eject_po' AND po.post_status IN ('draft','publish') AND number.meta_value LIKE %s",
    '%'.$wpdb->esc_like($term).'%'
  ));
  $ids = [];
  foreach ($relationships as $relationship) {
    foreach ((array) maybe_unserialize($relationship) as $order_id) {
      $order_id = (int) $order_id;
      if ($order_id > 0) $ids[$order_id] = $order_id;
    }
  }
  return array_values($ids);
}

// Search stored text before constructing WooCommerce objects. Loading the whole
// order history here can exhaust the web request's memory limit.
function rumble_completed_order_search_ids($term, $completed = true){
  global $wpdb;
  $like = '%'.$wpdb->esc_like($term).'%';
  $hpos = class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
  $table = $hpos ? $wpdb->prefix.'wc_orders' : $wpdb->posts;
  $id = $hpos ? 'o.id' : 'o.ID';
  $status = $hpos ? 'o.status' : 'o.post_status';
  $type = $hpos ? 'o.type' : 'o.post_type';
  $date = $hpos ? 'o.date_created_gmt' : 'o.post_date';
  $meta = $hpos ? $wpdb->prefix.'wc_orders_meta' : $wpdb->postmeta;
  $meta_id = $hpos ? 'order_id' : 'post_id';
  $status_filter = $completed ? "$status='wc-completed'" : "$status<>'wc-completed' AND $status NOT IN ('wc-cancelled','trash','auto-draft')";
  $parts = [
    $wpdb->prepare("CAST($id AS CHAR) LIKE %s", $like),
    $wpdb->prepare("EXISTS (SELECT 1 FROM $meta m WHERE m.$meta_id=$id AND m.meta_value LIKE %s)", $like),
    $wpdb->prepare("EXISTS (SELECT 1 FROM {$wpdb->comments} c WHERE c.comment_post_ID=$id AND c.comment_type='order_note' AND c.comment_content LIKE %s)", $like),
    $wpdb->prepare("EXISTS (SELECT 1 FROM {$wpdb->prefix}woocommerce_order_items i LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id=i.order_item_id WHERE i.order_id=$id AND (i.order_item_name LIKE %s OR im.meta_value LIKE %s))", $like, $like),
    $wpdb->prepare("EXISTS (SELECT 1 FROM {$wpdb->prefix}woocommerce_order_items i JOIN {$wpdb->prefix}woocommerce_order_itemmeta link ON link.order_item_id=i.order_item_id AND link.meta_key IN ('_product_id','_variation_id') JOIN {$wpdb->posts} p ON p.ID=link.meta_value LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID WHERE i.order_id=$id AND (p.post_title LIKE %s OR pm.meta_value LIKE %s))", $like, $like),
    $wpdb->prepare("EXISTS (SELECT 1 FROM {$wpdb->prefix}woocommerce_order_items i JOIN {$wpdb->prefix}woocommerce_order_itemmeta link ON link.order_item_id=i.order_item_id AND link.meta_key IN ('_product_id','_variation_id') JOIN {$wpdb->term_relationships} tr ON tr.object_id=link.meta_value JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=tt.term_id WHERE i.order_id=$id AND t.name LIKE %s)", $like),
  ];
  $po_order_ids = rumble_order_search_po_order_ids($term);
  if ($po_order_ids) $parts[] = "$id IN (".implode(',', $po_order_ids).")";
  if ($hpos) {
    $parts[] = $wpdb->prepare("CONCAT_WS(' ',o.billing_email,o.customer_note,o.total_amount) LIKE %s", $like);
    $parts[] = $wpdb->prepare("EXISTS (SELECT 1 FROM {$wpdb->prefix}wc_order_addresses a WHERE a.order_id=$id AND CONCAT_WS(' ',a.first_name,a.last_name,a.company,a.address_1,a.address_2,a.city,a.state,a.postcode,a.country,a.email,a.phone) LIKE %s)", $like);
  } else {
    $parts[] = $wpdb->prepare("CONCAT_WS(' ',o.post_title,o.post_excerpt,o.post_content) LIKE %s", $like);
  }
  // Invoice payment records use shop_order too, but are not production orders.
  $payment_filter = "NOT EXISTS (SELECT 1 FROM $meta payment WHERE payment.$meta_id=$id AND payment.meta_key='_rumble_invoice_payment_for' AND CAST(payment.meta_value AS UNSIGNED)>0)";
  return array_map('intval', $wpdb->get_col("SELECT $id FROM $table o WHERE $type='shop_order' AND $status_filter AND $payment_filter AND (".implode(' OR ', $parts).") ORDER BY $date DESC, $id DESC"));
}

function rumble_completed_order_search($term, $limit = 30, $offset = 0, $completed = true){
  if (!function_exists('wc_get_orders')) return [];
  $term = rumble_completed_order_search_text(rumble_clean($term));
  if (strlen($term) < 2) return [];

  $order_ids = rumble_completed_order_search_ids($term, $completed);
  if ($limit > 0) $order_ids = array_slice($order_ids, max(0, (int) $offset), $limit);
  $matches = [];

  foreach ($order_ids as $order_id) {
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order || ($order->get_status() === 'completed') !== $completed) continue;
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    $payload = is_array($payload) ? $payload : [];
    $job_name = rumble_clean($order->get_meta('_rumble_job_name') ?: ($payload['job_name'] ?? ''));
    $customer = $order->get_billing_company() ?: trim($order->get_billing_first_name().' '.$order->get_billing_last_name());
    $created = $order->get_date_created();
    $needed_by = rumble_clean($order->get_meta('_rumble_needed_by') ?: ($payload['needed_by'] ?? ''));

    $matches[] = [
      'type' => 'Order',
      'customer' => rumble_clean($customer),
      'job_name' => $job_name,
      'status' => rumble_order_status_label($order->get_status()),
      'due_date' => $needed_by ?: 'Not set',
      'order_date' => $created ? $created->date_i18n('M j, Y') : '',
      'order_number' => $order->get_order_number(),
      'url' => rumble_job_details_url($order->get_id()),
      'repeat_url' => $completed ? rumble_repeat_order_url($order->get_id()) : '',
      'total_qty' => rumble_dashboard_order_total_qty($order, $payload),
      'assignee' => rumble_clean($order->get_meta('_rumble_entered_by')) ?: 'Unassigned',
    ];
    if ($limit > 0 && count($matches) >= $limit) break;
  }

  return $matches;
}

function rumble_dashboard_quotes(){
  $posts = get_posts([
    'post_type' => 'rumble_quote',
    'post_status' => 'publish',
    'numberposts' => 80,
    'orderby' => 'date',
    'order' => 'DESC',
  ]);
  $jobs = [];
  foreach ($posts as $post) {
    $data = get_post_meta($post->ID, '_rumble', true);
    if (is_array($data) && !empty($data['accepted'])) continue;
    $customer = is_array($data) ? ($data['customer'] ?? []) : [];
    $company = rumble_clean($customer['company'] ?? '');
    $first = rumble_clean($customer['first_name'] ?? '');
    $last = rumble_clean($customer['last_name'] ?? '');
    $customer_name = $company ?: trim($first.' '.$last);
    $created = get_post_datetime($post);
    $jobs[] = [
      'customer' => $customer_name ?: 'Quote #'.$post->ID,
      'title' => $post->post_title ?: 'Rumble quote',
      'order_date' => $created ? $created->format('M j') : '',
      'order_raw' => $created ? $created->format('Y-m-d') : '',
      'due_date' => '',
      'due_raw' => '',
      'production_date' => '',
      'assignee' => 'Unassigned',
      'assignee_raw' => '',
      'status' => 'Quote',
      'raw_status' => 'rumble_quote',
      'total_qty' => rumble_dashboard_quote_total_qty(is_array($data) ? $data : []),
      'tone' => 'normal',
      'url' => add_query_arg('quote_id', $post->ID, home_url('/rumble/order-details/')),
      'balance_due' => 0,
      'order_number' => (string) $post->ID,
      'type' => 'Quote',
      'item_search' => rumble_dashboard_quote_item_search_text(is_array($data) ? $data : []),
    ];
  }
  return $jobs;
}

function rumble_dashboard_job_from_order($order){
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload = is_array($payload) ? $payload : [];
  $company = $order->get_billing_company();
  $name = trim($order->get_billing_first_name().' '.$order->get_billing_last_name());
  $customer = $company ?: ($name ?: 'Order #'.$order->get_id());
  $needed_by = rumble_clean($order->get_meta('_rumble_needed_by'));
  $event_date = rumble_clean($order->get_meta('_rumble_event_date'));
  $production_date = rumble_clean($order->get_meta('_rumble_production_date') ?: ($payload['production_date'] ?? ''));
  $entered_by = rumble_clean($order->get_meta('_rumble_entered_by'));
  $outside_sales = rumble_clean($order->get_meta('_rumble_outside_sales'));
  $inside_sales = rumble_clean($order->get_meta('_rumble_inside_sales'));
  $designer = rumble_clean($order->get_meta('_rumble_designer'));
  $job_name = rumble_job_detail_job_name($order, $payload);
  $created = $order->get_date_created();
  $status = $order->get_status();
  if ($production_date && $production_date < current_time('Y-m-d') && $status !== 'completed') $production_date = '';
  $status_label = rumble_order_status_label($status);
  $clock = rumble_order_clock_snapshot($order);
  $clock_today = wp_date('Y-m-d', time() - $clock['production_paused_seconds']);
  $title = rumble_dashboard_order_title($order, $payload);
  $total_qty = rumble_dashboard_order_total_qty($order, $payload);

  return [
    'customer' => $customer,
    'title' => $title,
    'job_name' => $job_name,
    'total_qty' => $total_qty,
    'order_date' => $created ? $created->date_i18n('M j') : '',
    'order_raw' => $created ? $created->date_i18n('Y-m-d') : '',
    'due_date' => $needed_by ? date_i18n('M j', strtotime($needed_by)) : '',
    'due_raw' => $needed_by,
	    'production_date' => $production_date ? date_i18n('M j', strtotime($production_date)) : '',
    'production_raw' => $production_date,
    'assignee' => $entered_by ?: 'Unassigned',
    'assignee_raw' => $entered_by,
    'assignment_names' => array_filter([$outside_sales, $inside_sales, $designer]),
    'status' => $status_label,
    'raw_status' => $status,
    'tone' => rumble_dashboard_tone($needed_by, $status, $clock_today),
    'clock_today' => $clock_today,
    'production_seconds' => $clock['seconds']['production'],
    'url' => in_array($status, ['rumble-draft', 'checkout-draft', 'draft'], true) ? rumble_new_order_url($order->get_id()) : rumble_job_details_url($order->get_id()),
    'balance_due' => (float) $order->get_meta('_rumble_balance_due'),
    'order_number' => (string) $order->get_id(),
    'type' => 'Order',
    'item_search' => rumble_dashboard_order_item_search_text($order, is_array($payload) ? $payload : []),
  ];
}

function rumble_order_status_label($status){
  $labels = [
    'prospect' => 'Prospects',
    'rumble-draft' => 'Draft',
    'checkout-draft' => 'Draft',
    'draft' => 'Draft',
    'art-approval' => 'Design Approval',
    'quote' => 'Quote',
    'pending' => 'Needs Invoicing',
    'waiting-payment' => 'Waiting for payment',
    'investigating' => 'Investigating',
    'on-hold' => 'Order Goods',
    'on-order' => 'On Order',
    'ready-pickup' => 'Ready for Pickup',
    'ready-ship' => 'Ready for Ship',
    'ready-delivery' => 'Ready for Delivery',
    'processing' => 'Processing',
    'completed' => 'Completed',
  ];
  return $labels[$status] ?? wc_get_order_status_name($status);
}

function rumble_order_status_options(){
  return [
    'prospect' => 'Prospects',
    'rumble-draft' => 'Draft',
    'art-approval' => 'Design Approval',
    'quote' => 'Quote',
    'pending' => 'Needs Invoicing',
    'waiting-payment' => 'Waiting for payment',
    'investigating' => 'Investigating',
    'on-hold' => 'Order Goods',
    'on-order' => 'On Order',
    'processing' => 'Processing',
    'ready-pickup' => 'Ready for Pickup',
    'ready-ship' => 'Ready for Ship',
    'ready-delivery' => 'Ready for Delivery',
    'completed' => 'Completed',
  ];
}

function rumble_order_status_options_for_order($order){
  $options = rumble_order_status_options();
  if (!$order instanceof WC_Order) return $options;

  $ready_status = rumble_order_ready_status_for_order($order);
  foreach (['ready-pickup', 'ready-ship', 'ready-delivery'] as $status) {
    if ($ready_status !== $status) unset($options[$status]);
  }
  return $options;
}

function rumble_order_detail_action_context(WC_Order $order){
  $detail_status = preg_replace('/^wc-/', '', sanitize_key($order->get_status()));
  $current_user_can_invoice = function_exists('rumble_freshbooks_current_user_can_invoice') && rumble_freshbooks_current_user_can_invoice();
  $purchasing_user_is_eric = function_exists('rumble_purchasing_current_user_is_eric') && rumble_purchasing_current_user_is_eric();
  $show_freshbooks = $current_user_can_invoice;
  $use_freshbooks = function_exists('rumble_invoices_use_freshbooks') && rumble_invoices_use_freshbooks();
  $native_invoice_id = !$use_freshbooks && function_exists('rumble_invoice_for_order') ? rumble_invoice_for_order($order->get_id()) : 0;
  $is_completed_order = $detail_status === 'completed';

  return [
    'detail_status' => $detail_status,
    'selected_status' => in_array($order->get_status(), ['rumble-draft', 'checkout-draft', 'draft'], true) ? 'rumble-draft' : ($order->get_status() === 'ecom' ? 'on-hold' : $order->get_status()),
    'is_completed_order' => $is_completed_order,
    'show_send_quote' => !$is_completed_order && $detail_status === 'quote',
    'show_send_art_approval' => !$is_completed_order && $detail_status === 'art-approval',
    'show_create_freshbooks' => !$is_completed_order && $show_freshbooks && $use_freshbooks && $detail_status === 'pending',
    'show_update_freshbooks' => !$is_completed_order && $show_freshbooks && $use_freshbooks && in_array($detail_status, ['waiting-payment', 'investigating', 'ecom', 'on-hold', 'on-order', 'processing'], true),
    'show_create_invoice' => !$is_completed_order && $show_freshbooks && !$use_freshbooks && !$native_invoice_id && ($detail_status === 'pending' || ($detail_status === 'waiting-payment' && $order->get_meta('_rumble_quote_accepted_at'))),
    'show_update_invoice' => !$is_completed_order && $show_freshbooks && !$use_freshbooks && $native_invoice_id > 0,
    'show_print_work_order' => !$is_completed_order && in_array($detail_status, ['waiting-payment', 'investigating', 'ecom', 'on-hold', 'on-order', 'processing'], true) && (function_exists('rumble_workorders_can_print') ? rumble_workorders_can_print() : rumble_current_user_can_access()),
    'show_shipstation_export' => !$is_completed_order && $detail_status === 'ready-ship' && (!function_exists('rumble_shipstation_enabled') || rumble_shipstation_enabled()) && function_exists('rumble_shipstation_render_export_button'),
    'show_easypost_shipping' => !$is_completed_order && function_exists('rumble_shipping_is_native') && rumble_shipping_is_native(),
    'show_edit_order' => !$is_completed_order && in_array($detail_status, ['rumble-draft', 'checkout-draft', 'draft', 'art-approval', 'quote', 'pending', 'waiting-payment', 'investigating', 'ecom', 'on-hold', 'on-order', 'processing'], true),
    'print_work_order_form_id' => 'rumble-print-workorder-' . $order->get_id(),
  ];
}

function rumble_render_order_remove_button($order){
  if (!$order instanceof WC_Order) return;
  $status = $order->get_status();
  $action = in_array($status, ['rumble-draft', 'checkout-draft', 'draft'], true) ? 'delete' : ($status === 'quote' ? 'cancel' : '');
  if (!$action) return;
  ?><button type="button" data-rumble-remove-order="<?php echo esc_attr($action); ?>" data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>"><?php echo $action === 'delete' ? 'Delete' : 'Cancel'; ?></button><?php
}

function rumble_render_order_detail_actions(WC_Order $order){
  $context = rumble_order_detail_action_context($order);
  ?>
  <div data-rumble-order-actions>
    <?php if ($context['show_print_work_order']): ?>
      <form id="<?php echo esc_attr($context['print_work_order_form_id']); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" target="_blank" hidden>
        <input type="hidden" name="action" value="rumble_generate_workorders_pdf">
        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('rumble_workorders')); ?>">
        <input type="hidden" name="order_numbers" value="<?php echo esc_attr((string) $order->get_order_number()); ?>">
        <input type="hidden" name="order_numbers_pdf" value="1">
      </form>
    <?php endif; ?>
    <?php if ($context['show_create_invoice'] || $context['show_update_invoice']): ?>
      <form id="rumble-create-invoice-<?php echo esc_attr((string) $order->get_id()); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" hidden>
        <?php wp_nonce_field('rumble_invoice_from_order'); ?>
        <input type="hidden" name="action" value="<?php echo $context['show_update_invoice'] ? 'rumble_invoice_update_from_order' : 'rumble_invoice_from_order'; ?>">
        <input type="hidden" name="order_id" value="<?php echo esc_attr((string) $order->get_id()); ?>">
      </form>
    <?php endif; ?>
    <?php if ($context['is_completed_order']): ?>
      <div class="rumble-completed-repeat-bar">
        <label>Status <strong>Completed</strong></label>
        <a class="rumble-repeat-order-link" href="<?php echo esc_url(rumble_repeat_order_url($order->get_id())); ?>">Create Repeat Order</a>
        <?php if (function_exists('rumble_shipping_render_tracking_link')) rumble_shipping_render_tracking_link($order); ?>
      </div>
    <?php else: ?>
      <form class="rumble-status-form" data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>" data-rumble-current-status="<?php echo esc_attr($context['selected_status']); ?>">
        <div class="rumble-action-group rumble-action-group--primary <?php echo function_exists('rumble_shipping_order_tracking') && rumble_shipping_order_tracking($order) ? 'has-tracking' : 'no-tracking'; ?>" data-rumble-action-group="order">
          <label>Status
            <select name="status" aria-label="Order status">
              <?php foreach (rumble_order_status_options_for_order($order) as $value => $label): ?>
                <option value="<?php echo esc_attr($value); ?>" <?php selected($context['selected_status'], $value); ?>><?php echo esc_html($label); ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button type="button" data-rumble-update-order-button>Update</button>
          <?php if ($context['show_edit_order']): ?>
            <a class="rumble-edit-order-link" href="<?php echo esc_url(rumble_new_order_url($order->get_id())); ?>" data-rumble-edit-order-link>Edit</a>
          <?php endif; ?>
          <?php if (function_exists('rumble_shipping_render_tracking_link')) rumble_shipping_render_tracking_link($order); ?>
        <details class="rumble-action-group rumble-action-group--more" data-rumble-action-group="more">
          <summary>More Actions</summary>
          <div class="rumble-more-actions-menu">
        <?php if (!$context['is_completed_order']): ?>
          <a class="rumble-edit-order-link" href="<?php echo esc_url(rumble_add_ons_order_url($order->get_id())); ?>">Add ons</a>
        <?php endif; ?>
        <?php if ($context['show_shipstation_export']): ?>
          <?php rumble_shipstation_render_export_button($order, 'rumble-button'); ?>
        <?php endif; ?>
        <?php if ($context['show_easypost_shipping']): ?>
          <?php rumble_shipping_render_order_link($order); ?>
        <?php endif; ?>
        <?php if ($order->get_status() === 'on-hold'): ?>
          <button type="button" data-rumble-vendor-add="<?php echo esc_attr((string) $order->get_id()); ?>">Add to Purchasing Cart</button>
        <?php endif; ?>
        <?php if ($context['show_update_freshbooks']): ?>
          <button type="button" class="rumble-freshbooks-button" data-rumble-freshbooks-invoice data-rumble-freshbooks-action="update" data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>">Update FreshBooks Invoice</button>
        <?php elseif ($context['show_create_freshbooks']): ?>
          <button type="button" class="rumble-freshbooks-button" data-rumble-freshbooks-invoice data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>">Create FreshBooks Invoice</button>
        <?php elseif ($context['show_create_invoice'] || $context['show_update_invoice']): ?>
          <button type="submit" form="rumble-create-invoice-<?php echo esc_attr((string) $order->get_id()); ?>"><?php echo $context['show_update_invoice'] ? 'Update Invoice' : 'Create Invoice'; ?></button>
        <?php endif; ?>
        <?php if ($context['show_print_work_order']): ?>
          <button type="submit" form="<?php echo esc_attr($context['print_work_order_form_id']); ?>">Print Work Order</button>
        <?php endif; ?>
        <?php if ($context['show_send_quote']): ?>
          <button type="button" data-rumble-send-quote-button data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>">Send to client</button>
        <?php endif; ?>
        <?php if ($context['show_send_art_approval']): ?>
          <button type="button" data-rumble-send-art-approval-button data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>">Send Design Approval</button>
        <?php endif; ?>
        <?php rumble_render_order_remove_button($order); ?>
          </div>
        </details>
        </div>
      </form>
    <?php endif; ?>
    <?php if (function_exists('rumble_vendor_order_summary')) rumble_vendor_order_summary($order); ?>
  </div>
  <?php
}

function rumble_order_detail_actions_html(WC_Order $order){
  ob_start();
  rumble_render_order_detail_actions($order);
  return trim((string) ob_get_clean());
}

function rumble_order_is_quote_status($order, $raw_status = '', $payload = null){
  if (!$order instanceof WC_Order) return false;
  $raw_status = $raw_status !== '' ? (string) $raw_status : (string) $order->get_status();
  $normalized = preg_replace('/^wc-/', '', sanitize_key($raw_status));
  if ($normalized === 'quote') return true;
  if (!in_array($normalized, ['rumble-draft', 'checkout-draft', 'draft'], true)) return false;

  if ($payload === null) {
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  }
  $payload = is_array($payload) ? $payload : [];

  if (rumble_order_truthy($order->get_meta('_rumble_is_quote'))) return true;
  if (rumble_order_truthy($payload['is_quote'] ?? '')) return true;
  return rumble_order_status_label($normalized) === 'Quote';
}

function rumble_order_ready_status_for_order(WC_Order $order){
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload = is_array($payload) ? $payload : [];

  if (rumble_order_truthy($payload['pickup'] ?? '')) return 'ready-pickup';
  if (rumble_order_truthy($payload['ship'] ?? '')) return 'ready-ship';
  if (rumble_order_truthy($payload['deliver'] ?? '')) return 'ready-delivery';

  $status = $order->get_status();
  if (in_array($status, ['ready-pickup', 'ready-ship', 'ready-delivery'], true)) return $status;
  return '';
}

function rumble_order_truthy($value){
  return in_array(strtolower(trim((string) $value)), ['1', 'yes', 'true', 'on'], true);
}

function rumble_job_details_url($order_id){
  return add_query_arg('order_id', absint($order_id), home_url('/rumble/order-details/'));
}

function rumble_new_order_url($order_id = 0){
  $url = home_url('/rumble/new-order/');
  return $order_id ? add_query_arg('order_id', absint($order_id), $url) : $url;
}

function rumble_repeat_order_url($order_id){
  return add_query_arg('repeat_order_id', absint($order_id), home_url('/rumble/new-order/'));
}

function rumble_add_ons_order_url($order_id){
  return add_query_arg('add_ons_order_id', absint($order_id), home_url('/rumble/new-order/'));
}

function rumble_dashboard_order_title($order, $payload){
  if (!empty($payload['items']) && is_array($payload['items'])) {
    foreach ($payload['items'] as $item) {
      $description = rumble_clean($item['description'] ?? '');
      if ($description) return $description;
    }
  }
  foreach ($order->get_items() as $item) return $item->get_name();
  return 'WooCommerce order #'.$order->get_id();
}

function rumble_dashboard_order_total_qty($order, array $payload){
  $total = 0;
  if (!empty($payload['items']) && is_array($payload['items'])) {
    foreach ($payload['items'] as $item) {
      if (!is_array($item) || rumble_is_separator($item)) continue;
      $total += absint($item['qty'] ?? 0);
    }
  }
  if ($total > 0) return $total;

  foreach ($order->get_items('line_item') as $item) {
    if (!rumble_is_separator($item)) $total += absint($item->get_quantity());
  }
  return $total;
}

function rumble_dashboard_quote_total_qty(array $data){
  $total = 0;
  foreach (($data['items'] ?? []) as $item) {
    if (!is_array($item) || rumble_is_separator($item)) continue;
    $total += absint($item['qty'] ?? $item['quantity'] ?? 0);
    if (!empty($item['quantities']) && is_array($item['quantities'])) {
      foreach ($item['quantities'] as $qty) $total += absint($qty);
    }
  }
  return $total;
}

function rumble_dashboard_quote_item_search_text(array $data){
  $parts = [];
  foreach (($data['items'] ?? []) as $item) {
    if (!is_array($item)) continue;
    $parts[] = rumble_clean($item['title'] ?? '');
    $parts[] = rumble_clean($item['item_code'] ?? '');
    $parts[] = rumble_clean($item['vendor_code'] ?? '');
    $parts[] = rumble_clean($item['notes'] ?? '');
    foreach (['vendor_codes', 'colors', 'sizes', 'locations'] as $key) {
      if (!empty($item[$key]) && is_array($item[$key])) {
        $parts[] = implode(' ', array_map('rumble_clean', $item[$key]));
      }
    }
  }
  return implode(' ', array_filter($parts));
}

function rumble_dashboard_order_item_search_text($order, array $payload){
  $parts = [];
  $part_limit = 200;
  if (!empty($payload['items']) && is_array($payload['items'])) {
    foreach (array_slice($payload['items'], 0, 25) as $item) {
      if (!is_array($item)) continue;
      foreach (['description', 'vendor', 'vendor_code', 'item_code', 'color', 'decor_method'] as $key) {
        $parts[] = rumble_clean($item[$key] ?? '');
        if (count($parts) >= $part_limit) break 2;
      }
    }
  }

  foreach ($order->get_items() as $item) {
    $parts[] = $item->get_name();
    if (count($parts) >= $part_limit) break;
    foreach (['Vendor', 'Vendor Code', 'vendor_code', 'Item Code', 'Vendor Item', 'Color', 'Sizes', 'Decor Method'] as $key) {
      $parts[] = rumble_clean($item->get_meta($key));
      if (count($parts) >= $part_limit) break 2;
    }
  }

  return implode(' ', array_filter($parts));
}

function rumble_dashboard_tone($due_raw, $status, $clock_today = null){
  if (rumble_order_status_stops_clock($status)) return 'normal';
  if (in_array($status, ['waiting-payment', 'ecom', 'on-hold'], true)) return 'waiting';
  if (!$due_raw) return in_array($status, ['rumble-draft', 'checkout-draft', 'draft'], true) ? 'risk' : 'normal';
  $today = $clock_today ?? current_time('Y-m-d');
  if ($due_raw < $today) return 'danger';
  if ($due_raw === $today) return 'today';
  return $status === 'processing' ? 'ready' : 'normal';
}

function rumble_dashboard_sort_by_due($a, $b){
  $a_due = $a['due_raw'] ?: '9999-12-31';
  $b_due = $b['due_raw'] ?: '9999-12-31';
  if ($a_due === $b_due) return strcmp($b['order_raw'], $a['order_raw']);
  return strcmp($a_due, $b_due);
}

function rumble_dashboard_job_is_overdue($job){
  return !empty($job['due_raw']) && $job['due_raw'] < ($job['clock_today'] ?? current_time('Y-m-d')) && !rumble_order_status_stops_clock($job['raw_status'] ?? '');
}

function rumble_dashboard_oldest_label($jobs){
  $oldest = null;
  foreach ($jobs as $job) {
    if (rumble_order_status_stops_clock($job['raw_status'] ?? '')) continue;
    if (!isset($job['production_seconds'])) continue;
    $oldest = max($oldest ?? 0, (int) $job['production_seconds']);
  }
  if ($oldest === null) return 'none';
  $days = (int) floor($oldest / DAY_IN_SECONDS);
  return $days === 0 ? 'today' : $days.'d';
}

// Existing dashboard warnings and ages measure only the production clock.
function rumble_order_status_stops_clock($status){
  return rumble_order_clock_group($status) !== 'production';
}

function rumble_render_dashboard_screen(){
  $dashboard = rumble_dashboard_data();
  $stages = $dashboard['stages'];
  $my_work = $dashboard['my_work'];
  $all_todo = $dashboard['assigned_to_me'];
  $assigned_to_me_url = $dashboard['assigned_to_me_url'];
  $calendar = $dashboard['calendar'];
  ?>
      <section class="rumble-hero" aria-labelledby="rumble-dashboard-title">
        <div>
          <h1 id="rumble-dashboard-title">Conveyor Belt</h1>
        </div>
      </section>


      <section class="rumble-workflow" id="workflow" aria-labelledby="rumble-workflow-title">
        <div class="rumble-section-head">
          <div>
            <h2 id="rumble-workflow-title" class="screen-reader-text">Status board stages</h2>
          </div>
        </div>

        <div class="rumble-stage-scrollbar-top" aria-label="Conveyor belt horizontal scroll" tabindex="0"><div></div></div>
        <div class="rumble-stage-board">
          <?php foreach ($stages as $stage): ?>
            <article class="rumble-stage" data-rumble-stage-url="<?php echo esc_url($stage['url']); ?>">
              <header>
                <h3><a class="rumble-stage-link" href="<?php echo esc_url($stage['url']); ?>"><?php echo esc_html($stage['name']); ?></a></h3>
                <span class="rumble-stage-count" aria-label="<?php echo esc_attr($stage['name'].' count'); ?>"><?php echo esc_html((string) $stage['count']); ?></span>
              </header>
              <div class="rumble-stage-meta">
                <span>Oldest <?php echo esc_html($stage['oldest']); ?></span>
                <?php if ($stage['overdue'] > 0): ?>
                  <strong><?php echo esc_html((string) $stage['overdue']); ?> overdue</strong>
                <?php else: ?>
                  <span>No overdue</span>
                <?php endif; ?>
              </div>
              <div class="rumble-job-list">
                <?php foreach (array_slice($stage['jobs'], 0, 5) as $job): ?>
                  <a class="rumble-job-card is-<?php echo esc_attr($job['tone']); ?>" href="<?php echo esc_url($job['url']); ?>">
                    <span class="rumble-job-customer"><?php echo esc_html($job['customer']); ?></span>
                    <?php if (!empty($job['job_name'])): ?>
                      <strong><?php echo esc_html($job['job_name']); ?></strong>
                    <?php endif; ?>
                    <span class="rumble-job-row">
                      <span>Order <?php echo esc_html($job['order_date'] ?: '-'); ?></span>
                    </span>
                    <span class="rumble-job-foot">
                      <span>Entered By <?php echo esc_html($job['assignee']); ?> · Due <?php echo esc_html($job['due_date'] ?: 'Not set'); ?></span>
                    </span>
                  </a>
                <?php endforeach; ?>
                <?php if (!$stage['jobs']): ?>
                  <span class="rumble-empty">No active orders</span>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      </section>

      <section class="rumble-lower-grid">
        <div class="rumble-panel" id="my-work">
          <div class="rumble-section-head">
            <div>
              <p class="rumble-eyebrow">My To Do List</p>
              <h2 class="screen-reader-text">My To Do List</h2>
            </div>
            <?php if (count($all_todo) > 4): ?>
              <a class="rumble-panel-action" href="<?php echo esc_url($assigned_to_me_url); ?>">View All</a>
            <?php endif; ?>
          </div>
          <div class="rumble-work-list">
            <?php foreach ($my_work as $item): ?>
              <a class="rumble-work-item is-<?php echo esc_attr($item['tone']); ?>" href="<?php echo esc_url($item['url']); ?>">
                <span>
                  <strong><?php echo esc_html($item['customer']); ?></strong>
                  <?php echo esc_html($item['title']); ?>
                </span>
                <small><?php echo esc_html($item['status']); ?> · Order <?php echo esc_html($item['order_date'] ?: '-'); ?> · Due <?php echo esc_html($item['due_date'] ?: 'Not set'); ?></small>
              </a>
            <?php endforeach; ?>
            <?php if (!$my_work): ?>
              <span class="rumble-empty">No to-do tasks</span>
            <?php endif; ?>
          </div>
        </div>
      </section>

	      <section class="rumble-panel rumble-calendar" id="reports">
	        <div class="rumble-section-head">
	          <div>
	            <h2>Production calendar</h2>
	            <p class="rumble-calendar-month"><?php echo esc_html($calendar['month'] ?? ''); ?></p>
	          </div>
	        </div>
	        <div class="rumble-calendar-grid" data-rumble-production-calendar>
	          <?php foreach (($calendar['days'] ?? []) as $day): ?>
	            <div class="rumble-calendar-day">
	              <header>
	                <strong><?php echo esc_html($day['label']); ?></strong>
	                <span><?php echo esc_html($day['date']); ?></span>
	              </header>
	              <div class="rumble-calendar-day-list" data-rumble-production-drop-date="<?php echo esc_attr($day['raw']); ?>">
	                <?php foreach ($day['jobs'] as $item): ?>
	                  <a class="rumble-calendar-item is-<?php echo esc_attr($item['tone']); ?>" href="<?php echo esc_url($item['url']); ?>" draggable="true" data-rumble-production-item data-rumble-order-id="<?php echo esc_attr($item['order_number']); ?>">
	                    <strong><?php echo esc_html($item['customer']); ?></strong>
	                    <span>Order <?php echo esc_html($item['order_number']); ?></span>
	                  </a>
	                <?php endforeach; ?>
	                <?php if (!$day['jobs']): ?>
	                  <span class="rumble-calendar-empty-day">No production</span>
	                <?php endif; ?>
	              </div>
	            </div>
	          <?php endforeach; ?>
	        </div>
	        <div class="rumble-calendar-not-set">
	          <h3>Production date not set</h3>
	          <div class="rumble-calendar-not-set-list" data-rumble-production-drop-date="">
	            <?php foreach (($calendar['not_set'] ?? []) as $item): ?>
	              <a class="rumble-calendar-item is-<?php echo esc_attr($item['tone']); ?>" href="<?php echo esc_url($item['url']); ?>" draggable="true" data-rumble-production-item data-rumble-order-id="<?php echo esc_attr($item['order_number']); ?>">
	                <strong><?php echo esc_html($item['customer']); ?></strong>
	                <span>Order <?php echo esc_html($item['order_number']); ?> · Due <?php echo esc_html($item['due_date'] ?: 'Not set'); ?></span>
	              </a>
	            <?php endforeach; ?>
	            <?php if (empty($calendar['not_set'])): ?>
	              <span class="rumble-empty">All production orders have production dates.</span>
	            <?php endif; ?>
	          </div>
	        </div>
	      </section>
  <?php
}

function rumble_render_status_details_screen(){
  $requested = sanitize_title((string) ($_GET['status'] ?? ''));
  if (in_array($requested, ['search-results', 'search_results'], true)) {
    rumble_render_repeats_screen(false);
    return;
  }
  $dashboard = rumble_dashboard_data();
  $selected = null;

  if (!$selected && ($requested === 'todo' || strpos($requested, 'assigned-to-') === 0)) {
    $jobs = $dashboard['assigned_to_me'] ?? [];
    $selected = [
      'name' => 'My To Do List',
      'slug' => 'todo',
      'url' => $dashboard['assigned_to_me_url'] ?? rumble_status_details_url('todo'),
      'count' => count($jobs),
      'oldest' => rumble_dashboard_oldest_label($jobs),
      'overdue' => count(array_filter($jobs, 'rumble_dashboard_job_is_overdue')),
      'jobs' => array_slice($jobs, 0, 4),
      'all_jobs' => $jobs,
    ];
  }

  foreach ($dashboard['stages'] as $stage) {
    if ($selected) break;
    if ($requested === '' || $stage['slug'] === $requested) {
      $selected = $stage;
      break;
    }
  }

  if (!$selected) {
    ?>
    <section class="rumble-panel rumble-status-detail-screen">
      <div class="rumble-section-head">
        <div>
          <p class="rumble-eyebrow">Status details</p>
          <h2>Status not found</h2>
        </div>
      </div>
      <p class="rumble-detail-empty">Choose a status from the conveyor belt.</p>
    </section>
    <?php
    return;
  }

  $jobs = $selected['all_jobs'];
  $show_vendor_cart = $selected['slug'] === 'order-goods' && function_exists('rumble_vendor_cart_indicators');
  $vendor_carts = $show_vendor_cart ? rumble_vendor_cart_indicators() : [];
  ?>
      <section class="rumble-hero" aria-labelledby="rumble-status-details-title">
        <div>
          <h1 id="rumble-status-details-title"><?php echo esc_html($selected['name']); ?></h1>
        </div>
      </section>

      <?php if ($selected['slug'] === 'prospects'): ?>
        <?php if (isset($_GET['prospects_imported'])): ?>
          <div class="rumble-panel rumble-prospects-import-result" role="status">Imported <?php echo esc_html((string) absint($_GET['prospects_imported'])); ?> prospect<?php echo absint($_GET['prospects_imported']) === 1 ? '' : 's'; ?>. <?php echo esc_html((string) absint($_GET['prospects_skipped'] ?? 0)); ?> duplicate<?php echo absint($_GET['prospects_skipped'] ?? 0) === 1 ? '' : 's'; ?> skipped.</div>
        <?php endif; ?>
        <section class="rumble-panel rumble-prospects-dump" data-rumble-prospects-dump hidden>
          <div class="rumble-section-head"><div><p class="rumble-eyebrow">Add prospects</p><h2>Paste Juan's prospect list</h2></div></div>
          <p>Use the city heading, then each business line, description, and call opening in the same format as the original prospect dump.</p>
          <form method="post" action="<?php echo esc_url(home_url('/rumble/status-details/')); ?>">
            <input type="hidden" name="action" value="rumble_import_prospects">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('rumble_prospects_dump')); ?>">
            <textarea name="prospects_dump" rows="16" required placeholder="Saginaw (2)\nBusiness Name · Industry · 989-555-0100\nDescription of the business.\nAsk for the manager. Offer staff apparel.\nHi, this is Beth with Bear Traxs in Freeland. Who handles orders for staff apparel?"></textarea>
            <p><button type="submit">Import Prospects</button></p>
          </form>
        </section>
      <?php endif; ?>

      <section class="rumble-panel rumble-status-detail-screen">
        <div class="rumble-section-head">
          <div>
            <p class="rumble-eyebrow">Status details</p>
            <?php if ($selected['slug'] === 'search_results'): ?>
              <h2><?php echo esc_html((string) $selected['count']); ?> <?php echo esc_html($selected['count'] === 1 ? 'result' : 'results'); ?><?php echo !empty($selected['search_term']) ? ' for "' . esc_html($selected['search_term']) . '"' : ''; ?></h2>
            <?php else: ?>
              <h2><?php echo esc_html((string) $selected['count']); ?> active <?php echo esc_html($selected['slug'] === 'todo' ? ($selected['count'] === 1 ? 'task' : 'tasks') : ($selected['count'] === 1 ? 'order' : 'orders')); ?></h2>
            <?php endif; ?>
          </div>
          <?php if ($selected['slug'] === 'prospects'): ?>
            <button type="button" class="rumble-status-detail-dump-button" data-rumble-prospects-dump-toggle>Prospects Dump</button>
          <?php endif; ?>
        </div>

        <div class="rumble-status-metrics">
          <div><span>Oldest</span><strong><?php echo esc_html($selected['oldest']); ?></strong></div>
          <div><span>Overdue</span><strong><?php echo esc_html((string) $selected['overdue']); ?></strong></div>
          <div><span>Status</span><strong><?php echo esc_html($selected['name']); ?></strong></div>
        </div>

        <div class="rumble-status-table-wrap">
          <table class="rumble-status-table">
            <thead>
              <tr>
                <th>Customer</th>
                <th>Order</th>
                <th>Order Date</th>
                <th>Entered By</th>
                <th>Due</th>
                <?php if ($show_vendor_cart): ?><th>Vendor Cart</th><?php endif; ?>
	                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($jobs as $job):
                $cart = $vendor_carts[(int)$job['order_number']] ?? null;
                $cart_full = false;
                $required_qty = 0;
                if ($cart) {
                  $cart_order = wc_get_order((int)$job['order_number']);
                  if ($cart_order) {
                    $requirements = rumble_vendor_requirements($cart_order);
                    $required_qty = array_sum(array_column($requirements, 'qty'));
                    $stock = $cart_order->get_meta('_rumble_stock_pulls', true);
                    $cart_full = !empty($requirements);
                    foreach ($requirements as $key=>$line) {
                      $stock_qty = is_array($stock) ? (int)($stock[$key]['qty'] ?? 0) : 0;
                      if (($cart['keys'][$key] ?? 0) + $stock_qty < $line['qty']) $cart_full = false;
                    }
                  }
                }
              ?>
                <tr class="is-<?php echo esc_attr($job['tone'].($cart ? ($cart_full ? ' is-vendor-cart-added' : ' is-vendor-cart-partial') : '')); ?>" data-rumble-row-url="<?php echo esc_url($job['url']); ?>" tabindex="0">
                  <td><strong><?php echo esc_html($job['customer']); ?></strong><span><?php echo esc_html($job['type']); ?> #<?php echo esc_html($job['order_number']); ?></span></td>
                  <td>
                    <strong><?php echo esc_html($job['job_name'] ?: $job['title']); ?></strong>
                    <span>Pieces: <b><?php echo esc_html((string) absint($job['total_qty'] ?? 0)); ?></b></span>
                    <span>Status: <b><?php echo esc_html($job['status']); ?></b></span>
                  </td>
                  <td><?php echo esc_html($job['order_date'] ?: '-'); ?></td>
                  <td><?php echo esc_html($job['assignee']); ?></td>
                  <td><?php echo esc_html($job['due_date'] ?: 'Not set'); ?></td>
                  <?php if ($show_vendor_cart): ?>
                    <td>
                      <?php if ($cart): ?>
                        <strong><?php echo esc_html($cart_full ? 'Added to Vendor Cart' : 'Partially Added'); ?></strong>
                        <span><?php echo esc_html($cart['qty'].' of '.$required_qty.' pieces in carts / POs'); ?></span>
                        <?php foreach ($cart['carts'] as $entry): ?>
                          <span><a href="<?php echo esc_url(home_url('/rumble/purchasing/').'#vendor-po-'.$entry['id']); ?>"><?php echo esc_html($entry['label']); ?></a></span>
                        <?php endforeach; ?>
                      <?php else: ?>
                        <span>Not Added</span>
                      <?php endif; ?>
                    </td>
                  <?php endif; ?>
	                  <td>
	                    <div class="rumble-status-actions">
                      <?php if (in_array(($job['raw_status'] ?? ''), ['waiting-payment', 'on-order'], true)): ?>
		                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" target="_blank">
		                          <input type="hidden" name="action" value="rumble_generate_workorders_pdf">
			                          <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('rumble_workorders')); ?>">
			                          <input type="hidden" name="order_numbers" value="<?php echo esc_attr((string) $job['order_number']); ?>">
			                          <input type="hidden" name="order_numbers_pdf" value="1">
			                          <button type="submit">Print Work Order</button>
			                        </form>
	                      <?php endif; ?>
	                      <a href="<?php echo esc_url($job['url']); ?>">Open</a>
	                    </div>
	                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$jobs): ?>
                <tr><td colspan="<?php echo $show_vendor_cart ? 7 : 6; ?>"><?php echo esc_html($selected['slug'] === 'search_results' ? 'No matching orders or quotes.' : ($selected['slug'] === 'todo' ? 'No active to-do tasks.' : 'No active orders in this status.')); ?></td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
  <?php
}

function rumble_render_work_orders_screen(){
  $nonce = wp_create_nonce('rumble_workorders');
  $action = admin_url('admin-post.php');
  ?>
      <section class="rumble-hero" aria-labelledby="rumble-workorders-title">
        <div>
          <h1 id="rumble-workorders-title">Work Orders</h1>
        </div>
      </section>

      <section class="rumble-panel rumble-workorders-screen">
        <div class="rumble-section-head">
          <div>
            <p class="rumble-eyebrow">Production printouts</p>
            <h2>Print Documents</h2>
          </div>
        </div>

        <div class="rumble-workorder-grid">
          <form class="rumble-workorder-card" method="post" action="<?php echo esc_url($action); ?>" target="_blank">
            <input type="hidden" name="action" value="rumble_generate_workorders_pdf">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
            <input type="hidden" name="production_batch" value="1">
            <h3>Print New Production Work Orders</h3>
            <p>Prints unprinted Order Goods, On Order and Processing orders, then marks them printed.</p>
            <button type="submit">Print Unprinted Work Orders</button>
          </form>

          <form class="rumble-workorder-card" method="post" action="<?php echo esc_url($action); ?>" target="_blank">
            <input type="hidden" name="action" value="rumble_generate_packing_slips_pdf">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
            <h3>Packing Slip</h3>
            <label>Order numbers
              <textarea name="order_numbers" rows="5" placeholder="44005, 44006, 44007"></textarea>
            </label>
            <button type="submit">Generate PDF</button>
          </form>

          <form class="rumble-workorder-card" method="post" action="<?php echo esc_url($action); ?>" target="_blank">
            <input type="hidden" name="action" value="rumble_blank_workorder_pdf">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
            <h3>Blank Order Form</h3>
            <p>Printable intake form based on the New Order screen.</p>
            <button type="submit">Print Blank Order Form</button>
          </form>

          <?php if (function_exists('rumble_shipping_is_native') && rumble_shipping_is_native() && function_exists('rumble_shipping_can_access') && rumble_shipping_can_access()): ?>
            <div class="rumble-workorder-card rumble-workorder-card--shipping">
              <h3>Manual Shipping Label</h3>
              <p>Ship a return, vendor package, or any shipment that is not tied to a customer order. Enter the destination, package details, and choose an EasyPost rate before buying postage.</p>
              <button class="rumble-workorder-card__action" type="button" data-rumble-shipping-label data-manual="1">Create EasyPost Label</button>
            </div>
          <?php endif; ?>
        </div>
      </section>
  <?php
}

function rumble_new_order_payload_from_order($order){
  if (!$order instanceof WC_Order) return [];
  if (function_exists('rumble_wc_bridge_payload_from_order')) {
    $payload = rumble_wc_bridge_payload_from_order($order);
    $saved = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    if (is_array($payload) && is_array($saved) && array_key_exists('email', $saved)) $payload['email'] = $saved['email'];
    if (is_array($payload) && !empty($payload['items']) && is_array($payload['items'])) {
      $line_items = array_values($order->get_items('line_item'));
      foreach ($payload['items'] as $index => $item) {
        $order_item = $line_items[$index] ?? null;
        if (!$order_item instanceof WC_Order_Item_Product || !is_array($item)) continue;
        if (rumble_is_separator($order_item)) { $payload['items'][$index] = rumble_separator_payload(['description' => $order_item->get_name()]); continue; }
        $sizes = rumble_order_item_size_breakdown($order_item);
        $payload['items'][$index]['description'] = rumble_order_item_display_name($order_item, $sizes);
        foreach (['xs', 's', 'm', 'l', 'xl', 'other'] as $key) {
          if (empty($payload['items'][$index][$key])) {
            $payload['items'][$index][$key] = (int) ($sizes[$key] ?? 0);
          }
        }
        if (empty(rumble_new_order_art_links($payload['items'][$index]['art_links'] ?? ''))) {
          $payload['items'][$index]['art_links'] = wp_json_encode(rumble_order_item_art_links($order_item));
        }
      }
    }
    return is_array($payload) ? $payload : [];
  }

  $created = $order->get_date_created();
  $grand_total = (float) $order->get_total();
  $tax_total = (float) $order->get_total_tax();
  $shipping_total = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
  return [
    'order_date' => $created ? $created->date_i18n('Y-m-d') : '',
    'company' => $order->get_billing_company(),
    'job_name' => rumble_clean($order->get_meta('_rumble_job_name')),
    'buyer_first' => $order->get_billing_first_name(),
    'buyer_last' => $order->get_billing_last_name(),
    'billing_street' => $order->get_billing_address_1(),
    'billing_city' => $order->get_billing_city(),
    'billing_state' => $order->get_billing_state(),
    'billing_zip' => $order->get_billing_postcode(),
    'phone' => $order->get_billing_phone(),
    'email' => $order->get_billing_email(),
    'ship_to' => $order->get_shipping_company(),
    'shipping_street' => $order->get_shipping_address_1(),
    'shipping_city' => $order->get_shipping_city(),
    'shipping_state' => $order->get_shipping_state(),
    'shipping_zip' => $order->get_shipping_postcode(),
    'needed_by' => rumble_clean($order->get_meta('_rumble_needed_by')),
    'event_date' => rumble_clean($order->get_meta('_rumble_event_date')),
    'entered_by' => rumble_clean($order->get_meta('_rumble_entered_by')),
    'outside_sales' => rumble_clean($order->get_meta('_rumble_outside_sales')),
    'inside_sales' => rumble_clean($order->get_meta('_rumble_inside_sales')),
    'designer' => rumble_clean($order->get_meta('_rumble_designer')),
    'delivery_notes' => rumble_clean($order->get_meta('_rumble_delivery_notes')),
    'hard_deadline_reason' => rumble_clean($order->get_meta('_rumble_hard_deadline_reason')),
    'notes' => $order->get_customer_note(),
    'private_notes' => rumble_clean($order->get_meta('_rumble_private_notes')),
    'shipping_fee' => $shipping_total ? wc_format_decimal($shipping_total, wc_get_price_decimals()) : '',
    'sub_total' => $grand_total ? wc_format_decimal(max(0, $grand_total - $tax_total - $shipping_total), wc_get_price_decimals()) : '',
    'tax' => $tax_total ? wc_format_decimal($tax_total, wc_get_price_decimals()) : '',
    'grand_total' => $grand_total ? wc_format_decimal($grand_total, wc_get_price_decimals()) : '',
  ];
		}

function rumble_order_item_size_breakdown($item){
  if (!$item instanceof WC_Order_Item_Product) {
    return ['xs' => 0, 's' => 0, 'm' => 0, 'l' => 0, 'xl' => 0, 'other' => 0];
  }

  $qty = max(1, absint($item->get_quantity()));
  if (function_exists('rumble_wc_bridge_size_breakdown')) {
    $sizes = rumble_wc_bridge_size_breakdown($item, $qty);
    if (is_array($sizes)) {
      return array_merge(['xs' => 0, 's' => 0, 'm' => 0, 'l' => 0, 'xl' => 0, 'other' => 0], $sizes);
    }
  }

  return rumble_parse_item_sizes((string) $item->get_meta('Sizes'));
}

function rumble_order_item_single_size_label(array $sizes){
  $labels = ['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', 'other' => 'Other'];
  $matches = [];
  foreach ($labels as $key => $label) {
    if (absint($sizes[$key] ?? 0) > 0) $matches[] = $label;
  }
  return count($matches) === 1 ? $matches[0] : '';
}

function rumble_order_item_display_name($item, array $sizes = []){
  $name = trim((string) ($item instanceof WC_Order_Item_Product ? $item->get_name() : ''));
  if ($name === '') return '';

  $color = trim((string) ($item instanceof WC_Order_Item_Product ? $item->get_meta('Color') : ''));
  $size = rumble_order_item_single_size_label($sizes);

  if ($color !== '' && $size !== '') {
    $pattern = '/\s*-\s*' . preg_quote($color, '/') . '\s*,\s*' . preg_quote($size, '/') . '\s*$/i';
    $next = preg_replace($pattern, '', $name);
    if (is_string($next) && $next !== '') return trim($next);
  }
  if ($size !== '') {
    $pattern = '/\s*,\s*' . preg_quote($size, '/') . '\s*$/i';
    $next = preg_replace($pattern, '', $name);
    if (is_string($next) && $next !== '') return trim($next);
  }

  return $name;
}

function rumble_render_employee_select($name, $label, $selected, $locked = false){
  $selected = rumble_clean($selected);
  ?>
  <label><?php echo esc_html($label); ?>
    <select name="<?php echo esc_attr($name); ?>" <?php disabled($locked); ?>>
      <option value="">Select employee</option>
      <?php foreach (rumble_employee_options() as $employee): ?>
        <option value="<?php echo esc_attr($employee); ?>" <?php selected($selected, $employee); ?>><?php echo esc_html($employee); ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php
}
	
	function rumble_render_new_order_screen($logo_url){
  $edit_order_id = absint($_GET['order_id'] ?? 0);
  $edit_order = $edit_order_id && function_exists('wc_get_order') ? wc_get_order($edit_order_id) : false;
  $repeat_order_id = !$edit_order_id ? absint($_GET['repeat_order_id'] ?? 0) : 0;
  $repeat_order = $repeat_order_id && function_exists('wc_get_order') ? wc_get_order($repeat_order_id) : false;
  if ($repeat_order && $repeat_order->get_status() !== 'completed') $repeat_order = false;
  $add_ons_order_id = !$edit_order_id && !$repeat_order_id ? absint($_GET['add_ons_order_id'] ?? 0) : 0;
  $add_ons_order = $add_ons_order_id && function_exists('wc_get_order') ? wc_get_order($add_ons_order_id) : false;
  if ($add_ons_order && in_array($add_ons_order->get_status(), ['completed', 'cancelled', 'refunded', 'failed', 'trash'], true)) $add_ons_order = false;
  $copy_order = $repeat_order ?: $add_ons_order;
  // Do not sync orders while rendering the edit form. The bridge sync can do
  // expensive affiliate/store checks and has been the common source of Rumble
  // page 500s on authenticated screens.
  $payload = $edit_order ? json_decode((string) $edit_order->get_meta('_rumble_new_order_payload'), true) : [];
  $payload = is_array($payload) ? $payload : [];
  if ($edit_order) {
    $payload = array_merge($payload, rumble_new_order_payload_from_order($edit_order));
  } elseif ($copy_order) {
    if ($copy_order instanceof WC_Order) {
      $copy_payload = json_decode((string) $copy_order->get_meta('_rumble_new_order_payload'), true);
      $copy_payload = is_array($copy_payload) ? $copy_payload : [];
      $payload = array_merge($copy_payload, rumble_new_order_payload_from_order($copy_order));
      unset($payload['woocommerce_order_number']);
      $payload['is_quote'] = '';
      $payload['order_date'] = current_time('Y-m-d');
    }
  }
  $draft_items = !empty($payload['items']) && is_array($payload['items']) ? array_values($payload['items']) : [];
  $value = function($key, $default = '') use ($payload) {
    return rumble_clean($payload[$key] ?? $default);
  };
	  $item_value = function($index, $key) use ($draft_items) {
	    return rumble_clean($draft_items[$index][$key] ?? '');
	  };
	  $item_raw_value = function($index, $key) use ($draft_items) {
	    $value = $draft_items[$index][$key] ?? '';
	    if (is_array($value)) $value = wp_json_encode($value);
	    return is_string($value) ? $value : '';
	  };
	  $vendors = function_exists('rumble_bumblebee_vendors') ? rumble_bumblebee_vendors() : [];
  $vendor_codes = is_array($vendors) ? array_column($vendors, 'code') : [];
  $sizes = ['XS', 'S', 'M', 'L', 'XL', 'Other'];
  $item_row_count = max(1, count($draft_items) + 1);
  $quote_checked = $value('is_quote');
  $art_approval_checked = $value('art_approval');
  if ($edit_order instanceof WC_Order) {
    $quote_checked = preg_replace('/^wc-/', '', sanitize_key($edit_order->get_status())) === 'quote' ? '1' : '';
    $art_approval_checked = preg_replace('/^wc-/', '', sanitize_key($edit_order->get_status())) === 'art-approval' ? '1' : '';
  }
  ?>
  <section class="rumble-panel rumble-order-screen" id="new-order" aria-labelledby="rumble-new-order-title">
    <div class="rumble-order-header">
      <div></div>
      <?php if ($logo_url): ?>
        <img src="<?php echo esc_url($logo_url); ?>" alt="The Bear Traxs">
      <?php endif; ?>
      <?php $store_address = rumble_store_address_lines(); ?>
      <address>
        <strong><?php echo esc_html($store_address[0] ?? ''); ?></strong>
        <span><?php echo esc_html($store_address[1] ?? ''); ?></span>
        <span><?php echo esc_html(rumble_store_phone()); ?></span>
        <span>info@thebeartraxs.com</span>
      </address>
    </div>

    <div class="rumble-section-head">
      <div>
        <h2 id="rumble-new-order-title"><?php echo $edit_order ? 'Edit Order' : ($add_ons_order ? 'Add ons — New Order' : 'New Order'); ?></h2>
        <?php if ($add_ons_order): ?>
          <p>Copied from order #<?php echo esc_html((string) $add_ons_order->get_order_number()); ?>. Save creates a new order.</p>
        <?php endif; ?>
        <label class="rumble-quote-toggle"><input type="checkbox" name="art_approval" value="1" form="rumble-new-order-form" <?php checked($art_approval_checked, '1'); ?>> Design Approval</label>
        <label class="rumble-quote-toggle"><input type="checkbox" name="is_quote" value="1" form="rumble-new-order-form" <?php checked($quote_checked, '1'); ?>> Quote</label>
      </div>
      <div class="rumble-order-actions">
        <button type="button" data-rumble-order-action="auto">Save</button>
        <?php rumble_render_order_remove_button($edit_order); ?>
      </div>
    </div>

	    <form class="rumble-order-form" id="rumble-new-order-form">
	      <input type="hidden" name="woocommerce_order_number" value="<?php echo esc_attr($edit_order_id ? (string) $edit_order_id : ''); ?>">
      <?php rumble_render_order_customer_fields($value, $edit_order); ?>

      <fieldset class="rumble-items-fieldset">
        <legend>Items</legend>
        <div class="rumble-items-table" role="table" aria-label="Order items">
          <div class="rumble-items-row rumble-items-head" role="row">
            <span>Move</span>
            <span>Qty</span>
            <span>Vendor</span>
            <span>Item Code</span>
            <span>Description</span>
            <span>Design</span>
            <span>Color</span>
            <?php foreach ($sizes as $size): ?>
              <span><?php echo esc_html($size); ?></span>
            <?php endforeach; ?>
            <span>Decor Method</span>
            <span>Price Each</span>
            <span>Sales Tax</span>
            <span>Total</span>
          </div>
          <?php for ($i = 1; $i <= $item_row_count; $i++): ?>
            <?php $item_index = $i - 1; ?>
            <div class="rumble-items-row<?php echo $item_value($item_index, 'row_type') === 'separator' ? ' is-separator' : ''; ?>" role="row">
              <input type="hidden" name="items[<?php echo esc_attr((string) $i); ?>][row_type]" value="<?php echo esc_attr($item_value($item_index, 'row_type')); ?>" data-rumble-row-type>
              <button type="button" class="rumble-row-handle" data-rumble-drag-row aria-label="Move line item <?php echo esc_attr((string) $i); ?>" title="Move line item"><span class="screen-reader-text">Move line item <?php echo esc_html((string) $i); ?></span></button>
              <input aria-label="Quantity <?php echo esc_attr((string) $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][qty]" inputmode="numeric" pattern="[0-9]*" value="<?php echo esc_attr($item_value($item_index, 'qty')); ?>" data-rumble-qty data-rumble-number-only readonly>
              <select aria-label="Vendor <?php echo esc_attr((string) $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][vendor_code]" data-rumble-vendor>
                <option value=""></option>
                <?php foreach ($vendors as $vendor): ?>
                  <option value="<?php echo esc_attr($vendor['code']); ?>" data-name="<?php echo esc_attr($vendor['name']); ?>" <?php selected($item_value($item_index, 'vendor_code'), $vendor['code']); ?>><?php echo esc_html($vendor['name']); ?></option>
                <?php endforeach; ?>
                <?php if ($item_value($item_index, 'vendor_code') && !in_array($item_value($item_index, 'vendor_code'), $vendor_codes, true)): ?>
                  <option value="<?php echo esc_attr($item_value($item_index, 'vendor_code')); ?>" selected><?php echo esc_html($item_value($item_index, 'vendor_code')); ?></option>
                <?php endif; ?>
                <?php if (!$vendors): ?>
                  <option value="" disabled>No Bumblebee vendors found</option>
                <?php endif; ?>
              </select>
              <input type="hidden" name="items[<?php echo esc_attr((string) $i); ?>][vendor]" value="<?php echo esc_attr($item_value($item_index, 'vendor')); ?>" data-rumble-vendor-name>
              <input aria-label="Item code <?php echo esc_attr((string) $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][item_code]" value="<?php echo esc_attr($item_value($item_index, 'item_code')); ?>" data-rumble-item-code>
              <textarea aria-label="Description <?php echo esc_attr((string) $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][description]" rows="1" data-rumble-description><?php echo esc_textarea($item_value($item_index, 'description')); ?></textarea>
              <label class="rumble-art-cell">
                <span class="screen-reader-text">Design links <?php echo esc_html((string) $i); ?></span>
                <input type="hidden" name="items[<?php echo esc_attr((string) $i); ?>][art_links]" value="<?php echo esc_attr($item_raw_value($item_index, 'art_links')); ?>" data-rumble-art-links>
                <button type="button" class="rumble-art-button" data-rumble-art-button aria-label="Add design links for line <?php echo esc_attr((string) $i); ?>">Design</button>
              </label>
              <textarea aria-label="Color <?php echo esc_attr((string) $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][color]" rows="1"><?php echo esc_textarea($item_value($item_index, 'color')); ?></textarea>
              <?php foreach ($sizes as $size): ?>
                <input aria-label="<?php echo esc_attr($size . ' quantity ' . $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][<?php echo esc_attr(strtolower($size)); ?>]" inputmode="numeric" pattern="[0-9]*" value="<?php echo esc_attr($item_value($item_index, strtolower($size))); ?>" data-rumble-size-qty data-rumble-number-only>
              <?php endforeach; ?>
              <?php
                $decor_selected = array_values(array_filter(array_map('trim', explode(',', $item_value($item_index, 'decor_method'))), 'strlen'));
                $decor_options = array_values(array_unique(array_merge(['Screen Print', 'DTG', 'Embroidery', 'DTF', 'Cut Vinyl', 'UV'], $decor_selected)));
              ?>
              <details class="rumble-status-dropdown rumble-decor-dropdown" data-rumble-decor>
                <summary aria-label="Decor methods <?php echo esc_attr((string) $i); ?>"><?php echo esc_html(implode(', ', $decor_selected) ?: 'None selected'); ?></summary>
                <input type="hidden" name="items[<?php echo esc_attr((string) $i); ?>][decor_method]" value="<?php echo esc_attr(implode(', ', $decor_selected)); ?>" data-rumble-decor-value>
                <div>
                  <?php foreach ($decor_options as $decor_option): ?>
                    <label><input type="checkbox" value="<?php echo esc_attr($decor_option); ?>" data-rumble-decor-option <?php checked(in_array($decor_option, $decor_selected, true)); ?>> <?php echo esc_html($decor_option); ?></label>
                  <?php endforeach; ?>
                </div>
              </details>
              <input aria-label="Price each <?php echo esc_attr((string) $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][price_each]" inputmode="decimal" value="<?php echo esc_attr($item_value($item_index, 'price_each')); ?>" data-rumble-currency data-rumble-price>
              <label class="rumble-tax-check"><span class="screen-reader-text">Sales tax <?php echo esc_html((string) $i); ?></span><input type="checkbox" name="items[<?php echo esc_attr((string) $i); ?>][sales_tax]" value="1" <?php checked($item_value($item_index, 'sales_tax'), '1'); ?> data-rumble-sales-tax></label>
              <label class="rumble-total-cell">
                <span class="screen-reader-text">Total <?php echo esc_html((string) $i); ?></span>
                <input aria-label="Total <?php echo esc_attr((string) $i); ?>" name="items[<?php echo esc_attr((string) $i); ?>][total]" value="<?php echo esc_attr($item_value($item_index, 'total')); ?>" data-rumble-total readonly>
                <button type="button" class="rumble-line-action rumble-line-delete" data-rumble-delete-row aria-label="Delete line item <?php echo esc_attr((string) $i); ?>" title="Delete line item">X</button>
                <button type="button" class="rumble-line-action rumble-line-separator" data-rumble-add-separator title="Add separator below this line" aria-label="Add separator below this line">+</button>
                <button type="button" class="rumble-line-action rumble-line-duplicate" data-rumble-duplicate-row aria-label="Duplicate line item <?php echo esc_attr((string) $i); ?>" title="Duplicate line item">+</button>
              </label>
            </div>
          <?php endfor; ?>
        </div>
      </fieldset>

      <div class="rumble-order-bottom">
        <fieldset class="rumble-notes-fieldset">
          <legend>Notes</legend>
          <textarea name="notes" rows="6"><?php echo esc_textarea($value('notes')); ?></textarea>
          <p>Design approval delays may postpone order due date. Custom merchandise is made for the customer and is not subject to cancellation, return, or exchange after approval.</p>
        </fieldset>

        <fieldset class="rumble-totals-fieldset">
          <legend>Totals</legend>
          <label>Sub Total<input name="sub_total" value="<?php echo esc_attr($value('sub_total')); ?>" data-rumble-sub-total readonly></label>
          <label>Tax<input name="tax" value="<?php echo esc_attr($value('tax')); ?>" data-rumble-tax-total readonly></label>
          <label>Shipping<input name="shipping_fee" inputmode="decimal" value="<?php echo esc_attr($value('shipping_fee')); ?>" data-rumble-currency readonly></label>
          <div class="rumble-edit-total-row"><span>Total Pieces: <strong data-rumble-total-pieces><?php echo esc_html((string) array_sum(array_map(function($item){ return rumble_is_separator($item) ? 0 : absint($item['qty'] ?? 0); }, $payload['items'] ?? []))); ?></strong></span>
          <label>Total<input name="grand_total" value="<?php echo esc_attr($value('grand_total')); ?>" data-rumble-grand-total readonly></label></div>
        </fieldset>
      </div>

      <div class="rumble-order-actions rumble-order-actions-bottom">
        <button type="button" data-rumble-order-action="auto">Save</button>
        <?php rumble_render_order_remove_button($edit_order); ?>
      </div>
    </form>

    <?php $new_order_notes = $edit_order ? rumble_order_notes($edit_order->get_id()) : []; ?>
    <div class="rumble-detail-card rumble-new-order-notes" data-rumble-new-order-notes-panel <?php echo $edit_order ? '' : 'hidden'; ?>>
      <h3>Notes</h3>
      <form class="rumble-note-form" data-rumble-order-id="<?php echo esc_attr($edit_order ? (string) $edit_order->get_id() : ''); ?>">
        <textarea name="note" rows="3" placeholder="Add a note"></textarea>
        <div>
          <select name="note_type" aria-label="Note type">
            <option value="private" selected>Private note</option>
            <option value="customer">Customer note</option>
          </select>
          <button type="submit">Add Note</button>
        </div>
      </form>
      <div class="rumble-note-list" data-rumble-note-list>
        <?php foreach ($new_order_notes as $note): ?>
          <?php rumble_render_order_note($note); ?>
        <?php endforeach; ?>
        <?php if (!$new_order_notes): ?>
          <p class="rumble-note-empty">No notes yet.</p>
        <?php endif; ?>
      </div>
    </div>

    <div class="rumble-detail-card rumble-todo-card rumble-new-order-todo" data-rumble-new-order-todo-panel <?php echo $edit_order ? '' : 'hidden'; ?>>
      <h3>To Do</h3>
      <form class="rumble-todo-form" data-rumble-order-id="<?php echo esc_attr($edit_order ? (string) $edit_order->get_id() : ''); ?>">
        <?php rumble_render_employee_select('employee', 'Employee', ''); ?>
        <label>Task
          <select name="task" required>
            <option value="">Select task</option>
            <?php foreach (rumble_todo_task_options() as $task_option): ?>
              <option value="<?php echo esc_attr($task_option); ?>"><?php echo esc_html($task_option); ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Notes
          <textarea name="notes" rows="4"></textarea>
        </label>
        <button type="submit">Save Task</button>
      </form>
    </div>
  </section>
  <?php
}

function rumble_render_job_details_screen(){
  $order_id = absint($_GET['order_id'] ?? 0);
  $quote_id = absint($_GET['quote_id'] ?? 0);
  $order = $order_id && function_exists('wc_get_order') ? wc_get_order($order_id) : false;

  if (!$order && $quote_id) {
    rumble_render_quote_details_screen($quote_id);
    return;
  }

  if (!$order) {
    ?>
    <section class="rumble-panel rumble-job-detail-screen">
      <div class="rumble-section-head">
        <div>
          <p class="rumble-eyebrow">Order details</p>
          <h2>No order selected</h2>
        </div>
      </div>
      <p class="rumble-detail-empty">Pick an order from the dashboard or search results.</p>
    </section>
    <?php
    return;
  }

  // Do not run a full WooCommerce bridge sync while rendering order details.
  // That sync can perform expensive affiliate/store checks and turn this page
  // load into a 500 for authenticated users.

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload = is_array($payload) ? $payload : [];
  $customer_company = rumble_clean($order->get_billing_company() ?: ($payload['company'] ?? ''));
  $customer_first = rumble_clean($order->get_billing_first_name() ?: ($payload['buyer_first'] ?? ''));
  $customer_last = rumble_clean($order->get_billing_last_name() ?: ($payload['buyer_last'] ?? ''));
  $customer = $order->get_billing_company() ?: trim($order->get_billing_first_name().' '.$order->get_billing_last_name());
  $customer = $customer ?: 'Order #'.$order->get_id();
  $job_name = rumble_job_detail_job_name($order, $payload);
  $raw_status = $order->get_status();
  $selected_status = in_array($raw_status, ['rumble-draft', 'checkout-draft', 'draft'], true) ? 'rumble-draft' : $raw_status;
  $status = rumble_order_status_label($raw_status);
  $is_quote_status = rumble_order_is_quote_status($order, $raw_status, $payload);
  $order_date = rumble_order_created_date_value($order);
  $production_date = rumble_clean($order->get_meta('_rumble_production_date') ?: ($payload['production_date'] ?? ''));
  $needed_by = rumble_clean($order->get_meta('_rumble_needed_by'));
  $event_date = rumble_clean($order->get_meta('_rumble_event_date'));
  $entered_by = rumble_clean($order->get_meta('_rumble_entered_by'));
  $delivery_notes = rumble_clean($order->get_meta('_rumble_delivery_notes'));
  $deadline_reason = rumble_clean($order->get_meta('_rumble_hard_deadline_reason'));
  $intake_notes = trim((string) ($order->get_customer_note() ?: ($payload['notes'] ?? '')));
  if (absint($order->get_meta('_rumble_customer_notes_comment_id'))) $intake_notes = '';
  $items = rumble_job_detail_items($order, $payload);
  $detail_size_keys = ['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', 'other' => 'Other'];
  $detail_visible_sizes = [];
  foreach ($detail_size_keys as $detail_size_key => $detail_size_label) {
    foreach ($items as $detail_item) {
      if (!rumble_is_separator($detail_item) && absint($detail_item[$detail_size_key] ?? 0) > 0) {
        $detail_visible_sizes[$detail_size_key] = true;
        break;
      }
    }
  }
  $detail_size_column_count = count($detail_visible_sizes);
  $detail_grid_columns = '78px 60px minmax(100px,1.15fr) 45px 78px ' . ($detail_size_column_count ? 'repeat(' . $detail_size_column_count . ',32px) ' : '') . 'minmax(78px,.85fr) 60px 48px 80px';
  $sales_tax_total = rumble_job_detail_sales_tax_total($order, $payload);
  $subtotal_minus_tax = max(0, (float) $order->get_total() - $sales_tax_total);
  $shipping_total = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
  $total_garments = array_sum(array_map(function($item){ return rumble_is_separator($item) ? 0 : absint($item['qty'] ?? 0); }, $items));
  $notes = rumble_order_notes($order->get_id());
  $requested_todo_id = sanitize_text_field(wp_unslash($_GET['todo_id'] ?? ''));
  $selected_todo_task = $requested_todo_id ? rumble_order_open_todo_task($order, $requested_todo_id) : null;
  $freshbooks_invoice_id = (string) $order->get_meta(RUMBLE_FB_INVOICE_META);
  $freshbooks_invoice_url = function_exists('rumble_freshbooks_invoice_url') ? rumble_freshbooks_invoice_url($freshbooks_invoice_id) : '';
  $detail_status = preg_replace('/^wc-/', '', sanitize_key($raw_status));
  $is_completed_order = $detail_status === 'completed';
  ?>
	  <section class="rumble-hero" aria-labelledby="rumble-job-details-title">
	    <div>
	      <h1 id="rumble-job-details-title"><?php echo esc_html($customer); ?></h1>
	      <?php if ($job_name !== ''): ?>
	        <p class="rumble-hero-job-name"><?php echo esc_html($job_name); ?></p>
	      <?php endif; ?>
	    </div>
	  </section>

  <section class="rumble-panel rumble-job-detail-screen">
    <?php if (function_exists('rumble_shipstation_render_notice')) rumble_shipstation_render_notice(); ?>
    <div class="rumble-section-head">
      <div>
        <p class="rumble-eyebrow">Order #<?php echo esc_html((string) $order->get_id()); ?></p>
        <h2><?php echo esc_html($status); ?></h2>
      </div>
      <?php rumble_render_order_detail_actions($order); ?>
    </div>

    <div class="rumble-detail-grid">
      <div class="rumble-detail-main">
        <div class="rumble-detail-quick">
	          <div><span>In Hands Date</span><strong data-rumble-quick-date="needed_by"><?php echo esc_html($needed_by ? date_i18n('M j, Y', strtotime($needed_by)) : 'Not set'); ?></strong></div>
	          <div><span>Event Date</span><strong data-rumble-quick-date="event_date"><?php echo esc_html($event_date ? date_i18n('M j, Y', strtotime($event_date)) : 'Not set'); ?></strong></div>
          <div><span>Entered By</span><strong><?php echo esc_html($entered_by ?: 'Unassigned'); ?></strong></div>
        </div>

        <?php if (rumble_popup_is_master($order)): rumble_popup_render_sections($order); else: ?>
	        <div class="rumble-detail-card">
	          <h3>Items</h3>
	          <div class="rumble-detail-items rumble-detail-items-grid">
            <div class="rumble-detail-items-row rumble-detail-items-head" style="grid-template-columns:<?php echo esc_attr($detail_grid_columns); ?>">
		              <span>Vendor</span>
		              <span>Item Code</span>
		              <span>Description</span>
		              <span>Design</span>
		              <span>Color</span>
	              <?php foreach ($detail_size_keys as $detail_size_key => $detail_size_label): if (!empty($detail_visible_sizes[$detail_size_key])): ?>
	                <span><?php echo esc_html($detail_size_label); ?></span>
	              <?php endif; endforeach; ?>
	              <span>Decor Method</span>
	              <span>Price Each</span>
	              <span>Sales Tax</span>
	              <span>Total</span>
	            </div>
		            <?php foreach ($items as $item): ?>
                      <?php if (rumble_is_separator($item)): ?>
                        <div class="rumble-detail-items-row rumble-separator-heading"><strong><?php echo esc_html($item['name']); ?></strong></div>
                        <?php continue; endif; ?>
                      <div class="rumble-detail-items-row" style="grid-template-columns:<?php echo esc_attr($detail_grid_columns); ?>">
		                <span><?php echo esc_html($item['vendor'] ?: '-'); ?></span>
		                <span><?php echo esc_html($item['item_code'] ?: '-'); ?></span>
		                <span><?php echo nl2br(esc_html($item['name'])); ?></span>
		                <span><?php echo rumble_render_art_links($item['art_links'] ?? []); ?></span>
		                <span class="rumble-detail-color-cell"><?php echo esc_html($item['color'] ?: '-'); ?></span>
	                <?php foreach ($detail_size_keys as $detail_size_key => $detail_size_label): if (!empty($detail_visible_sizes[$detail_size_key])): ?>
	                  <span><?php echo esc_html($item[$detail_size_key] ?: '-'); ?></span>
	                <?php endif; endforeach; ?>
	                <span><?php echo nl2br(esc_html(preg_replace('/\s*,\s*/', "\n", $item['method'] ?: '-'))); ?></span>
	                <span><?php echo esc_html(rumble_job_detail_plain_text_price($item['price_each'] ?? '')); ?></span>
	                <span><?php echo esc_html($item['sales_tax'] ?: 'N'); ?></span>
	                <span><?php echo wp_kses_post($item['total']); ?></span>
	              </div>
	            <?php endforeach; ?>
	            <?php if (!$items): ?>
	              <span class="rumble-detail-items-empty">No items entered yet.</span>
	            <?php else: ?>
              <div class="rumble-detail-items-summary-row is-subtotal" style="grid-template-columns:<?php echo esc_attr($detail_grid_columns); ?>">
	                <span></span>
		                <span></span>
		                <span>Sub Total: <?php echo wp_kses_post(wc_price($subtotal_minus_tax, ['currency' => $order->get_currency()])); ?></span>
		              </div>
	              <?php if ($sales_tax_total > 0): ?>
                <div class="rumble-detail-items-summary-row is-subtotal" style="grid-template-columns:<?php echo esc_attr($detail_grid_columns); ?>">
	                  <span></span>
		                  <span></span>
		                  <span>Tax: <?php echo wp_kses_post(wc_price($sales_tax_total, ['currency' => $order->get_currency()])); ?></span>
		                </div>
	              <?php endif; ?>
	              <?php if ($shipping_total > 0): ?>
                <div class="rumble-detail-items-summary-row is-subtotal" style="grid-template-columns:<?php echo esc_attr($detail_grid_columns); ?>">
	                  <span></span>
		                  <span></span>
		                  <span>Shipping: <?php echo wp_kses_post(wc_price($shipping_total, ['currency' => $order->get_currency()])); ?></span>
		                </div>
	              <?php endif; ?>
              <div class="rumble-detail-items-summary-row is-total" style="grid-template-columns:<?php echo esc_attr($detail_grid_columns); ?>">
	                <span></span>
		                <span>Total Pieces: <?php echo esc_html((string) $total_garments); ?></span>
		                <span>Total: <?php echo wp_kses_post($order->get_formatted_order_total()); ?></span>
		              </div>
	            <?php endif; ?>
	          </div>
	        </div>

        <?php endif; ?>
        <?php if (function_exists('rumble_shipping_render_remaining')) rumble_shipping_render_remaining($order); ?>
        <div class="rumble-detail-card">
          <h3>Notes</h3>
          <form class="rumble-note-form" data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>">
            <textarea name="note" rows="3" placeholder="Add a note"></textarea>
            <div>
              <select name="note_type" aria-label="Note type">
                <option value="private" selected>Private note</option>
                <option value="customer">Customer note</option>
              </select>
              <button type="submit">Add Note</button>
            </div>
          </form>
          <div class="rumble-note-list" data-rumble-note-list>
            <?php if ($intake_notes): ?>
              <article class="rumble-note is-customer">
                <header><strong>Order Notes</strong><span>From new order form</span></header>
                <p><?php echo nl2br(esc_html($intake_notes)); ?></p>
              </article>
            <?php endif; ?>
            <?php foreach ($notes as $note): ?>
              <?php rumble_render_order_note($note); ?>
            <?php endforeach; ?>
            <?php if (!$notes && !$intake_notes): ?>
              <p class="rumble-note-empty">No notes yet.</p>
            <?php endif; ?>
          </div>
          <?php if ($delivery_notes): ?><p><strong>Delivery:</strong> <?php echo esc_html($delivery_notes); ?></p><?php endif; ?>
          <?php if ($deadline_reason): ?><p><strong>Deadline:</strong> <?php echo esc_html($deadline_reason); ?></p><?php endif; ?>
        </div>
      </div>

      <div class="rumble-detail-side-stack">
        <aside class="rumble-detail-side">
          <h3>Customer</h3>
          <dl>
            <dt>Company</dt><dd><?php echo esc_html($customer_company ?: '-'); ?></dd>
            <dt>Job Name</dt><dd><?php echo esc_html($job_name ?: '-'); ?></dd>
            <dt>First Name</dt><dd><?php echo esc_html($customer_first ?: '-'); ?></dd>
            <dt>Last Name</dt><dd><?php echo esc_html($customer_last ?: '-'); ?></dd>
            <dt>Phone</dt><dd><?php echo rumble_customer_phone_html($order->get_billing_phone()); ?></dd>
            <dt>Opted to receive text updates</dt><dd><?php echo rumble_order_has_sms_consent($order) ? 'Yes' : 'No'; ?></dd>
            <dt>Email</dt><dd><?php echo esc_html(rumble_order_email_recipients($order) ?: '-'); ?></dd>
            <dt>Billing</dt><dd><?php echo esc_html(rumble_order_address_one_line($order, 'billing') ?: '-'); ?></dd>
            <dt>Shipping</dt><dd><?php echo esc_html(rumble_order_address_one_line($order, 'shipping') ?: '-'); ?></dd>
            <dt>Total</dt><dd><?php echo wp_kses_post($order->get_formatted_order_total()); ?></dd>
          </dl>
          <?php rumble_render_customer_colors_link(['company' => $order->get_billing_company(), 'email' => $order->get_billing_email()], $order->get_id()); ?>
        </aside>

        <aside class="rumble-detail-side rumble-timeline-card">
          <h3>Timeline</h3>
	          <form class="rumble-timeline-form" data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>">
	            <label>Order Date<input type="date" name="order_date" value="<?php echo esc_attr($order_date); ?>" readonly></label>
	            <label>Production Date<input type="date" name="production_date" value="<?php echo esc_attr($production_date); ?>" <?php echo $is_completed_order ? 'readonly' : ''; ?>></label>
	            <label>In Hands Date<input type="date" name="needed_by" value="<?php echo esc_attr($needed_by); ?>" <?php echo $is_completed_order ? 'readonly' : ''; ?>></label>
	            <label>Event Date<input type="date" name="event_date" value="<?php echo esc_attr($event_date); ?>" <?php echo $is_completed_order ? 'readonly' : ''; ?>></label>
	          </form>
        </aside>

        <aside class="rumble-detail-side rumble-todo-card">
          <h3>To Do</h3>
          <?php if ($selected_todo_task): ?>
            <dl class="rumble-todo-readonly">
              <dt>Employee</dt><dd><?php echo esc_html($selected_todo_task['employee']); ?></dd>
              <dt>Task</dt><dd><?php echo esc_html($selected_todo_task['task']); ?></dd>
              <?php if (!empty($selected_todo_task['notes'])): ?>
                <dt>Notes</dt><dd><?php echo nl2br(esc_html($selected_todo_task['notes'])); ?></dd>
              <?php endif; ?>
            </dl>
            <form class="rumble-todo-complete-form" data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>" data-rumble-task-id="<?php echo esc_attr($selected_todo_task['id']); ?>">
              <button type="submit">Complete Task</button>
            </form>
          <?php else: ?>
            <form class="rumble-todo-form" data-rumble-order-id="<?php echo esc_attr((string) $order->get_id()); ?>">
              <?php rumble_render_employee_select('employee', 'Employee', ''); ?>
              <label>Task
                <select name="task" required>
                  <option value="">Select task</option>
                  <?php foreach (rumble_todo_task_options() as $task_option): ?>
                    <option value="<?php echo esc_attr($task_option); ?>"><?php echo esc_html($task_option); ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Notes
                <textarea name="notes" rows="4"></textarea>
              </label>
              <button type="submit">Save Task</button>
            </form>
          <?php endif; ?>
        </aside>
      </div>
    </div>
  </section>
  <?php
}

function rumble_render_quote_details_screen($quote_id){
  $post = get_post($quote_id);
  if (!$post || $post->post_type !== 'rumble_quote') {
    ?>
    <section class="rumble-panel rumble-job-detail-screen">
      <div class="rumble-section-head">
        <div>
          <p class="rumble-eyebrow">Order details</p>
          <h2>Quote not found</h2>
        </div>
      </div>
    </section>
    <?php
    return;
  }
  ?>
  <section class="rumble-panel rumble-job-detail-screen">
    <div class="rumble-section-head">
      <div>
        <p class="rumble-eyebrow">Quote #<?php echo esc_html((string) $quote_id); ?></p>
        <h2><?php echo esc_html(get_the_title($post)); ?></h2>
      </div>
    </div>
    <p class="rumble-detail-empty">Quote detail view is next. This quote is still inside Rumble.</p>
  </section>
  <?php
}

function rumble_job_detail_items($order, $payload){
  $order_items = rumble_job_detail_order_items($order);
  $items = [];
  if (!empty($payload['items']) && is_array($payload['items'])) {
    foreach ($payload['items'] as $raw) {
      if (!is_array($raw)) continue;
      $fallback = $order_items[count($items)] ?? [];
      if (rumble_is_separator($raw)) {
        $items[] = array_merge(rumble_separator_payload($raw), ['name' => rumble_clean($raw['description'] ?? ''), 'art_links' => []]);
        continue;
      }
      $qty = absint($raw['qty'] ?? 0);
      $price_each_raw = rumble_clean($raw['price_each'] ?? '');
      $total = rumble_clean($raw['total'] ?? '');
      $price_each = rumble_job_detail_money($price_each_raw);
      $billable_qty = rumble_job_detail_billable_qty($raw, $price_each);
      if (($price_each < 0 || $total === '' || rumble_job_detail_money($total) <= 0) && $billable_qty > 0 && $price_each != 0) {
        $subtotal = $billable_qty * $price_each;
        $tax_total = 0;
        if (rumble_job_detail_tax_enabled($raw['sales_tax'] ?? '') && class_exists('WC_Tax')) {
          $tax_total = array_sum(WC_Tax::calc_tax($subtotal, rumble_wc_base_tax_rates(), false));
        }
        $total = wc_format_decimal($subtotal + $tax_total, wc_get_price_decimals());
      }
      $description = rumble_clean($raw['description'] ?? '');
      $vendor = rumble_clean($raw['vendor'] ?? '');
      $vendor_code = rumble_clean($raw['vendor_code'] ?? '');
      $item_code = rumble_clean($raw['item_code'] ?? '');
      if ($vendor_code !== '' && preg_match('/^([^()]+)\(([^)]+)\)/', $vendor_code, $vendor_match)) {
        $vendor = trim($vendor_match[1]);
        $vendor_code = $vendor;
        $item_code = trim($vendor_match[2]);
      }
      $vendor_display = rumble_job_detail_vendor_display_code($vendor, $vendor_code);
      $vendor_item = $vendor_code && $item_code ? sprintf('%s(%s)', $vendor_code, $item_code) : ($item_code ?: $vendor_code);
      if (!$qty && !$description && !$vendor_item) continue;
      $items[] = [
        'qty' => $qty ?: absint($fallback['qty'] ?? 0),
	        'name' => $description ?: ($fallback['name'] ?? $vendor_item),
	        'vendor' => $vendor_display ?: ($fallback['vendor'] ?? $vendor_code ?: $vendor),
	        'vendor_code' => $vendor_code ?: ($fallback['vendor_code'] ?? ''),
	        'item_code' => $item_code ?: ($fallback['item_code'] ?? ''),
	        'color' => rumble_clean($raw['color'] ?? '') ?: ($fallback['color'] ?? ''),
        'xs' => absint($raw['xs'] ?? 0) ?: absint($fallback['xs'] ?? 0),
        's' => absint($raw['s'] ?? 0) ?: absint($fallback['s'] ?? 0),
        'm' => absint($raw['m'] ?? 0) ?: absint($fallback['m'] ?? 0),
        'l' => absint($raw['l'] ?? 0) ?: absint($fallback['l'] ?? 0),
        'xl' => absint($raw['xl'] ?? 0) ?: absint($fallback['xl'] ?? 0),
        'other' => absint($raw['other'] ?? 0) ?: absint($fallback['other'] ?? 0),
        'method' => rumble_clean($raw['decor_method'] ?? ''),
        'price_each' => rumble_job_detail_plain_text_price($price_each_raw),
        'sales_tax' => rumble_job_detail_tax_enabled($raw['sales_tax'] ?? '') ? 'Y' : 'N',
        'total' => $total,
        'art_links' => ($links = rumble_job_detail_art_links($raw['art_links'] ?? '')) ? $links : ($fallback['art_links'] ?? []),
      ];
    }
    return $items ?: $order_items;
  }

  return $order_items;
}

function rumble_job_detail_order_items($order){
  $items = [];
  foreach ($order->get_items() as $item) {
    if (rumble_is_separator($item)) { $items[] = ['row_type' => 'separator', 'name' => $item->get_name(), 'qty' => 0, 'art_links' => []]; continue; }
    $sizes = rumble_parse_item_sizes((string) $item->get_meta('Sizes'));
    if ($item instanceof WC_Order_Item_Product) {
      $sizes = rumble_order_item_size_breakdown($item);
    }
    $sales_tax = (float) $item->get_total_tax() > 0 || (string) $item->get_meta('Sales Tax') !== '' ? 'Y' : 'N';
    $qty = max(1, absint($item->get_quantity()));
    $price_each = (string) $item->get_meta('Price Each');
    if ($price_each === '') $price_each = wc_price((float) $item->get_total() / $qty);
    $vendor = (string) $item->get_meta('Vendor') ?: ((string) $item->get_meta('vendor') ?: ((string) $item->get_meta('vendor_id') ?: (string) $item->get_meta('vendor_code')));
    $vendor_code = (string) $item->get_meta('Vendor Code') ?: (string) $item->get_meta('vendor_code');
    if ($item instanceof WC_Order_Item_Product && class_exists('Eject_Service')) {
      $product = $item->get_product();
      $resolved_vendor_code = Eject_Service::vendor_code_from_item($item, $product);
      if ($resolved_vendor_code !== '') $vendor_code = $resolved_vendor_code;
      $resolved_vendor = Eject_Service::vendor_from_item($item, $product);
      if ($resolved_vendor !== '') $vendor = $resolved_vendor;
    }
    $item_code = (string) $item->get_meta('Item Code') ?: ((string) $item->get_meta('vendor_item') ?: (string) $item->get_meta('vendor_item_code'));
    if ($vendor_code !== '' && preg_match('/^([^()]+)\(([^)]+)\)/', $vendor_code, $vendor_match)) {
      $vendor = trim($vendor_match[1]);
      $vendor_code = $vendor;
      $item_code = trim($vendor_match[2]);
    }
    $vendor_display = rumble_job_detail_vendor_display_code($vendor, $vendor_code);
    $decor_method = '';
    foreach (['Decor Method', 'Decoration Method', 'Production', 'Print Location'] as $decor_key) {
      $decor_method = trim((string) $item->get_meta($decor_key));
      if ($decor_method !== '') break;
    }
    $art_links = [];
    if ($item instanceof WC_Order_Item_Product && function_exists('rumble_order_item_art_links')) {
      $art_links = rumble_order_item_art_links($item);
    }
    if (empty($art_links)) {
      foreach (['_rumble_art_links', 'Art Links', 'art_links', 'Art Upload'] as $art_key) {
        $art_links = rumble_job_detail_art_links((string) $item->get_meta($art_key));
        if (!empty($art_links)) break;
      }
    }
    if (empty($art_links)) {
      $art_links = rumble_job_detail_image_link_fallback($item);
    }
    $items[] = [
	      'qty' => $item->get_quantity(),
	      'name' => rumble_order_item_display_name($item, $sizes),
	      'vendor' => $vendor_display ?: $vendor_code ?: $vendor,
	      'vendor_code' => $vendor_code,
	      'item_code' => $item_code,
	      'color' => (string) $item->get_meta('Color'),
      'xs' => $sizes['xs'],
      's' => $sizes['s'],
      'm' => $sizes['m'],
      'l' => $sizes['l'],
      'xl' => $sizes['xl'],
      'other' => $sizes['other'],
      'method' => $decor_method,
      'price_each' => rumble_job_detail_plain_text_price($price_each),
      'sales_tax' => $sales_tax,
      'total' => wc_price($item->get_total() + $item->get_total_tax()),
      'art_links' => $art_links,
    ];
  }
  return $items;
}

function rumble_job_detail_vendor_display_code($vendor, $vendor_code = ''): string {
  $vendor = trim((string) $vendor);
  $vendor_code = trim((string) $vendor_code);

  if ($vendor_code !== '' && preg_match('/^([^()]+)\(([^)]+)\)/', $vendor_code, $matches)) {
    $vendor_code = trim((string) $matches[1]);
  }

  if ($vendor_code !== '' && preg_match('/^[A-Za-z0-9._-]{1,12}$/', $vendor_code)) {
    return $vendor_code;
  }

  $lookup = $vendor !== '' ? $vendor : $vendor_code;
  $mapped = rumble_job_detail_vendor_code_from_bumblebee($lookup);
  if ($mapped !== '') return $mapped;

  if ($vendor_code !== '') {
    $mapped = rumble_job_detail_vendor_code_from_bumblebee($vendor_code);
    if ($mapped !== '') return $mapped;
  }

  return $vendor_code !== '' ? $vendor_code : $vendor;
}

function rumble_job_detail_vendor_code_from_bumblebee($lookup): string {
  static $vendor_map = null;

  $lookup = strtolower(trim(html_entity_decode((string) $lookup, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
  if ($lookup === '') return '';

  if ($vendor_map === null) {
    $vendor_map = [];
    if (function_exists('bumblebee_hub_get_vendors')) {
      $vendors = bumblebee_hub_get_vendors();
      if (is_array($vendors)) {
        foreach ($vendors as $vendor) {
          $name = strtolower(trim(html_entity_decode((string) ($vendor['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
          $code = trim(html_entity_decode((string) ($vendor['code'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
          if ($name !== '' && $code !== '') $vendor_map[$name] = $code;
          if ($code !== '') $vendor_map[strtolower($code)] = $code;
        }
      }
    }
  }

  return $vendor_map[$lookup] ?? '';
}

function rumble_job_detail_job_name(WC_Order $order, array $payload = []): string {
  $job_name = rumble_clean($order->get_meta('_rumble_job_name') ?: ($payload['job_name'] ?? ''));
  if ($job_name !== '') return $job_name;

  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;

    foreach (['Company Name', 'Site Title', 'Store Name'] as $key) {
      $value = rumble_clean((string) $item->get_meta($key));
      if ($value !== '') return $value;
    }
  }

  if (function_exists('rumble_wc_bridge_affiliate_job_name')) {
    $job_name = rumble_clean(rumble_wc_bridge_affiliate_job_name($order));
    if ($job_name !== '') return $job_name;
  }

  return '';
}

function rumble_job_detail_image_link_fallback($item){
  if (!$item instanceof WC_Order_Item_Product) return [];

  foreach (['product_image_full', 'Variation Image URL', 'Product Image URL', 'Product Image'] as $image_key) {
    $url = esc_url_raw(trim((string) $item->get_meta($image_key)));
    if ($url === '') continue;

    return [[
      'url' => $url,
      'drive_id' => '',
      'type' => 'file',
    ]];
  }

  return [];
}

function rumble_job_detail_money($value){
  return (float) preg_replace('/[^0-9.\-]/', '', (string) $value);
}

function rumble_job_detail_plain_text_price($value){
  $value = html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES, 'UTF-8');
  $value = trim(preg_replace('/\s+/', ' ', $value));
  return $value !== '' ? $value : '-';
}

function rumble_job_detail_sales_tax_total(WC_Order $order, array $payload){
  $payload_tax = rumble_job_detail_money($payload['tax'] ?? 0);
  if ($payload_tax > 0) return $payload_tax;

  $order_tax = (float) $order->get_total_tax();
  if ($order_tax > 0) return $order_tax;

  $payload_items_tax = rumble_job_detail_payload_items_tax_total($payload['items'] ?? []);
  if ($payload_items_tax > 0) return $payload_items_tax;

  $item_tax = 0;
  foreach ($order->get_items() as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    $item_tax += (float) $item->get_total_tax();
    $item_tax += rumble_job_detail_money($item->get_meta('Sales Tax', true));
  }
  return $item_tax;
}

function rumble_job_detail_payload_items_tax_total($raw_items){
  if (!is_array($raw_items)) return 0;
  $tax_total = 0;

  foreach ($raw_items as $raw) {
    if (!is_array($raw) || rumble_is_separator($raw) || !rumble_job_detail_tax_enabled($raw['sales_tax'] ?? '')) continue;

    $price = rumble_job_detail_money($raw['price_each'] ?? 0);
    $qty = rumble_job_detail_billable_qty($raw, $price);
    $subtotal = $price * $qty;
    $line_total = rumble_job_detail_money($raw['total'] ?? 0);

    if ($line_total > $subtotal) {
      $tax_total += $line_total - $subtotal;
    } elseif ($subtotal != 0 && class_exists('WC_Tax')) {
      $tax_total += array_sum(WC_Tax::calc_tax($subtotal, rumble_wc_base_tax_rates(), false));
    }
  }

  return $tax_total;
}

function rumble_job_detail_tax_enabled($value){
  return in_array(strtolower(trim((string) $value)), ['1', 'yes', 'true', 'on', 'y'], true);
}

function rumble_job_detail_billable_qty($raw, $price = 0){
  if (rumble_is_separator($raw)) return 0;
  if (!is_array($raw)) return 0;
  $qty = absint($raw['qty'] ?? 0);
  if ($qty > 0) return $qty;
  return $price != 0 ? 1 : 0;
}

function rumble_job_detail_art_links($raw_links){
  if (function_exists('rumble_new_order_art_links')) {
    $links = rumble_new_order_art_links($raw_links);
    if (!empty($links)) return $links;
  }

  if (is_string($raw_links)) {
    $decoded = json_decode(stripslashes($raw_links), true);
    $raw_links = is_array($decoded) ? $decoded : preg_split('/[\r\n,]+/', $raw_links);
  }
  if (!is_array($raw_links)) return [];

  $links = [];
  foreach ($raw_links as $raw_link) {
    $url = is_array($raw_link) ? ($raw_link['url'] ?? '') : $raw_link;
    $url = esc_url_raw(trim((string) $url));
    if ($url === '') continue;

    $links[$url] = [
      'url' => $url,
      'drive_id' => is_array($raw_link) ? sanitize_text_field((string) ($raw_link['drive_id'] ?? '')) : '',
      'type' => is_array($raw_link) ? sanitize_key((string) ($raw_link['type'] ?? 'file')) : 'file',
    ];
  }
  return array_values($links);
}

function rumble_render_art_links($links){
  if (!is_array($links) || empty($links)) return esc_html('-');
  $html = [];
  $index = 1;
  foreach ($links as $link) {
    if (!is_array($link) || empty($link['url'])) continue;
    $drive_id = sanitize_text_field((string) ($link['drive_id'] ?? ''));
    $thumbnail = $drive_id !== '' && ($link['type'] ?? 'file') !== 'folder'
      ? 'https://drive.google.com/thumbnail?id=' . rawurlencode($drive_id) . '&sz=w120'
      : rumble_art_link_thumbnail_url((string) ($link['url'] ?? ''));
    $label = 'Open design ' . $index;
    $html[] = sprintf(
      '<a class="rumble-art-link%s" href="%s" target="_blank" rel="noopener" aria-label="%s">%s</a>',
      $thumbnail !== '' ? ' has-thumbnail' : '',
      esc_url($link['url']),
      esc_attr($label),
      $thumbnail !== ''
        ? '<img src="' . esc_url($thumbnail) . '" alt="">'
        : '<span>' . esc_html((string) $index) . '</span>'
    );
    $index++;
  }
  return $html ? implode(' ', $html) : esc_html('-');
}

function rumble_art_link_thumbnail_url(string $url): string {
  $url = esc_url_raw(trim($url));
  if ($url === '') return '';
  $path = strtolower((string) wp_parse_url($url, PHP_URL_PATH));
  return preg_match('/\.(png|jpe?g|gif|webp|svg)$/', $path) ? $url : '';
}

function rumble_parse_item_sizes($sizes){
  $parsed = ['xs' => 0, 's' => 0, 'm' => 0, 'l' => 0, 'xl' => 0, 'other' => 0];
  foreach (explode(',', $sizes) as $part) {
    if (!preg_match('/^\s*(XS|S|M|L|XL|Other)\s*:\s*(\d+)/i', $part, $match)) continue;
    $key = strtolower($match[1]);
    $parsed[$key] = absint($match[2]);
  }
  return $parsed;
}

function rumble_order_notes($order_id){
  if (!function_exists('wc_get_order_notes')) return [];
  return wc_get_order_notes([
    'order_id' => $order_id,
    'orderby' => 'date_created',
    'order' => 'DESC',
  ]);
}

function rumble_render_order_note($note){
  $is_customer = !empty($note->customer_note);
  $entered_by = !$is_customer && !empty($note->id) ? rumble_clean(get_comment_meta((int) $note->id, 'rumble_entered_by', true)) : '';
  if (!$is_customer && $entered_by === '' && !empty($note->added_by) && $note->added_by !== 'system') {
    $added_by_parts = preg_split('/\s+/', rumble_clean((string) $note->added_by));
    $entered_by = $added_by_parts ? (string) $added_by_parts[0] : '';
  }
  $type = $is_customer ? 'Customer note' : 'Private note';
  if (!$is_customer && $entered_by !== '') {
    $type .= ' - Entered by '.$entered_by;
  }
  $date = $note->date_created ? $note->date_created->date_i18n('M j, Y g:i a') : '';
  $content = esc_html(wp_strip_all_tags((string) $note->content));
  $content = make_clickable($content);
  $content = nl2br($content);
  $allowed = [
    'a' => [
      'href' => true,
      'title' => true,
      'rel' => true,
      'target' => true,
    ],
    'br' => [],
  ];
  ?>
  <article class="rumble-note <?php echo $is_customer ? 'is-customer' : 'is-private'; ?>">
    <header>
      <strong><?php echo esc_html($type); ?></strong>
      <span><?php echo esc_html($date); ?></span>
    </header>
    <p><?php echo wp_kses($content, $allowed); ?></p>
  </article>
  <?php
}

function rumble_order_address_one_line($order, $type){
  $parts = $type === 'shipping'
    ? [$order->get_shipping_address_1(), $order->get_shipping_city(), $order->get_shipping_state(), $order->get_shipping_postcode()]
    : [$order->get_billing_address_1(), $order->get_billing_city(), $order->get_billing_state(), $order->get_billing_postcode()];
  return implode(', ', array_filter(array_map('rumble_clean', $parts)));
}
