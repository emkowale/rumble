<?php
if (!defined('ABSPATH')) exit;

add_action('admin_post_rumble_generate_workorders_pdf', 'rumble_handle_generate_workorders_pdf');
add_action('admin_post_rumble_generate_packing_slips_pdf', 'rumble_handle_generate_packing_slips_pdf');
add_action('admin_post_rumble_reprint_workorder_pdf', 'rumble_handle_reprint_workorder_pdf');
add_action('admin_post_rumble_blank_workorder_pdf', 'rumble_handle_blank_workorder_pdf');

function rumble_workorders_log(string $message, array $context = []): void {
  $suffix = $context ? ' '.wp_json_encode($context) : '';
  $line = '[Rumble workorders] '.$message.$suffix;
  error_log($line);
  $path = WP_CONTENT_DIR.'/debug.log';
  @file_put_contents($path, $line.PHP_EOL, FILE_APPEND | LOCK_EX);
}

function rumble_workorders_can_print(){
  return is_user_logged_in() && rumble_current_user_can_access();
}

function rumble_workorders_check_request(){
  if (!rumble_workorders_can_print()) wp_die('Permission denied.');
  $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field((string) $_POST['_wpnonce']) : '';
  if (!wp_verify_nonce($nonce, 'rumble_workorders')) wp_die('Bad nonce.');
}

function rumble_workorders_load_pdf(){
  $cache = trailingslashit(wp_normalize_path(WP_CONTENT_DIR.'/uploads/rumble-tcpdf-cache'));
  if (!file_exists($cache)) {
    wp_mkdir_p($cache);
  }
  if (!defined('K_PATH_CACHE')) {
    define('K_PATH_CACHE', $cache);
  }
  if (!defined('K_CURLOPTS')) {
    define('K_CURLOPTS', []);
  }
  if (class_exists('TCPDF')) return true;
  $path = RUMBLE_PATH.'includes/lib/tcpdf.php';
  if (file_exists($path)) {
    require_once $path;
  }
  return class_exists('TCPDF');
}

function rumble_handle_generate_workorders_pdf(){
  rumble_workorders_check_request();
  rumble_workorders_defer_printed_marks();
  if (!function_exists('wc_get_orders')) wp_die('WooCommerce required.');

  $order_numbers = rumble_workorders_parse_order_numbers($_POST['order_numbers'] ?? '');
  $statuses = rumble_workorders_statuses($_POST['statuses'] ?? 'on-order');
  $campaign = sanitize_title((string) ($_POST['campaign'] ?? ''));
  $include_printed = !empty($_POST['include_printed']);
  $combine_popup = !empty($_POST['combine_popup']);
  $combine_order_numbers = !empty($_POST['combine_order_numbers']);
  $production_batch = !empty($_POST['production_batch']);

  if ($production_batch) {
    $orders = rumble_workorders_find_new_production_orders();
  } elseif ($order_numbers) {
    $orders = rumble_workorders_find_orders_by_numbers($order_numbers);
    if (!$orders) wp_die('No matching order numbers found.');
    $missing = rumble_workorders_missing_order_numbers($order_numbers, $orders);
    if ($missing) wp_die('Order number(s) not found: '.esc_html(implode(', ', $missing)));
  } else {
    $orders = rumble_workorders_find_orders($statuses, $include_printed);
  }
  if (!$production_batch && !$order_numbers && $campaign !== '') {
    $orders = array_values(array_filter($orders, function($order) use ($campaign){
      return rumble_workorders_order_matches_campaign($order, $campaign);
    }));
  }
  if (!$orders) wp_die('No matching work orders found.');

  $jobs = [];
  if ($order_numbers) {
    if ($combine_order_numbers) {
      try {
        $jobs[] = rumble_workorders_batch_job($campaign ?: 'listed-orders', $orders);
      } catch (Throwable $e) {
        rumble_workorders_log('Failed to build combined work order job.', ['order_numbers' => $order_numbers, 'error' => $e->getMessage()]);
        wp_die('Could not build the requested work order PDF.');
      }
    } else {
      foreach ($orders as $order) {
        try {
          $jobs[] = rumble_workorders_single_job($order);
        } catch (Throwable $e) {
          rumble_workorders_log('Failed to build single work order job.', ['order_id' => $order instanceof WC_Order ? $order->get_id() : 0, 'order_number' => $order instanceof WC_Order ? $order->get_order_number() : '', 'error' => $e->getMessage()]);
          if ($order instanceof WC_Order) {
            $jobs[] = rumble_workorders_fallback_job($order, $e->getMessage());
          }
        }
      }
    }
  } elseif ($combine_popup) {
    if ($campaign !== '') {
      try {
        $jobs[] = rumble_workorders_batch_job($campaign, $orders);
      } catch (Throwable $e) {
        rumble_workorders_log('Failed to build campaign batch work order.', ['campaign' => $campaign, 'error' => $e->getMessage()]);
        wp_die('Could not build the requested work order PDF.');
      }
    } else {
      try {
        $jobs = rumble_workorders_auto_jobs($orders);
      } catch (Throwable $e) {
        rumble_workorders_log('Failed to build popup work order jobs.', ['error' => $e->getMessage()]);
        wp_die('Could not build the requested work order PDF.');
      }
    }
  } else {
    foreach ($orders as $order) {
      try {
        $jobs[] = rumble_workorders_single_job($order);
      } catch (Throwable $e) {
        rumble_workorders_log('Failed to build single work order job.', ['order_id' => $order instanceof WC_Order ? $order->get_id() : 0, 'order_number' => $order instanceof WC_Order ? $order->get_order_number() : '', 'error' => $e->getMessage()]);
        if ($order instanceof WC_Order) {
          $jobs[] = rumble_workorders_fallback_job($order, $e->getMessage());
        }
      }
    }
  }

  $jobs = array_values(array_filter($jobs, 'is_array'));
  if (!$jobs) wp_die('No printable work order jobs could be generated.');

  rumble_workorders_mark_printed($orders, $campaign);
  rumble_workorders_output_pdf(
    $jobs,
    $order_numbers ? "rumble-listed-work-orders" : "rumble-work-orders",
    $production_batch || (!empty($_POST["order_numbers_pdf"]) && count($orders) === 1 && count($jobs) === 1)
  );
}

function rumble_handle_reprint_workorder_pdf(){
  rumble_workorders_check_request();
  rumble_workorders_defer_printed_marks();
  if (!function_exists('wc_get_order')) wp_die('WooCommerce required.');
  $lookup = trim((string) ($_POST['lookup'] ?? ''));
  if ($lookup === '') wp_die('Order number or campaign slug is required.');

  if (!empty($_POST['campaign'])) {
    $campaign = sanitize_title($lookup);
    $orders = rumble_workorders_find_orders(['processing', 'completed', 'waiting-payment', 'on-hold', 'on-order'], true);
    $orders = array_values(array_filter($orders, function($order) use ($campaign){
      return rumble_workorders_order_matches_campaign($order, $campaign);
    }));
    if (!$orders) wp_die('No matching campaign orders found.');
    rumble_workorders_mark_printed($orders, $campaign);
    rumble_workorders_output_pdf([rumble_workorders_batch_job($campaign, $orders)], 'work-order-'.$campaign);
  }

  $order = wc_get_order(absint($lookup));
  if (!$order) wp_die('Order not found.');
  rumble_workorders_mark_printed([$order]);
  rumble_workorders_output_pdf([rumble_workorders_single_job($order)], 'work-order-'.$order->get_order_number());
}

function rumble_handle_generate_packing_slips_pdf(){
  rumble_workorders_check_request();
  if (!function_exists('wc_get_orders')) wp_die('WooCommerce required.');

  $order_numbers = rumble_workorders_parse_order_numbers($_POST['order_numbers'] ?? '');
  if (!$order_numbers) wp_die('Order numbers are required.');

  $orders = rumble_workorders_find_orders_by_numbers($order_numbers);
  if (!$orders) wp_die('No matching order numbers found.');
  $missing = rumble_workorders_missing_order_numbers($order_numbers, $orders);
  if ($missing) wp_die('Order number(s) not found: '.esc_html(implode(', ', $missing)));

  $master = null;
  $master_id = absint($_POST['master_id'] ?? 0);
  if ($master_id) {
    $master = wc_get_order($master_id);
    if (!rumble_popup_is_master($master)) wp_die('Invalid combined order.', '', ['response'=>400]);
    $source_ids = rumble_wc_bridge_popup_master_source_order_ids($master);
    foreach ($orders as $order) {
      if (!in_array($order->get_id(), $source_ids, true)) wp_die('Invalid customer order.', '', ['response'=>400]);
    }
  }
  rumble_workorders_output_packing_slips_pdf($orders, 'rumble-packing-slips', $master);
}

function rumble_handle_blank_workorder_pdf(){
  rumble_workorders_check_request();
  rumble_workorders_output_blank_order_form_pdf('blank-order-form');
}

function rumble_workorders_statuses($raw){
  $statuses = array_values(array_filter(array_map('sanitize_key', preg_split('/[\s,]+/', (string) $raw))));
  return $statuses ?: ['on-order'];
}

function rumble_workorders_parse_order_numbers($raw){
  $numbers = preg_split('/[\s,;]+/', (string) $raw);
  $numbers = array_map(function($number){
    return trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '', (string) $number));
  }, is_array($numbers) ? $numbers : []);
  return array_values(array_unique(array_filter($numbers)));
}

function rumble_workorders_find_orders_by_numbers(array $numbers){
  $ordered = [];
  foreach ($numbers as $number) {
    if (!ctype_digit((string) $number)) continue;
    $order = wc_get_order((int) $number);
    if (!$order instanceof WC_Order) continue;
    $needle = strtolower((string) $number);
    if (strtolower((string) $order->get_id()) !== $needle && strtolower((string) $order->get_order_number()) !== $needle) continue;
    $ordered[] = $order;
  }
  return $ordered;
}

function rumble_workorders_missing_order_numbers(array $numbers, array $orders){
  $found = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    $found[strtolower((string) $order->get_id())] = true;
    $found[strtolower((string) $order->get_order_number())] = true;
  }
  $missing = [];
  foreach ($numbers as $number) {
    if (!isset($found[strtolower((string) $number)])) $missing[] = $number;
  }
  return $missing;
}

function rumble_workorders_find_orders(array $statuses, bool $include_printed){
  $orders = wc_get_orders([
    'limit' => -1,
    'status' => $statuses,
    'orderby' => 'date',
    'order' => 'ASC',
  ]);
  if ($include_printed) return $orders;
  return array_values(array_filter($orders, function($order){
    return $order instanceof WC_Order
      && !get_post_meta($order->get_id(), 'traxs_workorder_printed', true)
      && !rumble_workorders_has_printed_note($order);
  }));
}

function rumble_workorders_find_new_production_orders(): array {
  $orders = rumble_workorders_find_orders(['on-hold', 'on-order', 'processing'], false);
  return array_values(array_filter($orders, 'rumble_workorders_is_new_production_order'));
}

function rumble_workorders_is_new_production_order($order): bool {
  if (!$order instanceof WC_Order) return false;

  $status = preg_replace('/^wc-/', '', sanitize_key((string) $order->get_status()));
  if (in_array($status, ['draft', 'checkout-draft', 'rumble-draft', 'art-approval', 'quote', 'ecom'], true)) return false;
  if (!in_array($status, ['on-hold', 'on-order', 'processing'], true)) return false;

  $is_popup_master = function_exists('rumble_wc_bridge_is_popup_master_order')
    && rumble_wc_bridge_is_popup_master_order($order);

  // Popup source orders are not production orders until their popup master exists.
  if ((string) $order->get_meta('_rumble_store_type') === 'popup' && !$is_popup_master) return false;
  if (function_exists('rumble_wc_bridge_is_consolidated_popup_source')
    && rumble_wc_bridge_is_consolidated_popup_source($order)) {
    return false;
  }

  return true;
}

function rumble_workorders_has_printed_note(WC_Order $order): bool {
  if (!function_exists('wc_get_order_notes')) return false;
  $notes = wc_get_order_notes([
    'order_id' => $order->get_id(),
    'type' => 'order_note',
    'limit' => -1,
  ]);
  foreach ($notes as $note) {
    $content = isset($note->content) ? (string) $note->content : '';
    if ($content !== '' && stripos($content, 'Rumble: work order printed') !== false) {
      return true;
    }
  }
  return false;
}

function rumble_workorders_auto_jobs(array $orders){
  $buckets = [];
  foreach ($orders as $order) {
    $signature = rumble_workorders_order_signature($order);
    $buckets[$signature][] = $order;
  }

  $jobs = [];
  foreach ($buckets as $signature => $bucket) {
    if (count($bucket) > 1 && $signature !== 'single') {
      $jobs[] = rumble_workorders_batch_job('batch-'.$signature, $bucket);
    } else {
      foreach ($bucket as $order) $jobs[] = rumble_workorders_single_job($order);
    }
  }
  return $jobs;
}

function rumble_workorders_order_signature(WC_Order $order){
  $lines = rumble_workorders_lines_for_order($order);
  if (!$lines) return 'single';
  $line = $lines[0];
  $parts = [
    $line['vendor_code'] ?? '',
    $line['vendor_item_code'] ?? '',
    $line['product_name'] ?? '',
    $line['production'] ?? '',
  ];
  $signature = sanitize_title(implode('-', array_filter(array_map('strval', $parts))));
  return $signature ?: 'single';
}

function rumble_workorders_single_job(WC_Order $order){
  if (function_exists('rumble_wc_bridge_is_popup_master_order') && rumble_wc_bridge_is_popup_master_order($order) && function_exists('rumble_wc_bridge_popup_master_source_order_ids')) {
    $source_orders = [];
    foreach (rumble_wc_bridge_popup_master_source_order_ids($order) as $source_id) {
      $source_order = function_exists('wc_get_order') ? wc_get_order($source_id) : false;
      if ($source_order instanceof WC_Order) $source_orders[] = $source_order;
    }
    if ($source_orders) {
      $job = rumble_workorders_batch_job((string) $order->get_order_number(), $source_orders);
      if (function_exists('rumble_wc_bridge_popup_master_origin_snapshot')) {
        $origin = rumble_wc_bridge_popup_master_origin_snapshot($order);
        $origin_order_number = trim((string) ($origin['order_number'] ?? ''));
        if ($origin_order_number !== '') {
          $shipping = trim((string) ($job['shipping'] ?? ''));
          $shipping_numbers = array_filter(array_map('trim', explode(', ', $shipping)));
          if (!in_array($origin_order_number, $shipping_numbers, true)) {
            $shipping_numbers[] = $origin_order_number;
            $job['shipping'] = implode(', ', $shipping_numbers);
            $billing = (string) ($job['billing'] ?? '');
            $job['billing'] = preg_replace_callback('/Source Orders:\s*(\d+)/', function($matches){
              return 'Source Orders: '.(((int) $matches[1]) + 1);
            }, $billing, 1);
          }
        }
      }
      $created = $order->get_date_created();
      $job['number'] = (string) $order->get_order_number();
      $job['title'] = 'Popup Store Work Order';
      $job['popup_master_id'] = $order->get_id();
      $job['date'] = $created ? $created->date_i18n(get_option('date_format')) : (string) ($job['date'] ?? '');
      $job['in_hands_date'] = rumble_workorders_order_in_hands_date($order) ?: (string) ($job['in_hands_date'] ?? '');
      $job['job_name'] = rumble_workorders_order_job_name($order) ?: (string) ($job['job_name'] ?? '');
      return $job;
    }
  }

  $created = $order->get_date_created();
  try {
    $lines = rumble_workorders_lines_for_order($order);
  } catch (Throwable $e) {
    rumble_workorders_log('Line parsing failed; using empty line fallback.', ['order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'error' => $e->getMessage()]);
    $lines = [];
  }

  try {
    $items = rumble_workorders_preserve_lines($lines);
  } catch (Throwable $e) {
    rumble_workorders_log('Line normalization failed; using empty items fallback.', ['order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'error' => $e->getMessage()]);
    $items = [];
  }

  try {
    $art_links = rumble_workorders_art_links_for_orders([$order]);
  } catch (Throwable $e) {
    rumble_workorders_log('Design link collection failed; continuing without design pages.', ['order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'error' => $e->getMessage()]);
    $art_links = [];
  }

  try {
    $internal_step_checks = rumble_workorders_internal_step_checks_for_orders([$order]);
  } catch (Throwable $e) {
    rumble_workorders_log('Internal step check collection failed; continuing without internal checks.', ['order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'error' => $e->getMessage()]);
    $internal_step_checks = [];
  }

  try {
    $packing = [rumble_workorders_packing_row($order)];
  } catch (Throwable $e) {
    rumble_workorders_log('Packing row generation failed; continuing without packing summary.', ['order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'error' => $e->getMessage()]);
    $packing = [];
  }

  try {
    $billing = rumble_workorders_address($order, 'billing');
    $shipping = rumble_workorders_address($order, 'shipping');
  } catch (Throwable $e) {
    rumble_workorders_log('Address rendering failed; using blank address fallback.', ['order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'error' => $e->getMessage()]);
    $billing = '';
    $shipping = '';
  }

  try {
    $order_notes = rumble_workorders_order_notes($order);
  } catch (Throwable $e) {
    rumble_workorders_log('Order note rendering failed; continuing without order notes.', ['order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'error' => $e->getMessage()]);
    $order_notes = '';
  }

  return [
    'type' => 'single',
    'number' => (string) $order->get_order_number(),
    'title' => 'Work Order #'.$order->get_order_number(),
    'date' => $created ? $created->date_i18n(get_option('date_format')) : '',
    'in_hands_date' => rumble_workorders_order_in_hands_date($order),
    'job_name' => rumble_workorders_order_job_name($order),
    'items' => $items,
    'art_links' => $art_links,
    'order_notes' => $order_notes,
    'internal_step_checks' => $internal_step_checks,
    'packing_slip_orders' => [$order],
    'packing' => $packing,
    'billing' => $billing,
    'shipping' => $shipping,
  ];
}

function rumble_workorders_fallback_job(WC_Order $order, string $reason = ''): array {
  $created = $order->get_date_created();
  $note = 'Rumble could not fully render this work order from stored item data.';
  if ($reason !== '') {
    $note .= "\n\nRender error: ".$reason;
  }
  return [
    'type' => 'single',
    'number' => (string) $order->get_order_number(),
    'title' => 'Work Order #'.$order->get_order_number(),
    'date' => $created ? $created->date_i18n(get_option('date_format')) : '',
    'in_hands_date' => '',
    'job_name' => '',
    'items' => [],
    'art_links' => [],
    'order_notes' => $note,
    'internal_step_checks' => [],
    'packing_slip_orders' => [$order],
    'packing' => [],
    'billing' => '',
    'shipping' => '',
  ];
}

function rumble_workorders_batch_job(string $label, array $orders){
  $lines = [];
  $packing = [];
  $dates = [];
  $in_hands_dates = [];
  $job_names = [];
  $source_orders = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    $source_orders[] = $order;
    $lines = array_merge($lines, rumble_workorders_lines_for_order($order));
    $packing[] = rumble_workorders_packing_row($order);
    $created = $order->get_date_created();
    if ($created) $dates[] = $created->date_i18n(get_option('date_format'));
    $in_hands_date = rumble_workorders_order_in_hands_date($order);
    if ($in_hands_date !== '') $in_hands_dates[] = $in_hands_date;
    $job_name = rumble_workorders_order_job_name($order);
    if ($job_name !== '') $job_names[] = $job_name;
  }
  $number = strtoupper(sanitize_title($label));
  return [
    'type' => 'batch',
    'number' => $number,
    'title' => 'Popup Store Work Order',
    'date' => rumble_workorders_date_range($dates),
    'in_hands_date' => rumble_workorders_date_range($in_hands_dates),
    'job_name' => rumble_workorders_text_range($job_names),
    'items' => rumble_workorders_group_lines($lines),
    'art_links' => rumble_workorders_art_links_for_orders($orders),
    'internal_step_checks' => rumble_workorders_internal_step_checks_for_orders($orders),
    'packing' => $packing,
    'packing_slip_orders' => $source_orders,
    'billing' => "Campaign: ".$number."\nSource Orders: ".count($orders),
    'shipping' => rumble_workorders_order_numbers($orders),
  ];
}

function rumble_workorders_lines_for_order(WC_Order $order){
  $lines = [];
  foreach ($order->get_items('line_item') as $item_id => $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    if (rumble_is_separator($item)) { $lines[] = ['row_type' => 'separator', 'product_name' => $item->get_name(), 'qty' => 0]; continue; }
    $vendor_parts = rumble_workorders_vendor_parts($item);
    $qty = max(1, (int) $item->get_quantity());
    $line_total = function_exists('rumble_wc_bridge_item_total') ? (float) rumble_wc_bridge_item_total($item) : (float) $item->get_total();
    $line_tax = function_exists('rumble_wc_bridge_item_tax') ? (float) rumble_wc_bridge_item_tax($item) : (float) $item->get_total_tax();
    $unit_price = function_exists('rumble_wc_bridge_item_unit_price') ? (float) rumble_wc_bridge_item_unit_price($item, $qty) : 0.0;
    if ($unit_price <= 0 && $line_total > 0) {
      $unit_price = $line_total / $qty;
    }
    $lines[] = [
      'order_id' => (int) $order->get_id(),
      'order_number' => (string) $order->get_order_number(),
      'item_id' => (int) $item_id,
      'product_name' => $item->get_name(),
      'vendor_item_code' => (string) $vendor_parts['item_code'],
      'vendor_code' => (string) $vendor_parts['vendor'],
      'production' => rumble_workorders_line_decor_method($item),
      'special_instructions' => rumble_workorders_production_instructions($item),
      'color' => (string) ($item->get_meta('Color', true) ?: $item->get_meta('pa_color', true)),
      'size' => (string) ($item->get_meta('Size', true) ?: $item->get_meta('pa_size', true) ?: $item->get_meta('Sizes', true)),
      'qty' => $qty,
      'unit_price' => $unit_price,
      'line_total' => $line_total,
      'line_tax' => $line_tax,
      'art_links' => rumble_workorders_art_links_from_item($item),
    ];
  }
  return $lines;
}

function rumble_workorders_normalize_lines(WC_Order $order, array $lines){
  foreach ($lines as &$line) {
    $item_id = absint($line['item_id'] ?? 0);
    $item = $item_id ? $order->get_item($item_id) : null;
    if ($item instanceof WC_Order_Item_Product && empty($line['production'])) {
      $line['production'] = rumble_workorders_line_decor_method($item);
    }
    if ($item instanceof WC_Order_Item_Product) {
      $line['art_links'] = rumble_workorders_art_links_from_item($item);
      $line['special_instructions'] = rumble_workorders_production_instructions($item, (string) ($line['special_instructions'] ?? ''));
    } elseif (empty($line['art_links'])) {
      $line['art_links'] = [];
    }
  }
  unset($line);
  return $lines;
}

function rumble_workorders_production_instructions(WC_Order_Item_Product $item, string $existing = ''): string {
  $instructions = $existing ?: (string) $item->get_meta('Special Instructions for production', true);
  if (!function_exists('sunstreaker_order_artwork_reports')) return $instructions;
  foreach (sunstreaker_order_artwork_reports($item) as $location => $report) {
    if (empty($report['analysis_version'])) continue;
    $line = ucfirst($location).' artwork · '.sunstreaker_order_artwork_summary($report);
    if (strpos($instructions, $line) === false) $instructions = trim($instructions."\n".$line);
  }
  return $instructions;
}

function rumble_workorders_line_decor_method(WC_Order_Item_Product $item){
  $production = (string) $item->get_meta('Production', true);
  if ($production !== '') return $production;
  if (function_exists('sunstreaker_order_artwork_reports')) {
    $methods = array_filter(array_column(sunstreaker_order_artwork_reports($item), 'method'));
    if ($methods) {
      $labels = sunstreaker_decoration_method_choices();
      return implode(' / ', array_map(static fn($method) => $labels[$method] ?? $method, array_unique($methods)));
    }
  }
  return (string) (
    $item->get_meta('Decor Method', true)
    ?: $item->get_meta('decor_method', true)
  );
}

function rumble_workorders_vendor_parts(WC_Order_Item_Product $item): array {
  $vendor_source = (string) ($item->get_meta('Vendor Code', true) ?: $item->get_meta('vendor_code', true));
  $item_source = (string) ($item->get_meta('Vendor Item', true) ?: $item->get_meta('vendor_item', true) ?: $item->get_meta('vendor_item_code', true));

  $vendor = '';
  $item_code = '';
  if (function_exists('rumble_wc_bridge_parse_vendor_code')) {
    $parsed_vendor = rumble_wc_bridge_parse_vendor_code($vendor_source);
    $parsed_item = rumble_wc_bridge_parse_vendor_code($item_source);
    $vendor = (string) (($parsed_vendor['vendor'] ?? '') ?: ($parsed_item['vendor'] ?? ''));
    $item_code = (string) (($parsed_item['item_code'] ?? '') ?: ($parsed_vendor['item_code'] ?? ''));
  }

  if ($vendor === '') $vendor = trim($vendor_source);
  if ($item_code === '' && $item_source !== '' && strcasecmp(trim($item_source), trim($vendor)) !== 0) {
    $item_code = trim($item_source);
  }

  // A selling price is not a garment/item code.  Do not invent a code from an
  // affiliate product ID: that is an internal record ID, not a garment code.
  // Leaving an unknown code blank is more accurate for production.
  if (preg_match('/^\d+(?:\.\d{2})$/', $item_code) || strcasecmp($item_code, $vendor) === 0) {
    $item_code = '';
  }

  return [
    'vendor' => trim($vendor),
    'item_code' => trim($item_code),
  ];
}

function rumble_workorders_preserve_lines(array $lines){
  $items = [];
  foreach ($lines as $line) {
    if (rumble_is_separator($line)) { $items[] = ['row_type' => 'separator', 'product' => $line['product_name'], 'qty' => 0]; continue; }
    $qty = max(1, (int) ($line['qty'] ?? 0));
    $size_label = trim((string) ($line['size'] ?? '')) ?: 'N/A';
    $items[] = [
      'product' => $line['product_name'] ?? '',
      'vendor' => $line['vendor_id'] ?? ($line['vendor_code'] ?? ''),
      'item_code' => $line['vendor_item_code'] ?? '',
      'vendor_code' => $line['vendor_code'] ?? '',
      'color' => trim((string) ($line['color'] ?? '')) ?: 'N/A',
      'size' => $size_label,
      'size_breakdown' => rumble_workorders_size_breakdown((string) ($line['size'] ?? ''), $qty),
      'nonstandard_size' => rumble_workorders_is_standard_batch_size($size_label) ? '' : $size_label,
      'qty' => $qty,
      'production' => $line['production'] ?? '',
      'instructions' => $line['special_instructions'] ?? '',
      'art_links' => is_array($line['art_links'] ?? null) ? $line['art_links'] : [],
    ];
  }
  return $items;
}

function rumble_workorders_group_lines(array $lines){
  $items = [];
  foreach ($lines as $line) {
    if (rumble_is_separator($line)) continue;
    $raw_size_label = trim((string) ($line['size'] ?? '')) ?: 'N/A';
    $size_label = rumble_workorders_normalize_size_label($raw_size_label) ?: $raw_size_label;
    $nonstandard_size = rumble_workorders_is_standard_batch_size($size_label) ? '' : $size_label;
    $batch_product = rumble_workorders_batch_product_label(
      (string) ($line['product_name'] ?? ''),
      (string) ($line['color'] ?? ''),
      $raw_size_label
    );
    $key = md5(strtolower(implode('|', [
      $line['vendor_code'] ?? '',
      $line['vendor_item_code'] ?? '',
      $line['color'] ?? '',
      $nonstandard_size,
    ])));
    if (!isset($items[$key])) {
      $items[$key] = [
        'product' => $batch_product,
        'vendor' => $line['vendor_id'] ?? ($line['vendor_code'] ?? ''),
        'item_code' => $line['vendor_item_code'] ?? '',
        'vendor_code' => $line['vendor_code'] ?? '',
        'color' => trim((string) ($line['color'] ?? '')) ?: 'N/A',
        'size' => $size_label,
        'size_breakdown' => ['xs'=>0, 's'=>0, 'm'=>0, 'l'=>0, 'xl'=>0, 'other'=>0],
        'nonstandard_size' => $nonstandard_size,
        'qty' => 0,
        'subtotal' => 0.0,
        'tax_total' => 0.0,
        'grand_total' => 0.0,
        'production' => $line['production'] ?? '',
        'instructions' => $line['special_instructions'] ?? '',
        'art_links' => [],
      ];
    }
    $existing_product = trim((string) ($items[$key]['product'] ?? ''));
    if ($existing_product === '' && $batch_product !== '') {
      $items[$key]['product'] = $batch_product;
    }

    $existing_production = trim((string) ($items[$key]['production'] ?? ''));
    $incoming_production = trim((string) ($line['production'] ?? ''));
    if ($incoming_production !== '' && $existing_production !== '' && stripos($existing_production, $incoming_production) === false) {
      $items[$key]['production'] = $existing_production.' / '.$incoming_production;
    } elseif ($existing_production === '' && $incoming_production !== '') {
      $items[$key]['production'] = $incoming_production;
    }

    $existing_instructions = trim((string) ($items[$key]['instructions'] ?? ''));
    $incoming_instructions = trim((string) ($line['special_instructions'] ?? ''));
    if ($incoming_instructions !== '' && $existing_instructions !== '' && stripos($existing_instructions, $incoming_instructions) === false) {
      $items[$key]['instructions'] = $existing_instructions.' / '.$incoming_instructions;
    } elseif ($existing_instructions === '' && $incoming_instructions !== '') {
      $items[$key]['instructions'] = $incoming_instructions;
    }

    $qty = max(1, (int) ($line['qty'] ?? 0));
    $line_subtotal = (float) ($line['line_total'] ?? 0);
    $line_tax = (float) ($line['line_tax'] ?? 0);
    $items[$key]['qty'] += $qty;
    $items[$key]['subtotal'] += $line_subtotal;
    $items[$key]['tax_total'] += $line_tax;
    $items[$key]['grand_total'] += $line_subtotal + $line_tax;
    $items[$key]['size_breakdown'] = rumble_workorders_merge_size_breakdown(
      $items[$key]['size_breakdown'],
      rumble_workorders_size_breakdown((string) ($line['size'] ?? ''), $qty)
    );
    $items[$key]['art_links'] = rumble_workorders_merge_art_links(
      $items[$key]['art_links'],
      is_array($line['art_links'] ?? null) ? $line['art_links'] : []
    );
  }
  $items = array_values($items);
  usort($items, static function(array $a, array $b): int {
    $code = strcasecmp((string) ($a['item_code'] ?? ''), (string) ($b['item_code'] ?? ''));
    if ($code !== 0) return $code;
    $color = strcasecmp((string) ($a['color'] ?? ''), (string) ($b['color'] ?? ''));
    if ($color !== 0) return $color;
    return strcasecmp((string) ($a['nonstandard_size'] ?? ''), (string) ($b['nonstandard_size'] ?? ''));
  });
  return $items;
}

function rumble_workorders_is_standard_batch_size(string $size): bool {
  $size = rumble_workorders_normalize_size_label($size);
  return in_array($size, ['XS', 'S', 'M', 'L', 'XL'], true);
}

function rumble_workorders_strip_variant_suffix(string $product, string $color = '', string $size = ''): string {
  $product = trim($product);
  if ($product === '') return '';

  $color = trim($color);
  $normalized_size = rumble_workorders_normalize_size_label($size);
  $size_variants = array_values(array_unique(array_filter([
    trim($size),
    $normalized_size,
  ])));

  $compound_candidates = [];
  if ($color !== '') {
    foreach ($size_variants as $size_variant) {
      $compound_candidates[] = $color.', '.$size_variant;
      $compound_candidates[] = $color.' / '.$size_variant;
      $compound_candidates[] = $color.' - '.$size_variant;
    }
  }

  $single_candidates = array_merge(
    $compound_candidates,
    $color !== '' ? [$color] : [],
    $size_variants
  );

  foreach ($single_candidates as $candidate) {
    $product = preg_replace('/\s*[-\/]\s*'.preg_quote($candidate, '/').'\s*$/i', '', $product);
    $product = preg_replace('/\s*,\s*'.preg_quote($candidate, '/').'\s*$/i', '', $product);
  }

  return trim((string) $product);
}

function rumble_workorders_batch_product_label(string $product, string $color, string $size): string {
  $product = rumble_workorders_strip_variant_suffix($product, $color, $size);
  $normalized_size = rumble_workorders_normalize_size_label($size);
  if ($normalized_size !== '') {
    $pattern = '/\s*[-\/]\s*' . preg_quote($normalized_size, '/') . '$/i';
    $product = preg_replace($pattern, '', $product);
  }

  return trim((string) $product);
}

function rumble_workorders_description_label(array $item): string {
  $description = trim((string) ($item['product'] ?? ''));
  if ($description === '') return '';

  $color = trim((string) ($item['color'] ?? ''));
  if ($color !== '') {
    $candidates = [
      $color,
      ' - '.$color,
      ' / '.$color,
    ];
    foreach ($candidates as $candidate) {
      $description = preg_replace('/\s*'.preg_quote($candidate, '/').'\s*$/i', '', $description);
    }
  }

  foreach (['XS', 'S', 'M', 'L', 'XL'] as $size) {
    $description = preg_replace('/\s*[-\/]\s*'.preg_quote($size, '/').'\s*$/i', '', $description);
  }

  $description = trim((string) $description);

  $other_size = trim((string) ($item['nonstandard_size'] ?? ''));
  if ($other_size !== '' && !empty($item['size_breakdown']['other'])) {
    $description .= ' - '.$other_size;
  }

  return trim($description);
}

function rumble_workorders_packing_row(WC_Order $order){
  $customer = trim($order->get_shipping_company()) ?: trim($order->get_formatted_shipping_full_name()) ?: trim($order->get_billing_company()) ?: trim($order->get_formatted_billing_full_name());
  $items = [];
  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    if (rumble_is_separator($item)) { $items[] = $item->get_name(); continue; }
    $bits = [$item->get_name()];
    $color = trim((string) ($item->get_meta('Color', true) ?: $item->get_meta('pa_color', true)));
    $size = trim((string) ($item->get_meta('Size', true) ?: $item->get_meta('pa_size', true) ?: $item->get_meta('Sizes', true)));
    if ($color !== '') $bits[] = $color;
    if ($size !== '') $bits[] = $size;
    $items[] = implode(' / ', $bits).' x '.max(1, (int) $item->get_quantity());
  }
  return [
    'order' => (string) $order->get_order_number(),
    'customer' => $customer,
    'address' => rumble_workorders_address($order, 'shipping'),
    'items' => $items,
  ];
}

function rumble_workorders_address(WC_Order $order, string $type){
  $method = 'get_formatted_'.$type.'_address';
  $address = method_exists($order, $method) ? (string) $order->$method() : '';
  $address = str_replace(["<br/>", "<br>", "<br />"], "\n", $address);
  $address = trim(wp_strip_all_tags($address));
  if ($type === 'billing') {
    $phone = trim((string) $order->get_billing_phone());
    if (preg_match('/^(.*?)(\s*(?:ext\.?|extension|x|#)\s*\d+) ?$/i', $phone, $phone_parts)) {
      $phone_number = $phone_parts[1];
      $phone_extension = trim($phone_parts[2]);
    } else {
      $phone_number = $phone;
      $phone_extension = '';
    }
    $phone_digits = preg_replace('/\D/', '', $phone_number);
    if (strlen($phone_digits) === 11 && $phone_digits[0] === '1') $phone_digits = substr($phone_digits, 1);
    if (strlen($phone_digits) === 10) {
      $phone = substr($phone_digits, 0, 3).'-'.substr($phone_digits, 3, 3).'-'.substr($phone_digits, 6);
      if ($phone_extension !== '') $phone .= ' '.$phone_extension;
    }
    $email = trim((string) $order->get_billing_email());
    if ($phone !== '') $address .= "\nPhone: ".$phone;
    if ($email !== '') $address .= "\nEmail: ".$email;
  }
  return trim($address);
}

function rumble_workorders_shipping_note(WC_Order $order): string {
  if (function_exists('rumble_wc_bridge_affiliate_fulfillment')) {
    $fulfillment = rumble_wc_bridge_affiliate_fulfillment($order);
    if (!empty($fulfillment['pickup'])) {
      return 'Fulfillment: Local Pickup';
    }
    if (!empty($fulfillment['deliver'])) {
      return 'Fulfillment: Delivery';
    }
    if (!empty($fulfillment['ship'])) {
      return 'Fulfillment: Ship';
    }
  }

  foreach ($order->get_shipping_methods() as $method) {
    if (!$method instanceof WC_Order_Item_Shipping) continue;
    $label = trim((string) $method->get_method_title());
    if ($label !== '') return 'Fulfillment: '.$label;
  }

  return '';
}

function rumble_workorders_order_in_hands_date(WC_Order $order): string {
  $payload = rumble_workorders_order_payload($order);
  $raw = (string) ($order->get_meta('_rumble_needed_by') ?: ($payload['needed_by'] ?? ''));
  return rumble_workorders_format_date($raw);
}

function rumble_workorders_order_job_name(WC_Order $order): string {
  $payload = rumble_workorders_order_payload($order);
  return rumble_workorders_pdf_text((string) ($order->get_meta('_rumble_job_name') ?: ($payload['job_name'] ?? '')));
}

function rumble_workorders_order_payload(WC_Order $order): array {
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  return is_array($payload) ? $payload : [];
}

function rumble_workorders_order_matches_campaign(WC_Order $order, string $campaign){
  foreach (['_rumble_campaign', '_rumble_campaign_slug', '_popup_store', '_popup_store_slug', 'campaign', 'campaign_slug', 'popup_store'] as $key) {
    if (rumble_workorders_token_match((string) $order->get_meta($key, true), $campaign)) return true;
  }
  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    $candidates = [$item->get_name(), $item->get_meta('Campaign', true), $item->get_meta('Popup Store', true)];
    $product = $item->get_product();
    if ($product instanceof WC_Product) {
      $candidates[] = $product->get_slug();
      $candidates[] = $product->get_sku();
      $terms = wp_get_post_terms($product->get_id(), ['product_cat', 'product_tag'], ['fields' => 'slugs']);
      if (!is_wp_error($terms)) $candidates = array_merge($candidates, $terms);
    }
    foreach ($candidates as $candidate) {
      if (rumble_workorders_token_match((string) $candidate, $campaign)) return true;
    }
  }
  return false;
}

function rumble_workorders_token_match(string $candidate, string $needle){
  $candidate = strtolower(sanitize_title($candidate));
  $needle = strtolower(sanitize_title($needle));
  if ($candidate === '' || $needle === '') return false;
  return strpos($candidate, $needle) !== false || strpos(str_replace('-', '', $candidate), str_replace('-', '', $needle)) !== false;
}

function rumble_workorders_defer_printed_marks(){
  $GLOBALS["rumble_workorders_pending_marks"] = [];
}

function rumble_workorders_mark_printed(array $orders, string $campaign = ""){
  if (isset($GLOBALS["rumble_workorders_pending_marks"])) {
    $GLOBALS["rumble_workorders_pending_marks"][] = [$orders, $campaign];
    return;
  }
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    update_post_meta($order->get_id(), 'traxs_workorder_printed', 'yes');
    if ($campaign !== '') update_post_meta($order->get_id(), 'rumble_popup_workorder', sanitize_title($campaign));
    $order->add_order_note($campaign ? 'Rumble: popup store work order printed for '.sanitize_title($campaign) : 'Rumble: work order printed', false, true);
    if (function_exists('rumble_log_event')) {
      rumble_log_event('print_workorder', 'Printed work order for order #'.$order->get_order_number().($campaign ? ' campaign '.sanitize_title($campaign) : '').'.', ['object_type' => 'order', 'object_id' => $order->get_id()]);
    }
  }
}

function rumble_workorders_commit_deferred_marks(){
  if (!isset($GLOBALS["rumble_workorders_pending_marks"])) return;
  $pending = $GLOBALS["rumble_workorders_pending_marks"];
  unset($GLOBALS["rumble_workorders_pending_marks"]);
  foreach ($pending as $entry) {
    rumble_workorders_mark_printed((array) ($entry[0] ?? []), (string) ($entry[1] ?? ""));
  }
}

function rumble_workorders_output_pdf(array $jobs, string $filename, bool $reverse_pages = false){
  if (!rumble_workorders_load_pdf()) wp_die('PDF engine unavailable.');
  $pdf = new TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
  $pdf->SetCreator('Rumble');
  $pdf->SetAuthor('The Bear Traxs');
  $pdf->SetTitle('Work Orders');
  $pdf->SetMargins(6.35, 6.35, 6.35);
  $pdf->SetAutoPageBreak(false);
  $pdf->setPrintHeader(false);
  $pdf->setPrintFooter(false);
  $packing_slip_orders = [];
  foreach ($jobs as $job) {
    foreach ((array) ($job['packing_slip_orders'] ?? []) as $order) {
      if ($order instanceof WC_Order) $packing_slip_orders[$order->get_id()] = $order;
    }
  }
  $total_packing_slips = count($packing_slip_orders);
  $printed_packing_slips = [];

  foreach ($jobs as $job) {
    try {
      rumble_workorders_render_job($pdf, $job);
    } catch (Throwable $e) {
      rumble_workorders_log('Job rendering failed; generating fallback page.', ['job_number' => (string) ($job['number'] ?? ''), 'job_title' => (string) ($job['title'] ?? ''), 'error' => $e->getMessage()]);
      rumble_workorders_render_failed_job($pdf, $job, $e->getMessage());
    }
    foreach ((array) ($job['packing_slip_orders'] ?? []) as $order) {
      if (!$order instanceof WC_Order || isset($printed_packing_slips[$order->get_id()])) continue;
      $printed_packing_slips[$order->get_id()] = true;
      rumble_workorders_render_packing_slip($pdf, $order, count($printed_packing_slips), $total_packing_slips);
    }
  }

  if ($reverse_pages) rumble_workorders_reverse_pdf_pages($pdf);

  $tmp = tempnam(sys_get_temp_dir(), 'rumble_wo_');
  if ($tmp === false) wp_die('Unable to create PDF.');
  $pdf->Output($tmp, "F");
  if (!is_file($tmp) || filesize($tmp) < 1) {
    @unlink($tmp);
    wp_die("Unable to create PDF.");
  }
  rumble_workorders_commit_deferred_marks();
  if (function_exists('ob_get_length') && ob_get_length()) @ob_end_clean();
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="'.sanitize_file_name($filename).'.pdf"');
  header('Content-Length: '.filesize($tmp));
  readfile($tmp);
  @unlink($tmp);
  exit;
}

function rumble_workorders_render_failed_job(TCPDF $pdf, array $job, string $reason): void {
  $pdf->AddPage();
  $m = $pdf->getMargins();
  $pdf->SetXY($m['left'], $m['top']);
  $pdf->SetFont('helvetica', 'B', 14);
  $pdf->MultiCell(0, 7, rumble_workorders_pdf_text((string) ($job['title'] ?? 'Work Order')), 0, 'L', false, 1);
  $pdf->SetFont('helvetica', '', 10);
  $pdf->MultiCell(0, 6, 'This work order could not be fully rendered by the PDF generator.', 0, 'L', false, 1);
  $pdf->Ln(2);
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 6, 'Render Error', 0, 1, 'L');
  $pdf->SetFont('helvetica', '', 9);
  $pdf->MultiCell(0, 5, rumble_workorders_pdf_text($reason), 1, 'L', false, 1);
}

function rumble_workorders_reverse_pdf_pages(TCPDF $pdf){
  $pages = (int) $pdf->getNumPages();
  for ($target = 1; $target < $pages; $target++) {
    $pdf->movePage($pages, $target);
  }
}

function rumble_workorders_note_customer_packing_slips(WC_Order $master, array $orders): void {
  $name = rumble_current_user_first_name();
  foreach ($orders as $order) {
    $number = $order->get_meta('_affiliate_meta_id') ?: $order->get_order_number();
    $master->add_order_note('Customer order #'.$number.': Packing slip generated for printing by '.$name.'.', false, true);
  }
}

function rumble_workorders_output_packing_slips_pdf(array $orders, string $filename, ?WC_Order $master = null){
  if (!rumble_workorders_load_pdf()) wp_die('PDF engine unavailable.');
  $pdf = new TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
  $pdf->SetCreator('Rumble');
  $pdf->SetAuthor('The Bear Traxs');
  $pdf->SetTitle('Packing Slips');
  $pdf->SetMargins(6.35, 6.35, 6.35);
  $pdf->SetAutoPageBreak(false);
  $pdf->setPrintHeader(false);
  $pdf->setPrintFooter(false);

  $total = count($orders);
  foreach ($orders as $index => $order) {
    if ($order instanceof WC_Order) {
      rumble_workorders_render_packing_slip($pdf, $order, $index + 1, $total);
    }
  }

  $tmp = tempnam(sys_get_temp_dir(), 'rumble_pack_');
  if ($tmp === false) wp_die('Unable to create PDF.');
  $pdf->Output($tmp, 'F');
  if (!is_file($tmp) || filesize($tmp) < 1) {
    @unlink($tmp);
    wp_die('Unable to create PDF.');
  }
  if ($master) rumble_workorders_note_customer_packing_slips($master, $orders);
  if (function_exists('ob_get_length') && ob_get_length()) @ob_end_clean();
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="'.sanitize_file_name($filename).'.pdf"');
  header('Content-Length: '.filesize($tmp));
  readfile($tmp);
  @unlink($tmp);
  exit;
}

function rumble_workorders_output_blank_order_form_pdf(string $filename){
  if (!rumble_workorders_load_pdf()) wp_die('PDF engine unavailable.');
  $pdf = new TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
  $pdf->SetCreator('Rumble');
  $pdf->SetAuthor('The Bear Traxs');
  $pdf->SetTitle('Blank Order Form');
  $pdf->SetMargins(7, 7, 7);
  $pdf->SetAutoPageBreak(false);
  $pdf->setPrintHeader(false);
  $pdf->setPrintFooter(false);
  $pdf->AddPage();
  rumble_workorders_render_blank_order_form($pdf);

  $tmp = tempnam(sys_get_temp_dir(), 'rumble_order_form_');
  if ($tmp === false) wp_die('Unable to create PDF.');
  $pdf->Output($tmp, 'F');
  if (function_exists('ob_get_length') && ob_get_length()) @ob_end_clean();
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="'.sanitize_file_name($filename).'.pdf"');
  header('Content-Length: '.filesize($tmp));
  readfile($tmp);
  @unlink($tmp);
  exit;
}

function rumble_workorders_render_job(TCPDF $pdf, array $job){
  if(!empty($job['popup_master_id']) && function_exists('rumble_popup_render_pdf')){rumble_popup_render_pdf($pdf,$job);return;}
  $start = $pdf->getNumPages() + 1;
  $pdf->AddPage();
  rumble_workorders_render_header($pdf, $job);
  if (($job['type'] ?? '') === 'blank') {
    rumble_workorders_render_blank_body($pdf);
  } else {
    $art_links = rumble_workorders_merge_art_links(
      rumble_workorders_unique_art_links($job['items'] ?? []),
      is_array($job['art_links'] ?? null) ? $job['art_links'] : []
    );
    $art_links = rumble_workorders_design_refs_for_art_links($art_links);
    $design_map = rumble_workorders_design_ref_map($art_links);
    $items = rumble_workorders_items_with_design_refs($job['items'] ?? [], $design_map);
    rumble_workorders_render_items($pdf, $items);
    rumble_workorders_render_order_notes($pdf, (string) ($job['order_notes'] ?? ''));
    rumble_workorders_render_art_pages($pdf, $art_links, $job);
  }

  rumble_workorders_add_page_footer($pdf, $start, 'Work Order #'.($job['number'] ?? ''));
}

function rumble_workorders_add_page_footer(TCPDF $pdf, int $start, string $label){
  $end = $pdf->getNumPages();
  $current = $pdf->getPage();
  for ($page = $start, $i = 1; $page <= $end; $page++, $i++) {
    $pdf->setPage($page);
    $pdf->SetY(-10);
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(0, 6, $label.' Page '.$i.' of '.($end - $start + 1), 0, 0, 'C');
  }
  $pdf->setPage($current);
}

function rumble_workorders_render_packing_slip(TCPDF $pdf, WC_Order $order, int $page_number, int $total_pages){
  $popup_master=wc_get_order(absint($order->get_meta('_rumble_popup_master_order_id')));
  if(function_exists('rumble_popup_is_master') && rumble_popup_is_master($popup_master)){rumble_popup_render_packing($pdf,$order,$page_number,$total_pages);return;}
  $pdf->AddPage();
  $m = $pdf->getMargins();
  $order_number = (string) $order->get_order_number();
  $created = $order->get_date_created();
  $date = $created ? $created->date_i18n(get_option('date_format')) : '';
  $in_hands_date = rumble_workorders_order_in_hands_date($order);
  $job_name = rumble_workorders_order_job_name($order);

  $pdf->SetFont('helvetica', 'B', 12);
  $pdf->SetXY($m['left'], $m['top']);
  $pdf->MultiCell(0, 5, "The Bear Traxs\nPacking Slip #".$order_number, 0, 'L', false, 1);
  $pdf->SetFont('helvetica', '', 10);
  if ($date !== '') $pdf->MultiCell(0, 5, 'Order Date: '.rumble_workorders_pdf_text($date), 0, 'L', false, 1);
  if ($job_name !== '') $pdf->MultiCell(0, 5, 'Job Name: '.rumble_workorders_pdf_text($job_name), 0, 'L', false, 1);

  $logo = function_exists('rumble_logo_url') ? rumble_logo_url() : '';
  if ($logo) {
    try {
      @$pdf->Image($logo, ($pdf->getPageWidth() - 25.4) / 2, $m['top'], 25.4, 25.4);
    } catch (Throwable $e) {
      error_log('[Rumble packing slips] Logo failed to render: '.$e->getMessage());
    }
  }
  $qr = home_url('/rumble/order-details/?order_id='.$order->get_id());
  $pdf->write2DBarcode($qr, 'QRCODE,H', $pdf->getPageWidth() - $m['right'] - 25.4, $m['top'], 25.4, 25.4, ['border'=>0,'padding'=>0,'fgcolor'=>[0,0,0],'bgcolor'=>false], 'N');

  $pdf->SetY(max($pdf->GetY() + 4, $m['top'] + 31));
  rumble_workorders_render_packing_slip_addresses($pdf, $order);
  rumble_workorders_render_packing_slip_items($pdf, $order);

  $pdf->SetY(-10);
  $pdf->SetFont('helvetica', '', 9);
  $pdf->Cell(0, 6, 'Packing Slip #'.$order_number.' Page '.$page_number.' of '.$total_pages, 0, 0, 'C');
}

function rumble_workorders_render_blank_order_form(TCPDF $pdf){
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $bottom = $pdf->getPageHeight() - $m['bottom'];

  $pdf->SetXY($m['left'], $m['top']);
  $pdf->SetFont('helvetica', 'B', 15);
  $pdf->Cell(74, 8, 'The Bear Traxs', 0, 2, 'L');
  $pdf->SetFont('helvetica', '', 8);
  $pdf->MultiCell(74, 4, implode("\n", rumble_store_address_lines()) . "\n" . rumble_store_phone() . "\ninfo@thebeartraxs.com", 0, 'L', false, 0);

  $logo = function_exists('rumble_logo_url') ? rumble_logo_url() : '';
  if ($logo) {
    try {
      @$pdf->Image($logo, ($pdf->getPageWidth() - 24) / 2, $m['top'], 24, 24);
    } catch (Throwable $e) {
      error_log('[Rumble blank order form] Logo failed to render: '.$e->getMessage());
    }
  }

  $pdf->SetXY($pdf->getPageWidth() - $m['right'] - 86, $m['top']);
  $pdf->SetFont('helvetica', 'B', 18);
  $pdf->Cell(86, 8, 'Blank Order Form', 0, 2, 'R');
  $pdf->SetFont('helvetica', '', 8);
  $pdf->Cell(86, 5, '* Required (see choices below)', 0, 2, 'R');

  $pdf->SetY($m['top'] + 28);
  rumble_workorders_render_blank_meta_row($pdf, $available);

  $pdf->SetFont('helvetica', '', 8);
  $pdf->Cell($available, 6, '* Company OR both names; * Phone OR valid Email. Choose one delivery method.', 0, 1, 'L');
  $pdf->Cell($available, 6, '* At least one item needs Description or Item Code, size quantity, and Price Each.', 0, 1, 'L');
  $pdf->Ln(1);
  $y = $pdf->GetY();
  $gap = 4;
  $col = ($available - $gap) / 2;
  rumble_workorders_render_blank_customer_box($pdf, $m['left'], $y, $col);
  rumble_workorders_render_blank_shipping_box($pdf, $m['left'] + $col + $gap, $y, $col);
  $pdf->SetY($y + 59);

  rumble_workorders_render_blank_items_table($pdf, $available);

  $pdf->SetFont('helvetica', '', 8);
  $pdf->Cell($available, 6, '* Enter size quantities; write the size and quantity in Other. If shipping, complete the address above.', 0, 1, 'L');
  $y = $pdf->GetY();
  $notes_w = $available * .62;
  $totals_w = $available - $notes_w - $gap;
  $extras_height = 28;
  rumble_workorders_render_blank_notes_box($pdf, $m['left'], $y, $notes_w, $extras_height);
  rumble_workorders_render_blank_totals_box($pdf, $m['left'] + $notes_w + $gap, $y, $totals_w);
}

function rumble_workorders_render_blank_meta_row(TCPDF $pdf, float $available){
  $x = $pdf->GetX();
  $y = $pdf->GetY();
  $cols = [
    ['* In Hands Date', $available * .2],
    ['Event Date', $available * .2],
    ['Outside Sales', $available * .2],
    ['Inside Sales', $available * .2],
    ['Designer', $available * .2],
  ];
  foreach ($cols as $col) {
    rumble_workorders_blank_field_at($pdf, $x, $y, $col[1], 11, $col[0]);
    $x += $col[1];
  }
  $pdf->SetY($y + 11);
}

function rumble_workorders_render_blank_customer_box(TCPDF $pdf, float $x, float $y, float $w){
  $pdf->SetXY($x, $y);
  rumble_workorders_blank_section($pdf, 'Customer / Billing', $w);
  $row_y = $y + 7;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w * .5, 8, '* Company');
  rumble_workorders_blank_field_at($pdf, $x + ($w * .5), $row_y, $w * .5, 8, 'Job Name');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w * .5, 8, '* First Name');
  rumble_workorders_blank_field_at($pdf, $x + ($w * .5), $row_y, $w * .5, 8, '* Last Name');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w, 8, 'Street');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w * .5, 8, 'City');
  rumble_workorders_blank_field_at($pdf, $x + ($w * .5), $row_y, $w * .2, 8, 'State');
  rumble_workorders_blank_field_at($pdf, $x + ($w * .7), $row_y, $w * .3, 8, 'Zip');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w * .4, 8, '* Phone');
  rumble_workorders_blank_field_at($pdf, $x + ($w * .4), $row_y, $w * .6, 8, '* Email');
}

function rumble_workorders_render_blank_shipping_box(TCPDF $pdf, float $x, float $y, float $w){
  $pdf->SetXY($x, $y);
  rumble_workorders_blank_section($pdf, 'Shipping / Delivery', $w);
  $row_y = $y + 7;
  $pdf->SetFont('helvetica', '', 8);
  $pdf->SetXY($x, $row_y);
  $pdf->Cell($w, 8, '[ ] Same as billing    * Choose one: [ ] Pickup  [ ] Ship  [ ] Deliver', 1, 1, 'L');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w, 8, 'Ship To');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w, 8, '* Street (if Ship)');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w * .5, 8, '* City (if Ship)');
  rumble_workorders_blank_field_at($pdf, $x + ($w * .5), $row_y, $w * .2, 8, '* State');
  rumble_workorders_blank_field_at($pdf, $x + ($w * .7), $row_y, $w * .3, 8, '* Zip');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w, 8, 'Delivery Notes');
  $row_y += 8;
  rumble_workorders_blank_field_at($pdf, $x, $row_y, $w, 8, 'Hard Deadline Reason');
}

function rumble_workorders_render_blank_items_table(TCPDF $pdf, float $available){
  rumble_workorders_blank_section($pdf, 'Items', $available);
  $cols = [
    ['Vendor', $available * .075],
    ['* Item Code', $available * .085],
    ['* Description', $available * .17],
    ['Design', $available * .08],
    ['Color', $available * .075],
    ['* XS', $available * .045],
    ['* S', $available * .04],
    ['* M', $available * .04],
    ['* L', $available * .04],
    ['* XL', $available * .045],
    ['* Other', $available * .06],
    ['Decor Method', $available * .105],
    ['* Price Each', $available * .08],
    ['Sales Tax', $available * .06],
  ];

  $pdf->SetFont('helvetica', 'B', 6.6);
  foreach ($cols as $i => $col) {
    $pdf->MultiCell($col[1], 7, $col[0], 1, 'C', true, $i === count($cols) - 1 ? 1 : 0, '', '', true, 0, false, true, 7, 'M');
  }

  $pdf->SetFont('helvetica', '', 7);
  for ($row = 0; $row < 8; $row++) {
    foreach ($cols as $i => $col) {
      $value = $col[0] === 'Sales Tax' ? '[ ]' : '';
      $pdf->Cell($col[1], 9, $value, 1, $i === count($cols) - 1 ? 1 : 0, 'C');
    }
  }
}

function rumble_workorders_render_blank_notes_box(TCPDF $pdf, float $x, float $y, float $w, float $h){
  $pdf->SetXY($x, $y);
  rumble_workorders_blank_section($pdf, 'Notes', $w);
  $pdf->Cell($w, max(30, $h - 7), '', 1, 1, 'L');
}

function rumble_workorders_render_blank_totals_box(TCPDF $pdf, float $x, float $y, float $w){
  $pdf->SetXY($x, $y);
  rumble_workorders_blank_section($pdf, 'Totals', $w);
  $row_y = $y + 7;
  foreach (['Sub Total', 'Tax', 'Shipping', 'Total Pieces', 'Total'] as $label) {
    rumble_workorders_blank_field_at($pdf, $x, $row_y, $w, 7, $label);
    $row_y += 7;
  }
}

function rumble_workorders_blank_section(TCPDF $pdf, string $label, float $w){
  $pdf->SetFont('helvetica', 'B', 9);
  $pdf->SetFillColor(238, 242, 247);
  $pdf->Cell($w, 7, $label, 1, 1, 'L', true);
  $pdf->SetFillColor(255, 255, 255);
}

function rumble_workorders_blank_field_at(TCPDF $pdf, float $x, float $y, float $w, float $h, string $label){
  $pdf->SetXY($x, $y);
  $pdf->SetFont('helvetica', 'B', 6.6);
  $pdf->Cell($w, 3.5, $label, 'LTR', 0, 'L');
  $pdf->SetXY($x, $y + 3.5);
  $pdf->SetFont('helvetica', '', 8);
  $pdf->Cell($w, $h - 3.5, '', 'LBR', 0, 'L');
}

function rumble_workorders_render_packing_slip_addresses(TCPDF $pdf, WC_Order $order){
  $m = $pdf->getMargins();
  $w = ($pdf->getPageWidth() - $m['left'] - $m['right']) / 2;
  $pdf->SetFont('helvetica', 'B', 10);
  $pdf->Cell($w, 8, 'Bill To', 1, 0, 'C');
  $pdf->Cell($w, 8, 'Ship To', 1, 1, 'C');
  $y = $pdf->GetY();
  $left = rumble_workorders_pdf_text(rumble_workorders_address($order, 'billing'));
  $right = rumble_workorders_pdf_text(rumble_workorders_address($order, 'shipping'));
  $shipping_note = rumble_workorders_pdf_text(rumble_workorders_shipping_note($order));
  if ($right === '') $right = $left;
  if ($shipping_note !== '') {
    $right .= ($right !== '' ? "\n" : '').$shipping_note;
  }
  $h = max(30, $pdf->getStringHeight($w - 5, $left), $pdf->getStringHeight($w - 5, $right));
  $pdf->Rect($m['left'], $y, $w, $h);
  $pdf->Rect($m['left'] + $w, $y, $w, $h);
  $pdf->SetFont('helvetica', '', 9);
  $pdf->SetXY($m['left'] + 2, $y + 2);
  $pdf->MultiCell($w - 4, 5, $left ?: '-', 0, 'L', false, 0);
  $pdf->SetXY($m['left'] + $w + 2, $y + 2);
  $pdf->MultiCell($w - 4, 5, $right ?: '-', 0, 'L', false, 1);
  $pdf->SetY($y + $h + 8);
}

function rumble_workorders_render_packing_slip_items(TCPDF $pdf, WC_Order $order){
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $cols = ['qty'=>$available*.1, 'item'=>$available*.54, 'color'=>$available*.18, 'size'=>$available*.18];
  $total_pieces = 0;
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Items', 0, 1, 'L');
  $pdf->SetFont('helvetica', 'B', 8);
  $pdf->Cell($cols['qty'], 7, 'Qty', 1, 0, 'C');
  $pdf->Cell($cols['item'], 7, 'Item', 1, 0, 'L');
  $pdf->Cell($cols['color'], 7, 'Color', 1, 0, 'C');
  $pdf->Cell($cols['size'], 7, 'Size', 1, 1, 'C');
  $pdf->SetFont('helvetica', '', 8);
  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    if (rumble_is_separator($item)) { rumble_workorders_render_separator($pdf, $available, $item->get_name()); continue; }
    $qty = max(1, (int) $item->get_quantity());
    $total_pieces += $qty;
    $raw_color = (string) ($item->get_meta('Color', true) ?: $item->get_meta('pa_color', true));
    $raw_size = (string) ($item->get_meta('Size', true) ?: $item->get_meta('pa_size', true) ?: $item->get_meta('Sizes', true));
    $name = rumble_workorders_pdf_text(rumble_workorders_packing_item_name((string) $item->get_name(), $raw_color, $raw_size));
    $color = rumble_workorders_pdf_text($raw_color);
    $size = rumble_workorders_pdf_text($raw_size);
    $h = max(9, $pdf->getStringHeight($cols['item'], $name) + 2);
    rumble_workorders_ensure_space($pdf, $h + 16);
    $pdf->MultiCell($cols['qty'], $h, (string) $qty, 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['item'], $h, $name, 1, 'L', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['color'], $h, $color ?: '-', 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['size'], $h, $size ?: '-', 1, 'C', false, 1, '', '', true, 0, false, true, $h, 'M');
  }
  rumble_workorders_render_total_pieces_row($pdf, $available, $total_pieces);
}

function rumble_workorders_render_total_pieces_row(TCPDF $pdf, float $available, int $total_pieces): void {
  rumble_workorders_ensure_space($pdf, 8);
  $pdf->SetFont('helvetica', 'B', 8);
  $pdf->Cell($available, 8, 'Total Pieces: '.$total_pieces, 1, 1, 'C');
}

function rumble_workorders_packing_item_name(string $name, string $color = '', string $size = ''): string {
  return rumble_workorders_strip_variant_suffix($name, $color, $size);
}

function rumble_workorders_total_pieces(array $items): int {
  $total = 0;
  foreach ($items as $item) {
    if (!rumble_is_separator($item)) $total += max(0, (int) ($item['qty'] ?? 0));
  }
  return $total;
}

function rumble_workorders_render_header(TCPDF $pdf, array $job, string $title = ''){
  $m = $pdf->getMargins();
  $pdf->SetFont('helvetica', 'B', 12);
  $pdf->SetXY($m['left'], $m['top']);
  $pdf->MultiCell(0, 5, 'The Bear Traxs', 0, 'L', false, 1);
  $pdf->SetFont('helvetica', '', 10);
  $pdf->MultiCell(0, 5, rumble_workorders_pdf_text($title ?: (string) ($job['title'] ?? '')), 0, 'L', false, 1);
  if (!empty($job['date'])) $pdf->MultiCell(0, 5, 'Order Date: '.rumble_workorders_pdf_text((string) $job['date']), 0, 'L', false, 1);
  $pdf->MultiCell(0, 5, 'In Hands Date: '.rumble_workorders_pdf_text((string) ($job['in_hands_date'] ?? '')), 0, 'L', false, 1);
  if (!empty($job['job_name'])) $pdf->MultiCell(0, 5, 'Job Name: '.rumble_workorders_pdf_text((string) $job['job_name']), 0, 'L', false, 1);

  $logo = function_exists('rumble_logo_url') ? rumble_logo_url() : '';
  if ($logo) {
    try {
      @$pdf->Image($logo, ($pdf->getPageWidth() - 25.4) / 2, $m['top'], 25.4, 25.4);
    } catch (Throwable $e) {
      error_log('[Rumble workorders] Logo failed to render: '.$e->getMessage());
    }
  }
  $qr = home_url('/rumble/work-orders/');
  $qr_order = ($job['type'] ?? '') === 'single' ? ($job['packing_slip_orders'][0] ?? null) : null;
  if ($qr_order instanceof WC_Order
    && (string) $qr_order->get_meta('_rumble_store_type') !== 'popup'
    && !(function_exists('rumble_wc_bridge_is_popup_master_order') && rumble_wc_bridge_is_popup_master_order($qr_order))) {
    $qr = add_query_arg('order_id', $qr_order->get_id(), home_url('/rumble/order-details/'));
  }
  $pdf->write2DBarcode($qr, 'QRCODE,H', $pdf->getPageWidth() - $m['right'] - 25.4, $m['top'], 25.4, 25.4, ['border'=>0,'padding'=>0,'fgcolor'=>[0,0,0],'bgcolor'=>false], 'N');

  $pdf->SetY(max($pdf->GetY() + 4, $m['top'] + 31));
  rumble_workorders_render_address_boxes($pdf, $job);
}

function rumble_workorders_render_address_boxes(TCPDF $pdf, array $job){
  $m = $pdf->getMargins();
  $w = ($pdf->getPageWidth() - $m['left'] - $m['right']) / 2;
  $pdf->SetFont('helvetica', 'B', 10);
  $pdf->Cell($w, 8, 'Billing / Campaign', 1, 0, 'C');
  $pdf->Cell($w, 8, 'Shipping / Orders', 1, 1, 'C');
  $y = $pdf->GetY();
  $left = rumble_workorders_pdf_text((string) ($job['billing'] ?? ''));
  $right = rumble_workorders_pdf_text((string) ($job['shipping'] ?? ''));
  $h = max(18, $pdf->getStringHeight($w - 5, $left), $pdf->getStringHeight($w - 5, $right));
  $pdf->Rect($m['left'], $y, $w, $h);
  $pdf->Rect($m['left'] + $w, $y, $w, $h);
  $pdf->SetFont('helvetica', '', 9);
  $pdf->SetXY($m['left'] + 2, $y + 2);
  $pdf->MultiCell($w - 4, 5, $left ?: '-', 0, 'L', false, 0);
  $pdf->SetXY($m['left'] + $w + 2, $y + 2);
  $pdf->MultiCell($w - 4, 5, $right ?: '-', 0, 'L', false, 1);
  $pdf->SetY($y + $h + 5);
}

function rumble_workorders_render_items(TCPDF $pdf, array $items){
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $cols = [
    'qty'=>$available*.045,
    'vendor'=>$available*.08,
    'item_code'=>$available*.085,
    'description'=>$available*.295,
    'design'=>$available*.065,
    'color'=>$available*.06,
    'xs'=>$available*.04,
    's'=>$available*.04,
    'm'=>$available*.04,
    'l'=>$available*.04,
    'xl'=>$available*.045,
    'other'=>$available*.06,
    'decor'=>$available*.11,
  ];
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Line Items', 0, 1, 'L');
  $pdf->SetFont('helvetica', 'B', 8);
  $headers = [
    'qty' => 'Qty',
    'vendor' => 'Vendor',
    'item_code' => 'Item Code',
    'description' => 'Description',
    'design' => 'Design',
    'color' => 'Color',
    'xs' => 'XS',
    's' => 'S',
    'm' => 'M',
    'l' => 'L',
    'xl' => 'XL',
    'other' => 'Other',
    'decor' => 'Decor Method',
  ];
  $last_key = array_key_last($headers);
  foreach ($headers as $key => $label) {
    $align = $key === 'description' ? 'L' : 'C';
    $pdf->MultiCell($cols[$key], 7, $label, 1, $align, false, $key === $last_key ? 1 : 0, '', '', true, 0, false, true, 7, 'M');
  }
  $pdf->SetFont('helvetica', '', 7);
  foreach ($items as $item) {
    if (rumble_is_separator($item)) { rumble_workorders_render_separator($pdf, $available, $item['product'] ?? $item['name'] ?? ''); continue; }
    rumble_workorders_ensure_space($pdf, 10);
    $description = rumble_workorders_pdf_text(rumble_workorders_description_label($item));
    if (!empty($item['instructions'])) $description .= "\nSpecial instructions: ".rumble_workorders_pdf_text((string) $item['instructions']);
    $decor = rumble_workorders_pdf_text((string) ($item['production'] ?? ''));
    $h = max(
      9,
      $pdf->getStringHeight($cols['description'], $description) + 2,
      $pdf->getStringHeight($cols['decor'], $decor) + 2
    );
    $size_qty = rumble_workorders_packing_size_qty($item);
    $pdf->MultiCell($cols['qty'], $h, (string) ($item['qty'] ?? ''), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['vendor'], $h, rumble_workorders_pdf_text((string) ($item['vendor'] ?? ($item['vendor_code'] ?? ''))), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['item_code'], $h, rumble_workorders_pdf_text((string) ($item['item_code'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['description'], $h, $description, 1, 'L', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['design'], $h, rumble_workorders_pdf_text((string) ($item['design_ref'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['color'], $h, rumble_workorders_pdf_text((string) ($item['color'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['xs'], $h, $size_qty['xs'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['s'], $h, $size_qty['s'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['m'], $h, $size_qty['m'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['l'], $h, $size_qty['l'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['xl'], $h, $size_qty['xl'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['other'], $h, $size_qty['other'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['decor'], $h, $decor, 1, 'C', false, 1, '', '', true, 0, false, true, $h, 'M');
  }
  rumble_workorders_render_total_pieces_row($pdf, $available, rumble_workorders_total_pieces($items));
  $pdf->Ln(6);
}

function rumble_workorders_order_notes(WC_Order $order){
  $note = rumble_workorders_pdf_text((string) $order->get_customer_note());
  if ($note !== '') return $note;

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (!is_array($payload)) return '';
  return rumble_workorders_pdf_text((string) ($payload['notes'] ?? ''));
}

function rumble_workorders_render_order_notes(TCPDF $pdf, string $notes){
  $notes = rumble_workorders_pdf_text($notes);
  if ($notes === '') return;

  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $body_h = max(14, min(42, $pdf->getStringHeight($available - 4, $notes) + 6));

  rumble_workorders_ensure_space($pdf, 9 + $body_h);
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Order Notes', 0, 1, 'L');
  $pdf->SetFont('helvetica', '', 8);
  $pdf->MultiCell($available, $body_h, $notes, 1, 'L', false, 1, '', '', true, 0, false, true, $body_h, 'T');
  $pdf->Ln(4);
}

function rumble_workorders_render_packing(TCPDF $pdf, array $items){
  if (!$items) return;
  rumble_workorders_ensure_space($pdf, 16);
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Line Items', 0, 1, 'L');
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $cols = [
    'qty'=>$available*.06,
    'vendor'=>$available*.09,
    'item_code'=>$available*.10,
    'description'=>$available*.28,
    'color'=>$available*.11,
    'xs'=>$available*.04,
    's'=>$available*.04,
    'm'=>$available*.04,
    'l'=>$available*.04,
    'xl'=>$available*.045,
    'other'=>$available*.065,
  ];
  $pdf->SetFont('helvetica', 'B', 8);
  $headers = [
    'qty' => 'Qty',
    'vendor' => 'Vendor',
    'item_code' => 'Item Code',
    'description' => 'Description',
    'color' => 'Color',
    'xs' => 'XS',
    's' => 'S',
    'm' => 'M',
    'l' => 'L',
    'xl' => 'XL',
    'other' => 'Other',
  ];
  $last_key = array_key_last($headers);
  foreach ($headers as $key => $label) {
    $pdf->MultiCell($cols[$key], 7, $label, 1, $key === 'description' ? 'L' : 'C', false, $key === $last_key ? 1 : 0, '', '', true, 0, false, true, 7, 'M');
  }
  $pdf->SetFont('helvetica', '', 7);
  foreach ($items as $item) {
    if (rumble_is_separator($item)) { rumble_workorders_render_separator($pdf, $available, $item['product'] ?? $item['name'] ?? ''); continue; }
    $description = rumble_workorders_pdf_text(rumble_workorders_description_label($item));
    $h = max(
      9,
      $pdf->getStringHeight($cols['description'], $description) + 2
    );
    rumble_workorders_ensure_space($pdf, $h + 2);
    $size_qty = rumble_workorders_packing_size_qty($item);
    $pdf->MultiCell($cols['qty'], $h, (string) ($item['qty'] ?? ''), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['vendor'], $h, rumble_workorders_pdf_text((string) ($item['vendor'] ?? ($item['vendor_code'] ?? ''))), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['item_code'], $h, rumble_workorders_pdf_text((string) ($item['item_code'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['description'], $h, $description, 1, 'L', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['color'], $h, rumble_workorders_pdf_text((string) ($item['color'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['xs'], $h, $size_qty['xs'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['s'], $h, $size_qty['s'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['m'], $h, $size_qty['m'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['l'], $h, $size_qty['l'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['xl'], $h, $size_qty['xl'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['other'], $h, $size_qty['other'], 1, 'C', false, 1, '', '', true, 0, false, true, $h, 'M');
  }

  rumble_workorders_render_total_pieces_row($pdf, $available, rumble_workorders_total_pieces($items));
  $pdf->Ln(6);
  rumble_workorders_render_quality_check($pdf);
}

function rumble_workorders_render_art_pages(TCPDF $pdf, array $art_links, array $job){
  if (!$art_links) return;

  $total = count($art_links);
  foreach ($art_links as $index => $art) {
    $url = trim((string) ($art['url'] ?? ''));
    if ($url === '') continue;

    $pdf->AddPage();
    $m = $pdf->getMargins();
    $page_w = $pdf->getPageWidth();
    $page_h = $pdf->getPageHeight();
    $available_w = $page_w - $m['left'] - $m['right'];

    $pdf->SetXY($m['left'], $m['top']);
    $pdf->SetFont('helvetica', 'B', 14);
    $design_ref = trim((string) ($art['design_ref'] ?? ''));
    if ($design_ref === '') $design_ref = 'D'.($index + 1);
    $location = trim((string) ($art['location'] ?? ''));
    $heading = 'Design '.$design_ref.' of '.$total;
    if ($location !== '') $heading .= ' – '.ucwords(str_replace('_', ' ', $location));
    $pdf->Cell(0, 7, rumble_workorders_pdf_text($heading), 0, 1, 'L');
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(0, 5, rumble_workorders_pdf_text((string) ($job['title'] ?? 'Work Order')), 0, 1, 'L');

    $qr_size = 22;
    $pdf->write2DBarcode($url, 'QRCODE,H', $page_w - $m['right'] - $qr_size, $m['top'], $qr_size, $qr_size, ['border'=>0,'padding'=>0,'fgcolor'=>[0,0,0],'bgcolor'=>false], 'N');

    $top = $m['top'] + 18;
    $bottom = $page_h - 17;
    $image_h = max(40, $bottom - $top - 16);
    $image_result = rumble_workorders_local_art_image_result($art);
    $image_path = (string) ($image_result['path'] ?? '');
    $image_rendered = false;

    if ($image_path) {
      try {
        if (preg_match('/\.svg$/i', $image_path)) {
          @$pdf->ImageSVG($image_path, $m['left'], $top, $available_w, $image_h, '', '', '', 1, true);
        } else {
          @$pdf->Image($image_path, $m['left'], $top, $available_w, $image_h, '', '', '', true, 300, '', false, false, 1, true, false, true);
        }
        $image_rendered = true;
      } catch (Throwable $e) {
        error_log('[Rumble workorders] Design image failed to render: '.$e->getMessage());
        $image_result = rumble_workorders_art_image_failure(
          'Design image could not be placed on the PDF.',
          'The file exists, but the PDF renderer could not use it as a preview image. The QR code and direct link are still included.'
        );
      }
    }

    if ($image_path && strpos($image_path, sys_get_temp_dir()) === 0) {
      @unlink($image_path);
    }

    if (!$image_rendered) {
      $pdf->SetXY($m['left'], $top + 12);
      $pdf->SetFont('helvetica', 'B', 11);
      $title = trim((string) ($image_result['title'] ?? ''));
      if ($title === '') $title = 'Design image preview not embedded.';
      $pdf->MultiCell($available_w, 7, rumble_workorders_pdf_text($title), 0, 'C', false, 1);
      $pdf->SetFont('helvetica', '', 9);
      $message = trim((string) ($image_result['message'] ?? ''));
      if ($message !== '') {
        $pdf->MultiCell($available_w, 5, rumble_workorders_pdf_text($message), 0, 'C', false, 1);
        $pdf->Ln(2);
      }
      $pdf->MultiCell($available_w, 5, "Scan the QR code or open this link:\n".rumble_workorders_pdf_text($url), 0, 'C', false, 1);
    }

    $pdf->SetXY($m['left'], $bottom - 8);
    $pdf->SetFont('helvetica', '', 8);
    $pdf->MultiCell($available_w, 4, rumble_workorders_pdf_text($url), 0, 'L', false, 1);
  }
}

function rumble_workorders_local_art_image_result(array $art): array {
  $url = trim((string) ($art['url'] ?? ''));
  $drive_id = sanitize_text_field((string) ($art['drive_id'] ?? ''));
  if ($url === '') {
    return rumble_workorders_art_image_failure('No design file URL found.');
  }

  $uploads = wp_get_upload_dir();
  $baseurl = isset($uploads['baseurl']) ? rtrim((string) $uploads['baseurl'], '/') : '';
  $basedir = isset($uploads['basedir']) ? rtrim((string) $uploads['basedir'], '/\\') : '';
  if ($baseurl === '' || $basedir === '') {
    return rumble_workorders_art_image_failure(
      'Design preview unavailable.',
      'The printout still includes the QR code and direct link to the design file.'
    );
  }

  if (strpos($url, $baseurl.'/') !== 0) {
    if ($drive_id !== '') {
      return rumble_workorders_streamed_art_preview_result(
        'https://drive.google.com/thumbnail?id='.rawurlencode($drive_id).'&sz=w900',
        'Google Drive thumbnail'
      );
    }
    return rumble_workorders_streamed_art_preview_result($url, 'Original link');
  }

  $relative = ltrim(substr($url, strlen($baseurl)), '/');
  $path = $basedir.'/'.$relative;
  if (!is_readable($path) || !is_file($path)) {
    return rumble_workorders_art_image_failure(
      'Local design preview unavailable.',
      'The printout still includes the QR code and direct link to the design file.'
    );
  }

  $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
  if (!in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) {
    return rumble_workorders_art_image_failure(
      'Unsupported local design preview format.',
      'The printout still includes the QR code and direct link to the design file.'
    );
  }

  $prepared_path = rumble_workorders_prepare_preview_file($path);
  return [
    'path' => $prepared_path,
    'title' => '',
    'message' => '',
  ];
}

function rumble_workorders_streamed_art_preview_result(string $url, string $label = 'Remote preview'): array {
  if (!function_exists('download_url')) {
    require_once ABSPATH.'wp-admin/includes/file.php';
  }
  if (!function_exists('download_url')) {
    return rumble_workorders_art_image_failure(
      'Remote design preview unavailable.',
      'The printout still includes the QR code and direct link to the design file.'
    );
  }

  $tmp = download_url($url, 20, true);
  if (is_wp_error($tmp)) {
    return rumble_workorders_art_image_failure(
      'Remote design preview unavailable.',
      $label.': '.$tmp->get_error_message()
    );
  }

  $extension = rumble_workorders_extension_from_file($tmp);
  if ($extension === '') {
    @unlink($tmp);
    return rumble_workorders_art_image_failure(
      'Remote design preview unavailable.',
      $label.': downloaded preview was not a supported image file.'
    );
  }

  $path = $tmp.'.'.$extension;
  if (!@rename($tmp, $path)) {
    @unlink($tmp);
    return rumble_workorders_art_image_failure(
      'Remote design preview unavailable.',
      $label.': downloaded preview could not be prepared for PDF rendering.'
    );
  }

  $prepared_path = rumble_workorders_prepare_preview_file($path);
  return [
    'path' => $prepared_path,
    'title' => '',
    'message' => '',
  ];
}

function rumble_workorders_extension_from_file(string $path): string {
  $imagesize = @getimagesize($path);
  $mime = is_array($imagesize) ? strtolower((string) ($imagesize['mime'] ?? '')) : '';
  if ($mime === 'image/png') return 'png';
  if ($mime === 'image/jpeg') return 'jpg';
  if ($mime === 'image/gif') return 'gif';
  if ($mime === 'image/webp') return 'webp';

  $head = @file_get_contents($path, false, null, 0, 1024);
  if (!is_string($head) || $head === '') return '';
  if (strncmp($head, "\x89PNG", 4) === 0) return 'png';
  if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return 'jpg';
  if (strncmp($head, 'GIF8', 4) === 0) return 'gif';
  if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') return 'webp';
  if (preg_match('/^\s*(?:<\?xml[^>]*>\s*)?<svg\b/i', $head)) return 'svg';
  return '';
}

function rumble_workorders_prepare_preview_file(string $path): string {
  $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
  if ($extension === 'svg') {
    return $path;
  }

  $imagesize = @getimagesize($path);
  if (!is_array($imagesize)) {
    return $path;
  }

  $width = (int) ($imagesize[0] ?? 0);
  $height = (int) ($imagesize[1] ?? 0);
  $mime = strtolower((string) ($imagesize['mime'] ?? ''));
  $filesize = @filesize($path);
  $needs_alpha_safe_conversion = ($mime === 'image/webp');
  $needs_resize = $width > 1200 || $height > 1200 || ($filesize !== false && $filesize > 900000);
  if (!$needs_resize && !$needs_alpha_safe_conversion) {
    return $path;
  }

  if (function_exists('imagecreatefromstring') && function_exists('imagepng')) {
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
      return $path;
    }
    $source = @imagecreatefromstring($raw);
    if (!$source) {
      return $path;
    }

    $scale = min(1200 / max(1, $width), 1200 / max(1, $height), 1);
    $target_w = max(1, (int) floor($width * $scale));
    $target_h = max(1, (int) floor($height * $scale));
    if (!$needs_alpha_safe_conversion && $target_w >= $width && $target_h >= $height && $filesize !== false && $filesize <= 900000) {
      imagedestroy($source);
      return $path;
    }

    $target = imagecreatetruecolor($target_w, $target_h);
    if (!$target) {
      imagedestroy($source);
      return $path;
    }

    if (in_array($mime, ['image/png', 'image/gif', 'image/webp'], true)) {
      imagealphablending($target, false);
      imagesavealpha($target, true);
      $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
      imagefill($target, 0, 0, $transparent);
    }

    imagecopyresampled($target, $source, 0, 0, 0, 0, $target_w, $target_h, $width, $height);

    $tmp = tempnam(sys_get_temp_dir(), 'rumble_preview_');
    if ($tmp === false) {
      imagedestroy($target);
      imagedestroy($source);
      return $path;
    }

    $has_alpha = in_array($mime, ['image/png', 'image/gif', 'image/webp'], true);
    $out = $tmp.($has_alpha ? '.png' : '.jpg');
    @unlink($tmp);
    if ($has_alpha) {
      $saved = imagepng($target, $out, 6);
    } else {
      $saved = imagejpeg($target, $out, 82);
    }
    imagedestroy($target);
    imagedestroy($source);
    if ($saved) {
      if (strpos($path, sys_get_temp_dir()) === 0) {
        @unlink($path);
      }
      return $out;
    }
    @unlink($out);
  }

  return $path;
}

function rumble_workorders_unique_art_links(array $items): array {
  $unique = [];
  foreach ($items as $item) {
    $links = is_array($item['art_links'] ?? null) ? $item['art_links'] : [];
    $unique = rumble_workorders_merge_art_links($unique, $links);
  }
  return $unique;
}

function rumble_workorders_art_links_for_orders(array $orders): array {
  $links = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    $links = rumble_workorders_merge_art_links($links, rumble_workorders_art_links_for_order($order));
  }
  return $links;
}

function rumble_workorders_art_links_for_order(WC_Order $order): array {
  $links = [];

  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    $links = rumble_workorders_merge_art_links($links, rumble_workorders_art_links_from_item($item));
  }

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload) && !empty($payload['items']) && is_array($payload['items'])) {
    foreach ($payload['items'] as $raw_item) {
      if (!is_array($raw_item)) continue;
      $links = rumble_workorders_merge_art_links(
        $links,
        rumble_workorders_normalize_art_links($raw_item['art_links'] ?? '')
      );
    }
  }

  return $links;
}

function rumble_workorders_merge_art_links(array $base, array $next): array {
  $merged = [];
  foreach (array_merge($base, $next) as $link) {
    if (!is_array($link)) continue;
    $url = trim((string) ($link['url'] ?? ''));
    if ($url === '') continue;
    $drive_id = sanitize_text_field((string) ($link['drive_id'] ?? ''));
    $location = sanitize_key((string) ($link['location'] ?? ''));
    $key = strtolower($drive_id ?: $url).'|'.$location;
    $merged[$key] = [
      'url' => esc_url_raw($url),
      'drive_id' => $drive_id,
      'type' => sanitize_key((string) ($link['type'] ?? 'file')),
    ];
    if ($location !== '') $merged[$key]['location'] = $location;
  }
  return array_values($merged);
}

function rumble_workorders_art_link_key(array $link): string {
  $url = trim((string) ($link['url'] ?? ''));
  $drive_id = sanitize_text_field((string) ($link['drive_id'] ?? ''));
  return strtolower($drive_id !== '' ? $drive_id : $url);
}

function rumble_workorders_design_refs_for_art_links(array $art_links): array {
  $prepared = [];
  $index = 1;
  foreach ($art_links as $art) {
    if (!is_array($art)) continue;
    $art['design_ref'] = 'D'.$index;
    $prepared[] = $art;
    $index++;
  }
  return $prepared;
}

function rumble_workorders_design_ref_map(array $art_links): array {
  $map = [];
  foreach ($art_links as $art) {
    if (!is_array($art)) continue;
    $key = rumble_workorders_art_link_key($art);
    if ($key === '') continue;
    $map[$key] = trim((string) ($art['design_ref'] ?? ''));
  }
  return $map;
}

function rumble_workorders_items_with_design_refs(array $items, array $design_map): array {
  foreach ($items as &$item) {
    $refs = [];
    $art_links = is_array($item['art_links'] ?? null) ? $item['art_links'] : [];
    foreach ($art_links as $art) {
      if (!is_array($art)) continue;
      $key = rumble_workorders_art_link_key($art);
      $ref = $key !== '' ? trim((string) ($design_map[$key] ?? '')) : '';
      if ($ref !== '') {
        $refs[$ref] = $ref;
      }
    }
    $item['design_ref'] = implode(', ', array_values($refs));
  }
  unset($item);
  return $items;
}

function rumble_workorders_art_links_from_item(WC_Order_Item_Product $item): array {
  $raw = $item->get_meta('_rumble_art_links', true);
  if (empty($raw)) $raw = $item->get_meta('Art Links', true);
  if (empty($raw)) $raw = $item->get_meta('art_links', true);
  if (!empty($raw) && !$item->get_meta('_sunstreaker_front_art_url') && !$item->get_meta('_sunstreaker_back_art_url')) return rumble_workorders_normalize_art_links($raw);

  if (function_exists('rumble_wc_bridge_art_links')) {
    $links = rumble_wc_bridge_art_links($item);
    if (is_array($links) && $links) return $links;
  }

  foreach (['_sunstreaker_mockup_svg_url', '_sunstreaker_mockup_png_url', 'mockup_url', 'Mockup', '_mockup_image_url', '_frenzy_rendered_image_url', '_sunstreaker_preview_image_url', 'Variation Image URL', 'Product Image', 'product_image_full'] as $key) {
    $url = esc_url_raw(trim((string) $item->get_meta($key, true)));
    if ($url !== '') return rumble_workorders_normalize_art_links($url);
  }

  return [];
}

function rumble_workorders_normalize_art_links($raw): array {
  if (function_exists('rumble_new_order_art_links')) {
    return rumble_new_order_art_links($raw);
  }

  if (is_array($raw)) {
    $candidates = $raw;
  } else {
    $decoded = json_decode(stripslashes((string) $raw), true);
    $candidates = is_array($decoded) ? $decoded : preg_split('/[\r\n,]+/', (string) $raw);
  }

  $links = [];
  foreach ((array) $candidates as $candidate) {
    $url = is_array($candidate) ? ($candidate['url'] ?? '') : $candidate;
    $url = esc_url_raw(trim((string) $url));
    if ($url === '') continue;
    $drive_id = is_array($candidate) ? sanitize_text_field((string) ($candidate['drive_id'] ?? '')) : '';
    $links[] = [
      'url' => $url,
      'drive_id' => $drive_id,
      'type' => is_array($candidate) ? sanitize_key((string) ($candidate['type'] ?? 'file')) : 'file',
    ];
  }
  return $links;
}

function rumble_workorders_fetch_art_image(array $art): string {
  $result = rumble_workorders_fetch_art_image_result($art);
  return (string) ($result['path'] ?? '');
}

function rumble_workorders_fetch_art_image_result(array $art): array {
  if (!function_exists('wp_remote_get')) {
    return rumble_workorders_art_image_failure('WordPress HTTP is not available on this server.');
  }

  $type = sanitize_key((string) ($art['type'] ?? 'file'));
  if ($type === 'folder') {
    return rumble_workorders_art_image_failure(
      'Google Drive folder link provided.',
      'Rumble needs a direct image file link to place a mockup on the PDF. Open the folder, copy the specific mockup/design file link, and paste that file link into the design field.'
    );
  }

  $drive_id = sanitize_text_field((string) ($art['drive_id'] ?? ''));
  $source_urls = [];
  $headers = ['User-Agent' => 'Rumble Workorders'];
  $errors = [];

  $access_token = $drive_id !== '' ? rumble_workorders_google_drive_access_token() : '';
  if ($drive_id !== '' && $access_token === '' && !rumble_workorders_google_service_account_credentials()) {
    $errors[] = 'No Google Drive service account is configured, so private Drive files cannot be downloaded by the PDF generator.';
  }
  if ($access_token !== '') {
    $source_urls[] = [
      'url' => 'https://www.googleapis.com/drive/v3/files/'.rawurlencode($drive_id).'?alt=media&supportsAllDrives=true',
      'headers' => $headers + ['Authorization' => 'Bearer '.$access_token],
      'label' => 'Google Drive API download',
    ];
  }

  if ($drive_id !== '') {
    $source_urls[] = ['url' => 'https://drive.google.com/thumbnail?id='.rawurlencode($drive_id).'&sz=w1600', 'headers' => $headers, 'label' => 'Google Drive thumbnail'];
    $source_urls[] = ['url' => 'https://drive.google.com/uc?export=download&id='.rawurlencode($drive_id), 'headers' => $headers, 'label' => 'Google Drive direct download'];
  }
  if (!empty($art['url'])) $source_urls[] = ['url' => (string) $art['url'], 'headers' => $headers, 'label' => 'Original link'];

  $seen = [];
  foreach ($source_urls as $source) {
    $url = (string) ($source['url'] ?? '');
    if ($url === '' || isset($seen[$url])) continue;
    $seen[$url] = true;
    $label = (string) ($source['label'] ?? 'Design link');

    $response = wp_remote_get($url, [
      'timeout' => 20,
      'redirection' => 5,
      'headers' => $source['headers'] ?? $headers,
    ]);
    if (is_wp_error($response)) {
      $errors[] = $label.': '.$response->get_error_message();
      continue;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);
    $content_type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
    if ($code < 200 || $code >= 300) {
      $errors[] = $label.': HTTP '.$code.'.';
      continue;
    }
    if ($body === '') {
      $errors[] = $label.': empty response.';
      continue;
    }

    $extension = rumble_workorders_image_extension($body, $content_type);
    if ($extension === '') {
      $errors[] = $label.': response was not a supported image file'.($content_type ? ' ('.$content_type.')' : '').'.';
      continue;
    }

    $tmp = tempnam(sys_get_temp_dir(), 'rumble_art_');
    if ($tmp === false) {
      $errors[] = 'Server could not create a temporary file for the mockup image.';
      continue;
    }
    $path = $tmp.'.'.$extension;
    @rename($tmp, $path);
    if (file_put_contents($path, $body) === false) {
      @unlink($path);
      $errors[] = 'Server could not write the temporary mockup image file.';
      continue;
    }
    return ['path' => $path, 'title' => '', 'message' => ''];
  }

  return rumble_workorders_art_image_failure(
    'Design image could not be embedded.',
    rumble_workorders_art_image_failure_message($errors)
  );
}

function rumble_workorders_art_image_failure(string $title, string $message = ''): array {
  return [
    'path' => '',
    'title' => $title,
    'message' => $message,
  ];
}

function rumble_workorders_art_image_failure_message(array $errors): string {
  $errors = array_values(array_unique(array_filter(array_map('trim', $errors))));
  if (!$errors) {
    return 'Rumble could not download a supported mockup image. Use a direct link to a PNG, JPG, GIF, WebP, or SVG image and make sure the file is shared so the website can read it.';
  }

  $summary = implode("\n", array_slice($errors, 0, 3));
  return "Rumble could not download a supported mockup image.\n".$summary."\nUse a direct link to a PNG, JPG, GIF, WebP, or SVG image and make sure the file is shared so the website can read it.";
}

function rumble_workorders_image_extension(string $body, string $content_type): string {
  if (strpos($content_type, 'png') !== false || strncmp($body, "\x89PNG", 4) === 0) return 'png';
  if (strpos($content_type, 'gif') !== false || strncmp($body, 'GIF8', 4) === 0) return 'gif';
  if (strpos($content_type, 'webp') !== false || (strncmp($body, 'RIFF', 4) === 0 && substr($body, 8, 4) === 'WEBP')) return 'webp';
  if (strpos($content_type, 'jpeg') !== false || strpos($content_type, 'jpg') !== false || strncmp($body, "\xFF\xD8\xFF", 3) === 0) return 'jpg';
  if (strpos($content_type, 'svg') !== false || preg_match('/^\s*(?:<\?xml[^>]*>\s*)?<svg\b/i', $body)) return 'svg';
  return '';
}

function rumble_workorders_google_drive_access_token(): string {
  $credentials = rumble_workorders_google_service_account_credentials();
  if (!$credentials) return '';

  $cache_key = 'rumble_google_drive_access_token_' . md5((string) ($credentials['client_email'] ?? ''));
  $cached = get_transient($cache_key);
  if (is_string($cached) && $cached !== '') return $cached;

  $now = time();
  $header = ['alg' => 'RS256', 'typ' => 'JWT'];
  $claim = [
    'iss' => (string) $credentials['client_email'],
    'scope' => 'https://www.googleapis.com/auth/drive.readonly',
    'aud' => 'https://oauth2.googleapis.com/token',
    'iat' => $now,
    'exp' => $now + 3600,
  ];
  $unsigned = rumble_workorders_base64url_json($header) . '.' . rumble_workorders_base64url_json($claim);
  $signature = '';
  if (!openssl_sign($unsigned, $signature, (string) $credentials['private_key'], OPENSSL_ALGO_SHA256)) return '';
  $jwt = $unsigned . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

  $response = wp_remote_post('https://oauth2.googleapis.com/token', [
    'timeout' => 20,
    'body' => [
      'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
      'assertion' => $jwt,
    ],
  ]);
  if (is_wp_error($response)) return '';

  $code = (int) wp_remote_retrieve_response_code($response);
  $body = json_decode((string) wp_remote_retrieve_body($response), true);
  if ($code < 200 || $code >= 300 || !is_array($body) || empty($body['access_token'])) return '';

  $token = (string) $body['access_token'];
  set_transient($cache_key, $token, max(60, min(3300, absint($body['expires_in'] ?? 3600) - 120)));
  return $token;
}

function rumble_workorders_google_service_account_credentials(): array {
  $raw = '';
  if (defined('RUMBLE_GOOGLE_SERVICE_ACCOUNT_JSON')) {
    $raw = (string) RUMBLE_GOOGLE_SERVICE_ACCOUNT_JSON;
  } elseif (defined('RUMBLE_GOOGLE_SERVICE_ACCOUNT_FILE')) {
    $file = (string) RUMBLE_GOOGLE_SERVICE_ACCOUNT_FILE;
    if ($file !== '' && is_readable($file)) $raw = (string) file_get_contents($file);
  }

  if ($raw === '') return [];
  if (is_readable($raw)) $raw = (string) file_get_contents($raw);

  $credentials = json_decode($raw, true);
  if (!is_array($credentials)) return [];
  if (empty($credentials['client_email']) || empty($credentials['private_key'])) return [];
  return $credentials;
}

function rumble_workorders_base64url_json(array $value): string {
  return rtrim(strtr(base64_encode((string) wp_json_encode($value)), '+/', '-_'), '=');
}

function rumble_workorders_packing_size_qty(array $item){
  if (isset($item['size_breakdown']) && is_array($item['size_breakdown'])) {
    return array_map(function($qty){
      $qty = (int) $qty;
      return $qty > 0 ? (string) $qty : '';
    }, array_merge(['xs'=>0, 's'=>0, 'm'=>0, 'l'=>0, 'xl'=>0, 'other'=>0], $item['size_breakdown']));
  }

  $qty = (string) ($item['qty'] ?? '');
  $size = rumble_workorders_normalize_size_label((string) ($item['size'] ?? ''));
  $sizes = ['xs'=>'', 's'=>'', 'm'=>'', 'l'=>'', 'xl'=>'', 'other'=>''];
  if ($size === 'XS') {
    $sizes['xs'] = $qty;
  } elseif ($size === 'S') {
    $sizes['s'] = $qty;
  } elseif ($size === 'M') {
    $sizes['m'] = $qty;
  } elseif ($size === 'L') {
    $sizes['l'] = $qty;
  } elseif ($size === 'XL') {
    $sizes['xl'] = $qty;
  } elseif (rumble_workorders_size_larger_than_xl($size)) {
    $sizes['other'] = $qty;
  }
  return $sizes;
}

function rumble_workorders_size_breakdown(string $raw_size, int $qty){
  $breakdown = ['xs'=>0, 's'=>0, 'm'=>0, 'l'=>0, 'xl'=>0, 'other'=>0];
  $raw_size = trim($raw_size);
  if ($raw_size === '') return $breakdown;

  $matched = false;
  if (preg_match_all('/([A-Za-z0-9\-\s]+?)\s*[:xX-]\s*(\d+)/', $raw_size, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $match) {
      $bucket = rumble_workorders_size_bucket($match[1]);
      if ($bucket === '') continue;
      $breakdown[$bucket] += (int) $match[2];
      $matched = true;
    }
  }
  if ($matched) return $breakdown;

  $bucket = rumble_workorders_size_bucket($raw_size);
  if ($bucket !== '') $breakdown[$bucket] += $qty;
  return $breakdown;
}

function rumble_workorders_merge_size_breakdown(array $base, array $next){
  foreach (['xs', 's', 'm', 'l', 'xl', 'other'] as $key) {
    $base[$key] = (int) ($base[$key] ?? 0) + (int) ($next[$key] ?? 0);
  }
  return $base;
}

function rumble_workorders_size_bucket(string $size){
  $size = rumble_workorders_normalize_size_label($size);
  if ($size === 'XS') return 'xs';
  if ($size === 'S') return 's';
  if ($size === 'M') return 'm';
  if ($size === 'L') return 'l';
  if ($size === 'XL') return 'xl';
  if ($size === 'OTHER' || rumble_workorders_size_larger_than_xl($size)) return 'other';
  return '';
}

function rumble_workorders_normalize_size_label(string $size){
  $size = strtoupper(trim($size));
  $size = preg_replace('/\s+/', '', $size);
  $size = str_replace(['X-LARGE', 'XLARGE', 'EXTRALARGE'], 'XL', $size);
  if (preg_match('/^([2-9])X$/', $size, $match)) return $match[1].'XL';
  if (preg_match('/^X{2,}$/', $size)) return strlen($size).'XL';
  $aliases = [
    'SMALL' => 'S',
    'MEDIUM' => 'M',
    'LARGE' => 'L',
  ];
  if (isset($aliases[$size])) return $aliases[$size];
  return $size;
}

function rumble_workorders_size_larger_than_xl(string $size){
  if ($size === '') return false;
  if (in_array($size, ['XXL', '2XL', 'XXXL', '3XL', 'XXXXL', '4XL', '5XL', '6XL'], true)) return true;
  if (preg_match('/^([2-9])X?L$/', $size)) return true;
  if (preg_match('/^([2-9])X$/', $size)) return true;
  if (preg_match('/^X{2,}L$/', $size)) return true;
  return false;
}

function rumble_workorders_render_quality_check(TCPDF $pdf){
  rumble_workorders_ensure_space($pdf, 42);
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Quantity/Quality Check', 0, 1, 'L');
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $cols = [
    'check' => $available * .58,
    'date' => $available * .21,
    'initials' => $available * .21,
  ];

  $pdf->SetFont('helvetica', 'B', 8);
  $pdf->Cell($cols['check'], 7, 'Check', 1, 0, 'L');
  $pdf->Cell($cols['date'], 7, 'Date', 1, 0, 'C');
  $pdf->Cell($cols['initials'], 7, 'Initials', 1, 1, 'C');

  $pdf->SetFont('helvetica', '', 8);
  foreach (['Quantity Crosscheck', 'Receiving Check', 'Production Check', 'Shipping Check'] as $label) {
    $pdf->Cell($cols['check'], 9, $label, 1, 0, 'L');
    $pdf->Cell($cols['date'], 9, '', 1, 0, 'C');
    $pdf->Cell($cols['initials'], 9, '', 1, 1, 'C');
  }
}

function rumble_workorders_render_internal_step_checks(TCPDF $pdf, array $prefill = []){
  rumble_workorders_ensure_space($pdf, 48);
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Internal Step Checks', 0, 1, 'L');
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $cols = [
    'process' => $available * .58,
    'date' => $available * .21,
    'initials' => $available * .21,
  ];

  $pdf->SetFont('helvetica', 'B', 8);
  $pdf->Cell($cols['process'], 7, 'Process', 1, 0, 'L');
  $pdf->Cell($cols['date'], 7, 'Date', 1, 0, 'C');
  $pdf->Cell($cols['initials'], 7, 'Initials', 1, 1, 'C');

  $pdf->SetFont('helvetica', '', 8);
  foreach ([
    'Goods put in vendor carts',
    'Cart crossed checked',
    'Goods ordered',
    'Invoiced',
    'Customer contacted for pickup of goods shipped',
  ] as $label) {
    $row = is_array($prefill[$label] ?? null) ? $prefill[$label] : [];
    $pdf->Cell($cols['process'], 9, $label, 1, 0, 'L');
    $pdf->Cell($cols['date'], 9, rumble_workorders_pdf_text((string) ($row['date'] ?? '')), 1, 0, 'C');
    $pdf->Cell($cols['initials'], 9, rumble_workorders_pdf_text((string) ($row['initials'] ?? '')), 1, 1, 'C');
  }
}

function rumble_workorders_internal_step_checks_for_orders(array $orders): array {
  $steps = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    $order_steps = rumble_workorders_internal_step_checks_for_order($order);
    foreach ($order_steps as $label => $row) {
      if (!isset($steps[$label])) {
        $steps[$label] = $row;
        continue;
      }
      if (
        (string) ($steps[$label]['date'] ?? '') !== (string) ($row['date'] ?? '') ||
        (string) ($steps[$label]['initials'] ?? '') !== (string) ($row['initials'] ?? '')
      ) {
        $steps[$label] = ['date' => '', 'initials' => ''];
      }
    }
  }
  return $steps;
}

function rumble_workorders_internal_step_checks_for_order(WC_Order $order): array {
  $steps = [];
  $invoiced = rumble_workorders_invoiced_step_from_order($order);
  $use_invoiced_for_purchasing = $order->get_status() === 'on-order' && $invoiced;

  if ($use_invoiced_for_purchasing) {
    $steps['Goods put in vendor carts'] = $invoiced;
    $steps['Cart crossed checked'] = $invoiced;
    $steps['Goods ordered'] = $invoiced;
  }

  $cart = rumble_workorders_cart_step_from_order($order);
  if ($cart && !$use_invoiced_for_purchasing) $steps['Goods put in vendor carts'] = $cart;

  $ordered = rumble_workorders_ordered_step_from_order($order);
  if ($ordered && !$use_invoiced_for_purchasing) {
    $steps['Cart crossed checked'] = $ordered;
    $steps['Goods ordered'] = $ordered;
  }

  if ($invoiced) $steps['Invoiced'] = $invoiced;

  return $steps;
}

function rumble_workorders_cart_step_from_order(WC_Order $order): array {
  $explicit = rumble_workorders_step_from_order_meta($order, '_rumble_goods_in_vendor_carts_at', '_rumble_goods_in_vendor_carts_by');
  if ($explicit) return $explicit;

  $po = rumble_workorders_first_purchase_order_for_order($order);
  if (!$po instanceof WP_Post) return [];

  $date = get_post_meta($po->ID, '_po_date', true);
  if (!$date && !empty($po->post_date)) $date = $po->post_date;
  return rumble_workorders_step_row($date, rumble_workorders_user_first_name((int) $po->post_author));
}

function rumble_workorders_ordered_step_from_order(WC_Order $order): array {
  $explicit = rumble_workorders_step_from_order_meta($order, '_rumble_goods_ordered_at', '_rumble_goods_ordered_by');
  if ($explicit) return $explicit;

  $raw = get_post_meta($order->get_id(), 'traxs_po_ordered', true);
  $data = is_string($raw) && $raw !== '' ? json_decode(wp_unslash($raw), true) : [];
  if (is_array($data) && !empty($data['ordered_at'])) {
    $name = (string) ($data['ordered_by'] ?? '');
    if ($name === '' && !empty($data['ordered_by_user_id'])) {
      $name = rumble_workorders_user_first_name((int) $data['ordered_by_user_id']);
    }
    if ($name === '') {
      $po = rumble_workorders_first_purchase_order_for_order($order, true);
      if ($po instanceof WP_Post) {
        $name = rumble_workorders_user_first_name((int) get_post_meta($po->ID, '_ordered_by_user_id', true))
          ?: rumble_workorders_user_first_name((int) $po->post_author);
      }
    }
    return rumble_workorders_step_row((string) $data['ordered_at'], $name);
  }

  $po = rumble_workorders_first_purchase_order_for_order($order, true);
  if (!$po instanceof WP_Post) return [];

  return rumble_workorders_step_row(
    get_post_meta($po->ID, '_ordered_at', true),
    rumble_workorders_user_first_name((int) get_post_meta($po->ID, '_ordered_by_user_id', true))
      ?: rumble_workorders_user_first_name((int) $po->post_author)
  );
}

function rumble_workorders_invoiced_step_from_order(WC_Order $order): array {
  $explicit = rumble_workorders_step_from_order_meta($order, '_rumble_invoiced_at', '_rumble_invoiced_by');
  if ($explicit) return $explicit;

  if (defined('RUMBLE_FB_INVOICE_META') && (string) $order->get_meta(RUMBLE_FB_INVOICE_META) !== '') {
    $status_row = rumble_workorders_status_history_step($order, 'pending', 'waiting-payment');
    if (!$status_row) $status_row = rumble_workorders_status_history_step($order, 'pending', 'on-hold');
    if ($status_row) return $status_row;
    $invoicer = function_exists('rumble_setting_employee_name') ? rumble_setting_employee_name('invoice_assignee', 'Eric') : 'Eric';
    return rumble_workorders_step_row($order->get_date_modified() ? $order->get_date_modified()->date_i18n('Y-m-d H:i:s') : '', $invoicer);
  }

  return rumble_workorders_status_history_step($order, '', 'pending');
}

function rumble_workorders_step_from_order_meta(WC_Order $order, string $date_key, string $user_key): array {
  $date = (string) $order->get_meta($date_key);
  if ($date === '') return [];
  $user = (string) $order->get_meta($user_key);
  if ($user !== '' && ctype_digit($user)) $user = rumble_workorders_user_first_name((int) $user);
  return rumble_workorders_step_row($date, $user);
}

function rumble_workorders_status_history_step(WC_Order $order, string $from, string $to): array {
  $history = $order->get_meta('_rumble_status_history');
  if (!is_array($history)) return [];
  for ($i = count($history) - 1; $i >= 0; $i--) {
    $row = is_array($history[$i] ?? null) ? $history[$i] : [];
    if ($to !== '' && sanitize_key((string) ($row['to'] ?? '')) !== $to) continue;
    if ($from !== '' && sanitize_key((string) ($row['from'] ?? '')) !== $from) continue;
    return rumble_workorders_step_row((string) ($row['at'] ?? ''), rumble_workorders_user_first_name((int) ($row['user_id'] ?? 0)));
  }
  return [];
}

function rumble_workorders_first_purchase_order_for_order(WC_Order $order, bool $ordered_only = false) {
  $query = [
    'post_type' => 'eject_po',
    'post_status' => ['draft', 'publish'],
    'posts_per_page' => 1,
    'orderby' => 'date',
    'order' => 'ASC',
    'meta_query' => [
      [
        'relation' => 'OR',
        [
          'key' => '_order_ids',
          'value' => 'i:'.$order->get_id().';',
          'compare' => 'LIKE',
        ],
        [
          'key' => '_order_ids',
          'value' => '"'.$order->get_id().'"',
          'compare' => 'LIKE',
        ],
      ],
    ],
  ];
  if ($ordered_only) {
    $query['meta_query'][] = [
      'key' => '_ordered',
      'value' => '1',
      'compare' => '=',
    ];
  }
  $posts = get_posts($query);
  return $posts[0] ?? null;
}

function rumble_workorders_step_row($date, string $name): array {
  $date = rumble_workorders_format_step_date($date);
  if ($date === '') return [];
  return [
    'date' => $date,
    'initials' => $name,
  ];
}

function rumble_workorders_format_step_date($date): string {
  if ($date instanceof WC_DateTime) return $date->date_i18n(get_option('date_format'));
  if (is_numeric($date)) return date_i18n(get_option('date_format'), (int) $date);
  $date = trim((string) $date);
  if ($date === '') return '';
  $timestamp = strtotime($date);
  return $timestamp ? date_i18n(get_option('date_format'), $timestamp) : $date;
}

function rumble_workorders_user_first_name(int $user_id): string {
  if ($user_id <= 0) return '';
  $user = get_userdata($user_id);
  if (!$user) return '';
  $first = rumble_clean(get_user_meta($user_id, 'first_name', true));
  return $first ?: rumble_clean($user->display_name ?: $user->user_login);
}

function rumble_workorders_render_blank_body(TCPDF $pdf){
  $pdf->SetFont('helvetica', 'B', 9);
  $labels = ['Customer', 'Due Date', 'Production', 'Design Location', 'Garment / Item', 'Color', 'Sizes / Qty', 'Notes'];
  foreach ($labels as $label) {
    rumble_workorders_ensure_space($pdf, 16);
    $pdf->Cell(38, 12, $label, 1, 0, 'L');
    $pdf->Cell(0, 12, '', 1, 1, 'L');
  }
}

function rumble_workorders_ensure_space(TCPDF $pdf, float $height){
  if ($pdf->GetY() + $height > $pdf->getPageHeight() - 18) {
    $pdf->AddPage();
  }
}

function rumble_workorders_pdf_text(string $value){
  $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $value = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $value);
  return trim((string) preg_replace('/[^\S\n]+/u', ' ', $value));
}

function rumble_workorders_date_range(array $dates){
  $dates = array_values(array_unique(array_filter($dates)));
  if (!$dates) return '';
  return count($dates) === 1 ? $dates[0] : $dates[0].' - '.end($dates);
}

function rumble_workorders_text_range(array $values): string {
  $values = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $values)))));
  if (!$values) return '';
  return count($values) === 1 ? $values[0] : implode(', ', $values);
}

function rumble_workorders_format_date($date): string {
  if ($date instanceof WC_DateTime) return $date->date_i18n(get_option('date_format'));
  if (is_numeric($date)) return date_i18n(get_option('date_format'), (int) $date);
  $date = trim((string) $date);
  if ($date === '') return '';
  $timestamp = strtotime($date);
  return $timestamp ? date_i18n(get_option('date_format'), $timestamp) : $date;
}

function rumble_workorders_order_numbers(array $orders){
  $numbers = [];
  foreach ($orders as $order) {
    if ($order instanceof WC_Order) $numbers[] = (string) $order->get_order_number();
  }
  $lines = [];
  foreach (array_chunk($numbers, 8) as $chunk) $lines[] = implode(', ', $chunk);
  return implode("\n", $lines);
}

function rumble_workorders_render_separator(TCPDF $pdf, float $width, string $description): void {
  $text = rumble_workorders_pdf_text($description);
  $pdf->SetFont('helvetica', 'B', 8);
  $height = max(8, $pdf->getStringHeight($width, $text) + 3);
  rumble_workorders_ensure_space($pdf, $height + 10);
  $pdf->MultiCell($width, $height, $text, 'TB', 'L', false, 1);
  $pdf->SetFont('helvetica', '', 7);
}
