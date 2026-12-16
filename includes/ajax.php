<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/email-recipients.php';

add_action('wp_ajax_rumble_save_quote', 'rumble_handle_save_quote');
add_action('wp_ajax_rumble_save_new_order', 'rumble_handle_save_new_order');
add_action('wp_ajax_rumble_search', 'rumble_handle_search');
add_action('wp_ajax_rumble_completed_order_search', 'rumble_handle_completed_order_search');
add_action('wp_ajax_rumble_customer_lookup', 'rumble_handle_customer_lookup');
add_action('wp_ajax_rumble_add_order_note', 'rumble_handle_add_order_note');
add_action('wp_ajax_rumble_save_todo_task', 'rumble_handle_save_todo_task');
add_action('wp_ajax_rumble_complete_todo_task', 'rumble_handle_complete_todo_task');
add_action('wp_ajax_rumble_update_order_status', 'rumble_handle_update_order_status');
add_action('wp_ajax_rumble_update_order_timeline', 'rumble_handle_update_order_timeline');
add_action('wp_ajax_rumble_update_production_date', 'rumble_handle_update_production_date');
add_action('wp_ajax_rumble_consolidate_sizes', 'rumble_handle_consolidate_sizes');
add_action('init', 'rumble_backfill_todo_completion_task_notes', 50);

function rumble_consolidate_size_columns($group){
  return $group === 'youth'
    ? ['XS', 'S', 'M', 'L', 'XL']
    : ['NB', '06M', '6M', '12M', '18M', '24M', '2T', '3T', '4T', '5T', '6T', 'XS', 'S', 'M', 'L', 'XL', '2XL', '3XL', '4XL', '5XL', '6XL', 'XLT', '2XLT', '3XLT', '4XLT', '5XLT', '6XLT', '???'];
}

function rumble_consolidate_empty_counts($group){
  return array_fill_keys(rumble_consolidate_size_columns($group), 0);
}

function rumble_consolidate_group_from_text($value){
  $text = strtolower((string) $value);
  if (preg_match('/\b(youth|youths|kid|kids)\b/', $text)) return 'youth';
  if (preg_match('/\b(adult|mens|men|womens|women|unisex)\b/', $text)) return 'adult';
  return '';
}

function rumble_consolidate_normalize_size($value){
  $value = strtoupper(trim((string) $value));
  if ($value === '') return '';
  if ($value === '???' || strtoupper($value) === 'UNKNOWN') return '???';
  $value = preg_replace('/\b(ADULT|MENS|MEN|WOMENS|WOMEN|UNISEX|YOUTH|YOUTHS|KID|KIDS)\b/i', '', $value);
  $value = str_replace(['-', '_', '.'], ' ', $value);
  $compact = preg_replace('/\s+/', '', strtoupper(trim($value)));
  if ($compact === '') return '';

  $aliases = [
    'EXTRASMALL' => 'XS',
    'XSMALL' => 'XS',
    'YXS' => 'XS',
    'SMALL' => 'S',
    'SM' => 'S',
    'YS' => 'S',
    'MEDIUM' => 'M',
    'MED' => 'M',
    'YM' => 'M',
    'LARGE' => 'L',
    'LG' => 'L',
    'YL' => 'L',
    'EXTRALARGE' => 'XL',
    'XLARGE' => 'XL',
    'YXL' => 'XL',
    'XXL' => '2XL',
    'XXXL' => '3XL',
    'XXXXL' => '4XL',
    'XXXXXL' => '5XL',
    'XXXXXXL' => '6XL',
    '2X' => '2XL',
    '3X' => '3XL',
    '4X' => '4XL',
    '5X' => '5XL',
    '6X' => '6XL',
    'NEWBORN' => 'NB',
    '0-6M' => '06M',
    '0 6M' => '06M',
    '0/6M' => '06M',
    '06MO' => '06M',
    '6MO' => '6M',
    '12MO' => '12M',
    '18MO' => '18M',
    '24MO' => '24M',
    'XLTALL' => 'XLT',
    '2XLTALL' => '2XLT',
    '3XLTALL' => '3XLT',
    '4XLTALL' => '4XLT',
    '5XLTALL' => '5XLT',
    '6XLTALL' => '6XLT',
  ];
  if (isset($aliases[$compact])) return $aliases[$compact];
  if (preg_match('/^[2-6]XL$/', $compact) || preg_match('/^[2-6]?XLT$/', $compact)) return $compact;
  if (preg_match('/^[2-6]T$/', $compact)) return $compact;
  if (preg_match('/^(?:0?6|12|18|24)M$/', $compact)) return $compact === '06M' || $compact === '6M' ? $compact : $compact;
  if ($compact === 'NB') return 'NB';
  if (in_array($compact, ['XS', 'S', 'M', 'L', 'XL'], true)) return $compact;
  if ($compact === '???' || $compact === 'UNKNOWN') return '???';
  return '';
}

function rumble_consolidate_add_size_qty(&$adult, &$youth, $raw_size, $qty, $group_hint = ''){
  $size = rumble_consolidate_normalize_size($raw_size);
  $qty = max(0, absint($qty));
  if ($size === '' || $qty < 1) return;

  $group = $group_hint ?: rumble_consolidate_group_from_text($raw_size);
  if ($group === 'youth' && array_key_exists($size, $youth)) {
    $youth[$size] += $qty;
    return;
  }
  if (array_key_exists($size, $adult)) $adult[$size] += $qty;
}

function rumble_consolidate_parse_size_qty_text($text){
  $pairs = [];
  $parts = preg_split('/[,;\n\r]+/', (string) $text);
  foreach ($parts as $part) {
    $part = trim($part);
    if ($part === '') continue;

    if (preg_match('/^(.+?)\s*(?::|=|\s+x\s+|\s+-\s+)\s*(\d+)\s*$/i', $part, $match)) {
      $pairs[] = [
        'size' => trim($match[1]),
        'qty' => absint($match[2]),
        'group' => rumble_consolidate_group_from_text($match[1]),
      ];
      continue;
    }
    if (preg_match('/^(\d+)\s+(.+)$/', $part, $match)) {
      $pairs[] = [
        'size' => trim($match[2]),
        'qty' => absint($match[1]),
        'group' => rumble_consolidate_group_from_text($match[2]),
      ];
    }
  }
  return $pairs;
}

function rumble_consolidate_other_size_labels(){
  return ['6XLT', '6 XLT', '5XLT', '5 XLT', '4XLT', '4 XLT', '3XLT', '3 XLT', '2XLT', '2 XLT', 'XLT', '24MO', '24M', '18MO', '18M', '12MO', '12M', '0-6M', '0 6M', '0/6M', '06MO', '06M', '6MO', '6M', '6XL', '6 XL', '5XL', '5 XL', '4XL', '4 XL', '3XL', '3 XL', '2XL', '2 XL', '6X', '6 X', '5X', '5 X', '4X', '4 X', '3X', '3 X', '2X', '2 X', '6T', '6 T', '5T', '5 T', '4T', '4 T', '3T', '3 T', '2T', '2 T', 'NEWBORN', 'NB', 'YXL', 'YL', 'YM', 'YS', 'YXS', 'XS'];
}

function rumble_consolidate_parse_other_size_qty_text($text, $fallback_qty = 0){
  $text = (string) $text;
  if (trim($text) === '') return [];

  $label_pattern = implode('|', array_map(function($label){
    return preg_quote($label, '/');
  }, rumble_consolidate_other_size_labels()));

  $pairs = [];
  if (preg_match_all('/\b('.$label_pattern.')\b\s*(?::|=|\s+x\s+|\s+-\s+|\s+)\s*(\d+)\b/i', $text, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $match) {
      $pairs[] = [
        'size' => $match[1],
        'qty' => absint($match[2]),
        'group' => rumble_consolidate_group_from_text($match[1]),
      ];
    }
  }
  if (preg_match_all('/\b(\d+)\s*(?:x\s*)?('.$label_pattern.')\b/i', $text, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $match) {
      $pairs[] = [
        'size' => $match[2],
        'qty' => absint($match[1]),
        'group' => rumble_consolidate_group_from_text($match[2]),
      ];
    }
  }
  if ($pairs) return $pairs;

  $fallback_qty = absint($fallback_qty);
  if ($fallback_qty < 1) return [];

  if (preg_match_all('/\b('.$label_pattern.')\b/i', $text, $matches)) {
    $sizes = array_values(array_unique(array_map('rumble_consolidate_normalize_size', $matches[1])));
    $sizes = array_values(array_filter($sizes));
    if (count($sizes) === 1) {
      return [[
        'size' => $sizes[0],
        'qty' => $fallback_qty,
        'group' => rumble_consolidate_group_from_text($sizes[0]),
      ]];
    }
    if (count($sizes) === $fallback_qty) {
      return array_map(function($size){
        return [
          'size' => $size,
          'qty' => 1,
          'group' => rumble_consolidate_group_from_text($size),
        ];
      }, $sizes);
    }
  }

  return [];
}

function rumble_consolidate_printout_has_quantity(array $printout){
  $adult_total = array_sum(array_map('absint', $printout['adult'] ?? []));
  $youth_total = array_sum(array_map('absint', $printout['youth'] ?? []));
  return ($adult_total + $youth_total) > 0;
}

function rumble_consolidate_item_fields($item){
  $vendor = trim((string) $item->get_meta('Vendor', true));
  $vendor_code = trim((string) ($item->get_meta('Vendor Code', true) ?: $item->get_meta('vendor_code', true)));
  $item_code = trim((string) ($item->get_meta('Item Code', true) ?: $item->get_meta('Vendor Item', true)));
  if ($vendor_code !== '' && preg_match('/^([^()]+)\(([^)]+)\)/', $vendor_code, $match)) {
    if ($vendor === '') $vendor = trim($match[1]);
    if ($item_code === '') $item_code = trim($match[2]);
  }

  return [
    'vendor' => $vendor,
    'vendor_code' => $vendor_code,
    'item_code' => $item_code,
    'color' => trim((string) $item->get_meta('Color', true)),
  ];
}

function rumble_consolidate_printout_key(array $printout){
  $parts = [
    strtolower(trim((string) ($printout['vendor'] ?? ''))),
    strtolower(trim((string) (($printout['item_code'] ?? '') ?: ($printout['vendor_code'] ?? '') ?: ($printout['title'] ?? '')))),
    strtolower(trim((string) ($printout['color'] ?? ''))),
  ];
  return implode('|', $parts);
}

function rumble_consolidate_merge_counts(array $base, array $incoming){
  foreach ($incoming as $size => $qty) {
    $base[$size] = absint($base[$size] ?? 0) + absint($qty);
  }
  return $base;
}

function rumble_consolidate_merge_printout(array $base, array $incoming){
  $base['adult'] = rumble_consolidate_merge_counts($base['adult'] ?? [], $incoming['adult'] ?? []);
  $base['youth'] = rumble_consolidate_merge_counts($base['youth'] ?? [], $incoming['youth'] ?? []);
  $base['item_ids'] = array_values(array_unique(array_merge((array) ($base['item_ids'] ?? []), (array) ($incoming['item_ids'] ?? []))));
  $base['details'] = array_values(array_unique(array_merge((array) ($base['details'] ?? []), (array) ($incoming['details'] ?? []))));
  return $base;
}

function rumble_consolidate_line_item_printout($item){
  $adult = rumble_consolidate_empty_counts('adult');
  $youth = rumble_consolidate_empty_counts('youth');
  $parsed = false;
  $description_text = trim((string) ($item->get_meta('Description', true) ?: $item->get_name()));

  $sizes_meta = $item->get_meta('Sizes', true);
  if ($sizes_meta !== '') {
    foreach (rumble_consolidate_parse_size_qty_text($sizes_meta) as $pair) {
      if (strcasecmp(rumble_clean($pair['size']), 'Other') === 0) {
        $other_pairs = rumble_consolidate_parse_other_size_qty_text($description_text, $pair['qty']);
        $mapped_qty = 0;
        foreach ($other_pairs as $other_pair) {
          rumble_consolidate_add_size_qty($adult, $youth, $other_pair['size'], $other_pair['qty'], $other_pair['group']);
          $mapped_qty += absint($other_pair['qty']);
        }
        $unmapped_qty = absint($pair['qty']) - $mapped_qty;
        if ($unmapped_qty > 0) {
          rumble_consolidate_add_size_qty($adult, $youth, '???', $unmapped_qty, 'adult');
        }
      } else {
        rumble_consolidate_add_size_qty($adult, $youth, $pair['size'], $pair['qty'], $pair['group']);
      }
      $parsed = true;
    }
  }

  if (!$parsed) {
    foreach (['adult', 'youth'] as $group) {
      foreach (rumble_consolidate_size_columns($group) as $size) {
        $keys = $group === 'youth'
          ? [ucfirst($group) . ' ' . $size, $group . '_' . strtolower($size)]
          : [$size, strtolower($size), ucfirst(strtolower($size)), ucfirst($group) . ' ' . $size, $group . '_' . strtolower($size)];
        foreach ($keys as $key) {
          $qty = $item->get_meta($key, true);
          if ($qty === '' || !is_numeric($qty)) continue;
          rumble_consolidate_add_size_qty($adult, $youth, $size, $qty, $group);
          $parsed = true;
          break;
        }
      }
    }
  }

  if (!$parsed) {
    foreach (['Size', 'size', 'attribute_pa_size', 'pa_size', 'Variation Size'] as $key) {
      $size = $item->get_meta($key, true);
      if ($size === '') continue;
      rumble_consolidate_add_size_qty($adult, $youth, $size, $item->get_quantity(), rumble_consolidate_group_from_text($size));
      $parsed = true;
      break;
    }
  }

  // Preserve the purchasing total when an imported line has no usable size.
  // The visible placeholder makes the missing source data actionable.
  if (!$parsed) {
    rumble_consolidate_add_size_qty($adult, $youth, '???', $item->get_quantity(), 'adult');
  }

  // The purchasing sheet must always reconcile to WooCommerce's item total.
  // Keep usable size data for shortages, but flag an over-specified line as
  // unknown instead of displaying a misleading breakdown.
  $ordered_qty = max(0, (int) $item->get_quantity());
  $parsed_qty = array_sum($adult) + array_sum($youth);
  if ($parsed_qty < $ordered_qty) {
    rumble_consolidate_add_size_qty($adult, $youth, '???', $ordered_qty - $parsed_qty, 'adult');
  } elseif ($parsed_qty > $ordered_qty) {
    $adult = rumble_consolidate_empty_counts('adult');
    $youth = rumble_consolidate_empty_counts('youth');
    rumble_consolidate_add_size_qty($adult, $youth, '???', $ordered_qty, 'adult');
  }

  $fields = rumble_consolidate_item_fields($item);
  $details = [];
  $vendor_label = trim(preg_replace('/\([^)]*\).*$/', '', $fields['vendor_code']));
  if ($vendor_label !== '') $details[] = 'Vendor:'.$vendor_label;
  if ($fields['item_code'] !== '') $details[] = 'Item Code: '.$fields['item_code'];
  if ($fields['color'] !== '') $details[] = 'Color: '.$fields['color'];
  $title = trim(($fields['item_code'] ?: $item->get_name()).($fields['color'] !== '' ? ' '.$fields['color'] : ''));

  return [
    'item_id' => $item->get_id(),
    'item_ids' => [$item->get_id()],
    'title' => $title ?: $item->get_name(),
    'details' => $details,
    'vendor' => $fields['vendor'],
    'vendor_code' => $fields['vendor_code'],
    'item_code' => $fields['item_code'],
    'color' => $fields['color'],
    'adult' => $adult,
    'youth' => $youth,
  ];
}

function rumble_consolidate_sizes_for_order(WC_Order $order){
  $printouts = [];
  // Purchasing follows the saved production order, including substitutions.
  // Original customer orders retain what was ordered before those corrections.
  foreach ($order->get_items('line_item') as $item) {
    if (rumble_is_separator($item)) continue;
    $printout = rumble_consolidate_line_item_printout($item);
    if (!rumble_consolidate_printout_has_quantity($printout)) continue;
    $key = rumble_consolidate_printout_key($printout);
    if (isset($printouts[$key])) {
      $printouts[$key] = rumble_consolidate_merge_printout($printouts[$key], $printout);
      continue;
    }
    $printouts[$key] = $printout;
  }
  $printouts = array_values($printouts);
  usort($printouts, function($a, $b){
    $item_compare = strnatcasecmp((string) ($a['item_code'] ?? ''), (string) ($b['item_code'] ?? ''));
    if ($item_compare !== 0) return $item_compare;
    return strnatcasecmp((string) ($a['color'] ?? ''), (string) ($b['color'] ?? ''));
  });
  return $printouts;
}

function rumble_handle_consolidate_sizes(){
  check_ajax_referer('rumble', 'nonce');
  if (!function_exists('rumble_purchasing_current_user_is_eric') || !rumble_purchasing_current_user_is_eric()) {
    wp_send_json_error(['message' => 'Unauthorized'], 403);
  }
  if (!function_exists('wc_get_order')) wp_send_json_error(['message' => 'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order) wp_send_json_error(['message' => 'Order not found.'], 404);

  $status = preg_replace('/^wc-/', '', sanitize_key($order->get_status()));
  if ($status !== 'on-hold') {
    wp_send_json_error(['message' => 'Consolidate Sizes is only available for Order Goods orders.'], 400);
  }

  $printouts = rumble_consolidate_sizes_for_order($order);
  if (function_exists('rumble_log_event')) {
    rumble_log_event('consolidate_sizes', 'Consolidated sizes for order #'.$order->get_order_number().'.', [
      'object_type' => 'order',
      'object_id' => $order->get_id(),
      'details' => [
        'line_items' => count($printouts),
      ],
    ]);
  }

  wp_send_json_success([
    'order_id' => $order->get_id(),
    'order_number' => $order->get_order_number(),
    'printouts' => $printouts,
  ]);
}

function rumble_handle_save_quote(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  $raw = $_POST['payload'] ?? '';
  $payload = json_decode(stripslashes($raw), true);
  if (!$payload || empty($payload['items'])) wp_send_json_error(['message'=>'Missing data'], 400);

  $cust = array_map('rumble_clean', [
    'first_name'=>$payload['customer']['first_name'] ?? '',
    'last_name'=>$payload['customer']['last_name'] ?? '',
    'phone'=>$payload['customer']['phone'] ?? '',
    'email'=>$payload['customer']['email'] ?? '',
    'company'=>$payload['customer']['company'] ?? '',
  ]);
  $emails = rumble_email_addresses($cust['email']);
  if (!$emails) wp_send_json_error(['message'=>'Valid email addresses separated by commas are required'], 400);
  $cust['email'] = $emails[0];
  $cust['emails'] = implode(', ', $emails);

  $user = get_user_by('email', $cust['email']);
  if (!$user){
    $user_id = wp_insert_user([
      'user_login' => sanitize_user($cust['email']),
      'user_email' => $cust['email'],
      'first_name' => $cust['first_name'],
      'last_name'  => $cust['last_name'],
      'role'       => 'customer',
      'user_pass'  => wp_generate_password(),
    ]);
    if (is_wp_error($user_id)) wp_send_json_error(['message'=>'User creation failed'], 500);
    $user = get_user_by('id', $user_id);
  }
  $items = [];
  foreach ($payload['items'] as $item){
    $items[] = [
      'product_id' => isset($item['product_id']) ? intval($item['product_id']) : 0,
      'title' => rumble_clean($item['title'] ?? ''),
      'price' => floatval($item['price'] ?? 0),
      'taxable' => $item['taxable']==='none' ? 'none' : 'taxable',
      'colors' => array_filter(array_map('rumble_clean', explode(',', $item['colors'] ?? ''))),
      'sizes' => array_filter(array_map('rumble_clean', explode(',', $item['sizes'] ?? ''))),
      'quantities' => rumble_parse_pairs($item['quantities'] ?? ''),
      'vendor_codes' => array_filter(array_map('rumble_clean', explode("\n", $item['vendor_codes'] ?? ''))),
      'production' => rumble_clean($item['production'] ?? ''),
      'locations' => array_filter(array_map('rumble_clean', explode(',', $item['locations'] ?? ''))),
      'notes' => rumble_clean($item['notes'] ?? ''),
    ];
  }

  $data = [
    'customer' => $cust,
    'billing' => array_map('rumble_clean', $payload['billing'] ?? []),
    'shipping' => array_map('rumble_clean', $payload['shipping'] ?? []),
    'items' => $items,
    'token' => wp_generate_password(20, false),
    'expires' => time() + DAY_IN_SECONDS * 30,
    'user_id' => $user->ID,
    'status' => 'pending',
    'quote_sent_by' => function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name(rumble_current_user_first_name()) : rumble_current_user_first_name(),
  ];
  $data['billing']['first_name'] = $cust['first_name'];
  $data['billing']['last_name'] = $cust['last_name'];
  $data['billing']['company'] = $cust['company'];
  $data['billing']['phone'] = $cust['phone'];
  $data['billing']['email'] = $cust['email'];
  $data['shipping']['first_name'] = $cust['first_name'];
  $data['shipping']['last_name'] = $cust['last_name'];
  $data['shipping']['company'] = $cust['company'];
  $data['shipping']['phone'] = $cust['phone'];
  $data['shipping']['email'] = $cust['email'];

  $title = trim(($cust['company'] ?: 'Quote').' - '.$cust['first_name'].' '.$cust['last_name']);
  $post_id = wp_insert_post([
    'post_type' => 'rumble_quote',
    'post_status' => 'publish',
    'post_title' => $title,
  ], true);
  if (is_wp_error($post_id)) wp_send_json_error(['message'=>'Unable to save quote'], 500);

  update_post_meta($post_id, '_rumble', $data);
  update_post_meta($post_id, '_rumble_token', $data['token']);
  $mail_result = rumble_mail_send_result(function() use ($post_id, $data) { return rumble_send_quote_email($post_id, $data); });
  if (!$mail_result['sent']) wp_send_json_error(['message' => 'Quote saved but not sent. ' . $mail_result['error']], 500);
  if (function_exists('rumble_log_event')) {
    rumble_log_event('save_quote', 'Saved and sent quote #'.$post_id.'.', ['object_type' => 'quote', 'object_id' => $post_id]);
  }

  wp_send_json(['success'=>true,'message'=>'Quote saved and sent.','edit_url'=>get_edit_post_link($post_id, 'raw')]);
}

function rumble_handle_search(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('rumble_dashboard_search')) wp_send_json_error(['message'=>'Search unavailable.'], 500);

  $term = rumble_clean(wp_unslash($_GET['term'] ?? $_POST['term'] ?? ''));
  wp_send_json_success([
    'results' => rumble_dashboard_search($term),
  ]);
}

function rumble_handle_completed_order_search(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('rumble_completed_order_search')) wp_send_json_error(['message'=>'Search unavailable.'], 500);

  $term = rumble_clean(wp_unslash($_GET['term'] ?? $_POST['term'] ?? ''));
  wp_send_json_success([
    'results' => rumble_completed_order_search($term),
  ]);
}

function rumble_handle_customer_lookup(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $term = rumble_clean(wp_unslash($_GET['term'] ?? $_POST['term'] ?? ''));
  if (strlen($term) < 2) wp_send_json_success(['results' => []]);

  $order_ids = rumble_customer_lookup_order_ids($term, 20);
  $results = [];
  $seen = [];
  foreach ($order_ids as $order_id) {
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) continue;

    $company = rumble_clean($order->get_billing_company());
    $first = rumble_clean($order->get_billing_first_name());
    $last = rumble_clean($order->get_billing_last_name());
    $key = strtolower(trim($company.'|'.$first.'|'.$last));
    if ($key === '||' || isset($seen[$key])) continue;
    $seen[$key] = true;

    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    $payload = is_array($payload) ? $payload : [];

    $results[] = [
      'order_id' => $order->get_id(),
      'order_number' => $order->get_order_number(),
      'label' => trim(($company ?: trim($first.' '.$last)).' - #'.$order->get_order_number()),
      'color_count' => rumble_customer_colors_count(['company' => $company, 'email' => rumble_order_email_recipients($order)]),
      'company' => $company,
      'buyer_first' => $first,
      'buyer_last' => $last,
      'billing_street' => rumble_clean($order->get_billing_address_1()),
      'billing_city' => rumble_clean($order->get_billing_city()),
      'billing_state' => rumble_clean($order->get_billing_state()),
      'billing_zip' => rumble_clean($order->get_billing_postcode()),
      'phone' => rumble_clean($order->get_billing_phone()),
      // Keep the complete saved recipient list. Older orders may have more than
      // one address in _rumble_new_order_payload even though WooCommerce stores
      // only the primary billing email.
      'email' => rumble_order_email_recipients($order),
      'same_as_billing' => rumble_clean($payload['same_as_billing'] ?? ''),
    ];
    if (count($results) >= 8) break;
  }

  wp_send_json_success(['results' => $results]);
}

function rumble_customer_lookup_order_ids(string $term, int $limit = 20): array {
  global $wpdb;
  $like = '%' . $wpdb->esc_like($term) . '%';
  $ids = [];

  $legacy_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT DISTINCT post_id
     FROM {$wpdb->postmeta}
     WHERE meta_key IN ('_billing_company', '_billing_first_name', '_billing_last_name')
       AND meta_value LIKE %s
     ORDER BY post_id DESC
     LIMIT %d",
    $like,
    max(1, $limit * 3)
  ));
  foreach ((array) $legacy_ids as $id) {
    $ids[(int) $id] = (int) $id;
  }

  $addresses_table = $wpdb->prefix . 'wc_order_addresses';
  $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $addresses_table));
  if ($table_exists === $addresses_table) {
    $hpos_ids = $wpdb->get_col($wpdb->prepare(
      "SELECT DISTINCT order_id
       FROM {$addresses_table}
       WHERE address_type = 'billing'
         AND (company LIKE %s OR first_name LIKE %s OR last_name LIKE %s)
       ORDER BY order_id DESC
       LIMIT %d",
      $like,
      $like,
      $like,
      max(1, $limit * 3)
    ));
    foreach ((array) $hpos_ids as $id) {
      $ids[(int) $id] = (int) $id;
    }
  }

  return array_slice(array_values(array_filter($ids)), 0, $limit);
}

function rumble_handle_add_order_note(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message'=>'Order not found.'], 404);

  $content = trim(wp_strip_all_tags((string) ($_POST['note'] ?? '')));
  if ($content === '') wp_send_json_error(['message'=>'Note is required.'], 400);

  $is_customer_note = ($_POST['note_type'] ?? 'private') === 'customer';
  $entered_by = rumble_current_user_first_name();
  $note_meta = $is_customer_note || $entered_by === '' ? [] : ['rumble_entered_by' => $entered_by];
  $note_id = $order->add_order_note($content, $is_customer_note, true, $note_meta);
  if (!$note_id) wp_send_json_error(['message'=>'Unable to add note.'], 500);

  $notes = function_exists('wc_get_order_notes') ? wc_get_order_notes(['order_id' => $order_id, 'limit' => 1, 'orderby' => 'date_created', 'order' => 'DESC']) : [];
  $note = $notes ? $notes[0] : null;
  if (function_exists('rumble_log_event')) {
    rumble_log_event('add_note', 'Added '.($is_customer_note ? 'customer' : 'private').' note to order #'.$order->get_order_number().'.', ['object_type' => 'order', 'object_id' => $order_id]);
  }

  wp_send_json_success([
    'message' => 'Note added.',
    'note' => [
      'type' => $is_customer_note ? 'Customer note' : 'Private note',
      'entered_by' => $is_customer_note ? '' : $entered_by,
      'date' => $note && $note->date_created ? $note->date_created->date_i18n('M j, Y g:i a') : current_time('M j, Y g:i a'),
      'content' => $content,
      'customer_note' => $is_customer_note,
    ],
  ]);
}

function rumble_handle_save_todo_task(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message'=>'Order not found.'], 404);

  $employee = function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name($_POST['employee'] ?? '') : rumble_clean($_POST['employee'] ?? '');
  $task_text = trim(wp_strip_all_tags((string) wp_unslash($_POST['task'] ?? '')));
  $task_notes = trim(wp_strip_all_tags((string) wp_unslash($_POST['notes'] ?? '')));
  if ($employee === '') wp_send_json_error(['message'=>'Employee is required.'], 400);
  if ($task_text === '') wp_send_json_error(['message'=>'Task is required.'], 400);
  $task_options = function_exists('rumble_todo_task_options') ? rumble_todo_task_options() : [];
  if ($task_options && !in_array($task_text, $task_options, true)) wp_send_json_error(['message'=>'Invalid task.'], 400);

  $tasks = function_exists('rumble_order_todo_tasks') ? rumble_order_todo_tasks($order) : [];
  $task_id = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('todo_', true);
  $tasks[] = [
    'id' => $task_id,
    'employee' => $employee,
    'task' => $task_text,
    'notes' => $task_notes,
    'created_at' => current_time('mysql'),
    'created_by' => rumble_current_user_first_name(),
    'completed_at' => '',
    'completed_by' => '',
  ];
  $order->update_meta_data('_rumble_todo_tasks', wp_json_encode($tasks));
  $note = 'To Do created for '.$employee.': '.$task_text;
  if ($task_notes !== '') {
    $note .= "\nNotes: ".$task_notes;
  }
  $created_by = rumble_current_user_first_name();
  $note_meta = $created_by === '' ? [] : ['rumble_entered_by' => $created_by];
  $note_id = $order->add_order_note($note, false, true, $note_meta);
  $order->save();

  if (function_exists('rumble_log_event')) {
    rumble_log_event('save_todo', 'Saved to-do task for '.$employee.' on order #'.$order->get_order_number().'.', ['object_type' => 'order', 'object_id' => $order_id]);
  }

  wp_send_json_success([
    'message' => 'Task saved.',
    'task' => [
      'id' => $task_id,
      'employee' => $employee,
      'task' => $task_text,
      'notes' => $task_notes,
    ],
    'note' => [
      'type' => 'Private note',
      'entered_by' => $created_by,
      'date' => current_time('M j, Y g:i a'),
      'content' => $note,
      'customer_note' => false,
      'id' => $note_id,
    ],
  ]);
}

function rumble_handle_complete_todo_task(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $task_id = sanitize_text_field(wp_unslash($_POST['task_id'] ?? ''));
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message'=>'Order not found.'], 404);
  if ($task_id === '') wp_send_json_error(['message'=>'Task is required.'], 400);

  $tasks = function_exists('rumble_order_todo_tasks') ? rumble_order_todo_tasks($order) : [];
  $completed = null;
  foreach ($tasks as &$task) {
    if ((string) ($task['id'] ?? '') !== $task_id) continue;
    if (!empty($task['completed_at'])) wp_send_json_error(['message'=>'Task is already complete.'], 400);
    $task['completed_at'] = current_time('mysql');
    $task['completed_by'] = rumble_current_user_first_name();
    $completed = $task;
    break;
  }
  unset($task);
  if (!$completed) wp_send_json_error(['message'=>'Task not found.'], 404);

  $order->update_meta_data('_rumble_todo_tasks', wp_json_encode($tasks));
  $completed_at_label = date_i18n('M j, Y g:i a', current_time('timestamp'));
  $note = rumble_todo_completion_note_text($completed, $completed_at_label);
  $completed_by = rumble_clean($completed['completed_by'] ?? '');
  $note_meta = $completed_by === '' ? [] : ['rumble_entered_by' => $completed_by];
  $order->add_order_note($note, false, true, $note_meta);
  $order->save();

  if (function_exists('rumble_log_event')) {
    rumble_log_event('complete_todo', $note.' Order #'.$order->get_order_number().'.', ['object_type' => 'order', 'object_id' => $order_id]);
  }

  $remaining = function_exists('rumble_todo_tasks_for_current_user') ? rumble_todo_tasks_for_current_user() : [];
  wp_send_json_success([
    'message' => 'Task completed.',
    'redirect_url' => $remaining ? rumble_status_details_url('todo') : home_url('/rumble/'),
  ]);
}

function rumble_todo_completion_note_text(array $completed, $completed_at_label){
  $note = sprintf(
    'To Do completed by %s on %s: %s',
    rumble_clean($completed['completed_by'] ?? ''),
    rumble_clean($completed_at_label),
    rumble_clean($completed['task'] ?? '')
  );

  $task_notes = rumble_clean_multiline_note($completed['notes'] ?? '');
  if ($task_notes !== '') {
    $note .= "\nTask notes: ".$task_notes;
  }

  return $note;
}

function rumble_backfill_todo_completion_task_notes(){
  $version = '2026-07-09-task-notes-v3';
  if ((string) get_option('rumble_todo_completion_task_notes_backfill') === $version) return;
  if (get_transient('rumble_todo_completion_task_notes_backfill_running')) return;
  if (!function_exists('wc_get_orders') || !function_exists('rumble_order_todo_tasks')) return;

  set_transient('rumble_todo_completion_task_notes_backfill_running', 1, 10 * MINUTE_IN_SECONDS);

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'meta_key' => '_rumble_todo_tasks',
    'meta_compare' => 'EXISTS',
  ]);

  $updated_notes = 0;
  $updated_logs = 0;
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    foreach (rumble_order_todo_tasks($order) as $task) {
      if (empty($task['completed_at'])) continue;
      $task_notes = rumble_clean_multiline_note($task['notes'] ?? '');
      if ($task_notes === '') continue;

      $note_label = 'Task notes: '.$task_notes;
      $task_text = rumble_clean($task['task'] ?? '');
      if ($task_text === '') continue;

      $updated_notes += rumble_backfill_todo_completion_order_note($order, $task, $note_label, $task_text);
      $updated_logs += rumble_backfill_todo_completion_log_rows($order, $note_label, $task_text);
    }
  }

  update_option('rumble_todo_completion_task_notes_backfill', $version, false);
  update_option('rumble_todo_completion_task_notes_backfill_result', [
    'ran_at' => current_time('mysql'),
    'order_notes_updated' => $updated_notes,
    'log_rows_updated' => $updated_logs,
  ], false);
  delete_transient('rumble_todo_completion_task_notes_backfill_running');
}

function rumble_backfill_todo_completion_order_note(WC_Order $order, array $task, $note_label, $task_text){
  global $wpdb;

  $comments = $wpdb->get_results($wpdb->prepare(
    "SELECT comment_ID, comment_content
     FROM {$wpdb->comments}
     WHERE comment_post_ID = %d
       AND comment_type = 'order_note'
       AND comment_content LIKE 'To Do completed by %%'
     ORDER BY comment_ID DESC
     LIMIT 50",
    $order->get_id()
  ));

  $updated = 0;
  foreach ($comments as $comment) {
    $content = (string) ($comment->comment_content ?? '');
    if (strpos($content, 'To Do completed by ') === false) continue;
    if (strpos($content, ': '.$task_text) === false) continue;
    if (strpos($content, 'Task notes:') !== false || strpos($content, $note_label) !== false) continue;

    wp_update_comment([
      'comment_ID' => (int) $comment->comment_ID,
      'comment_content' => rtrim($content)."\n".$note_label,
    ]);
    $completed_by = rumble_clean($task['completed_by'] ?? '');
    if ($completed_by !== '') update_comment_meta((int) $comment->comment_ID, 'rumble_entered_by', $completed_by);
    $updated++;
  }

  return $updated;
}

function rumble_backfill_todo_completion_log_rows(WC_Order $order, $note_label, $task_text){
  if (!function_exists('rumble_logs_table_name')) return 0;
  global $wpdb;

  $table = rumble_logs_table_name();
  $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
  if ($table_exists !== $table) return 0;

  $rows = $wpdb->get_results($wpdb->prepare(
    "SELECT id, summary FROM {$table}
     WHERE action = 'complete_todo'
       AND object_type = 'order'
       AND object_id = %d
       AND summary LIKE %s
       AND summary NOT LIKE %s
     ORDER BY id DESC
     LIMIT 20",
    $order->get_id(),
    '%'.$wpdb->esc_like($task_text).'%',
    '%'.$wpdb->esc_like($note_label).'%'
  ), ARRAY_A);

  $updated = 0;
  foreach ((array) $rows as $row) {
    $summary = (string) ($row['summary'] ?? '');
    if (strpos($summary, 'To Do completed by ') === false) continue;
    if (strpos($summary, 'Task notes:') !== false) continue;

    $insert = ' '.$note_label;
    $order_marker = ' Order #'.$order->get_order_number().'.';
    if (strpos($summary, $order_marker) !== false) {
      $summary = str_replace($order_marker, $insert.$order_marker, $summary);
    } else {
      $summary = rtrim($summary, '.').'.'.$insert;
    }

    $result = $wpdb->update($table, ['summary' => sanitize_text_field($summary)], ['id' => absint($row['id'])], ['%s'], ['%d']);
    if ($result) $updated++;
  }

  return $updated;
}

function rumble_handle_update_order_status(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message'=>'Order not found.'], 404);

  $current_status = $order->get_status();
  $current_selected_status = in_array($current_status, ['rumble-draft', 'checkout-draft', 'draft'], true) ? 'rumble-draft' : ($current_status === 'ecom' ? 'on-hold' : $current_status);
  $status_changed = (string) ($_POST['status_changed'] ?? '') === '1';
  $status = $status_changed ? sanitize_key($_POST['status'] ?? '') : $current_selected_status;
  $allowed = function_exists('rumble_order_status_options_for_order') ? array_keys(rumble_order_status_options_for_order($order)) : (function_exists('rumble_order_status_options') ? array_keys(rumble_order_status_options()) : ['rumble-draft', 'quote', 'pending', 'waiting-payment', 'on-hold', 'on-order', 'processing', 'completed']);
  if ($status_changed && !in_array($status, $allowed, true)) wp_send_json_error(['message'=>'Invalid status.'], 400);

  $production_date = rumble_sanitize_date_value($_POST['production_date'] ?? '');
  $needed_by = rumble_sanitize_date_value($_POST['needed_by'] ?? '');
  $event_date = rumble_sanitize_date_value($_POST['event_date'] ?? '');
  if ($status_changed && $status !== $current_selected_status) {
    $order->set_status($status);
  }
  $order->update_meta_data('_rumble_is_quote', $status === 'quote' ? '1' : '');
  $order->update_meta_data('_rumble_intake_state', in_array($status, ['prospect', 'rumble-draft', 'quote', 'art-approval'], true) ? $status : 'created');
  $order->update_meta_data('_rumble_production_date', $production_date);
  $order->update_meta_data('_rumble_needed_by', $needed_by);
  $order->update_meta_data('_rumble_event_date', $event_date);

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    $payload['is_quote'] = $status === 'quote' ? '1' : '';
    $payload['art_approval'] = $status === 'art-approval' ? '1' : '';
    $payload['production_date'] = $production_date;
    $payload['needed_by'] = $needed_by;
    $payload['event_date'] = $event_date;
    $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
  }

  $order->save();
  $status_label = function_exists('rumble_order_status_label') ? rumble_order_status_label($order->get_status()) : wc_get_order_status_name($order->get_status());
  if (function_exists('rumble_log_event')) {
    rumble_log_event('update_order', 'Updated order #'.$order->get_order_number().($status_changed ? ' status and timeline.' : ' timeline.'), ['object_type' => 'order', 'object_id' => $order_id]);
  }

  $shipstation_form_html = '';
  $shipstation_button_html = '';
  $show_shipstation_export = false;
  if (
    $order->has_status('ready-ship')
    && (!function_exists('rumble_shipstation_enabled') || rumble_shipstation_enabled())
    && function_exists('rumble_shipstation_render_export_button')
  ) {
    $show_shipstation_export = true;
    ob_start();
    rumble_shipstation_render_export_button($order, 'rumble-form');
    $shipstation_form_html = trim((string) ob_get_clean());
    ob_start();
    rumble_shipstation_render_export_button($order, 'rumble-button');
    $shipstation_button_html = trim((string) ob_get_clean());
  }

  wp_send_json_success([
    'message' => 'Order updated.',
    'status' => $order->get_status(),
    'status_label' => $status_label,
    'production_date' => $production_date,
    'needed_by' => $needed_by,
    'event_date' => $event_date,
    'show_shipstation_export' => $show_shipstation_export,
    'shipstation_form_html' => $shipstation_form_html,
    'shipstation_button_html' => $shipstation_button_html,
    'actions_html' => function_exists('rumble_order_detail_actions_html') ? rumble_order_detail_actions_html($order) : '',
  ]);
}

function rumble_handle_update_order_timeline(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message'=>'Order not found.'], 404);

  $production_date = rumble_sanitize_date_value($_POST['production_date'] ?? '');
  $needed_by = rumble_sanitize_date_value($_POST['needed_by'] ?? '');
  $event_date = rumble_sanitize_date_value($_POST['event_date'] ?? '');

  $order->update_meta_data('_rumble_production_date', $production_date);
  $order->update_meta_data('_rumble_needed_by', $needed_by);
  $order->update_meta_data('_rumble_event_date', $event_date);

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    $payload['production_date'] = $production_date;
    $payload['needed_by'] = $needed_by;
    $payload['event_date'] = $event_date;
    $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
  }

  $order->save();
  if (function_exists('rumble_log_event')) {
    rumble_log_event('update_timeline', 'Updated timeline for order #'.$order->get_order_number().'.', ['object_type' => 'order', 'object_id' => $order_id]);
  }

  wp_send_json_success([
    'message' => 'Timeline updated.',
    'production_date' => $production_date,
    'needed_by' => $needed_by,
    'event_date' => $event_date,
  ]);
}

function rumble_handle_update_production_date(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message'=>'Order not found.'], 404);

  $production_date = rumble_sanitize_date_value($_POST['production_date'] ?? '');
  $order->update_meta_data('_rumble_production_date', $production_date);

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    $payload['production_date'] = $production_date;
    $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
  }

  $order->save();
  if (function_exists('rumble_log_event')) {
    $date_label = $production_date ? $production_date : 'not set';
    rumble_log_event('update_production_date', 'Updated production date for order #'.$order->get_order_number().' to '.$date_label.'.', ['object_type' => 'order', 'object_id' => $order_id]);
  }

  wp_send_json_success([
    'message' => 'Production date updated.',
    'order_id' => $order_id,
    'production_date' => $production_date,
  ]);
}

function rumble_sanitize_date_value($value){
  $value = rumble_clean($value);
  if ($value === '') return '';
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return '';
  [$year, $month, $day] = array_map('intval', explode('-', $value));
  return checkdate($month, $day, $year) ? $value : '';
}

function rumble_handle_save_new_order(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_create_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $raw = $_POST['payload'] ?? '';
  $payload = json_decode(stripslashes($raw), true);
  if (!is_array($payload)) wp_send_json_error(['message'=>'Missing order data.'], 400);
  if (function_exists('rumble_shipping_provider') && rumble_shipping_provider() === 'none') $payload['ship'] = '';

  $recipient_emails = rumble_email_addresses($payload['email'] ?? '');
  if ($recipient_emails === false) wp_send_json_error(['message' => 'Enter a valid address in each email box. Check every address; none were saved.'], 400);
  $payload['email'] = implode(', ', $recipient_emails);

  $existing_order_id = absint($payload['woocommerce_order_number'] ?? 0);
  $order = $existing_order_id ? wc_get_order($existing_order_id) : false;
  $is_new_order = !$order;
  if (!$order) {
    $order = wc_create_order(['created_via' => 'rumble_new_order']);
    if (is_wp_error($order)) wp_send_json_error(['message'=>'Unable to create WooCommerce order.'], 500);
  }

  $draft_statuses = [rumble_draft_order_status(), 'checkout-draft', 'draft', 'prospect'];
  $is_existing_active_order = !$is_new_order && !in_array($order->get_status(), $draft_statuses, true);
  $current_status = $order->get_status();
  $is_existing_quote_order = $is_existing_active_order && preg_replace('/^wc-/', '', sanitize_key($current_status)) === 'quote';
  $is_existing_art_approval = $is_existing_active_order && preg_replace('/^wc-/', '', sanitize_key($current_status)) === 'art-approval';
  $force_draft = rumble_new_order_should_force_draft($payload) || !empty($payload['rumble_autosave']);
  $is_quote = !$is_existing_active_order && !empty($payload['is_quote']);
  $is_art_approval = !$is_existing_active_order && !empty($payload['art_approval']);
  $actual_missing_requirements = ($is_art_approval || $is_existing_art_approval)
    ? rumble_art_approval_missing_requirements($payload)
    : rumble_new_order_missing_requirements($payload);
  $missing_requirements = ($is_art_approval || $is_existing_art_approval)
    ? $actual_missing_requirements
    : ($is_quote || $is_existing_active_order || $force_draft ? [] : $actual_missing_requirements);
  // Saving complete draft details must not advance status; users choose when it is ready.
  $is_existing_prospect = !$is_new_order && $current_status === 'prospect';
  $intent = $is_existing_prospect ? 'prospect' : ($force_draft ? 'draft' : ($is_existing_art_approval || $is_art_approval ? 'art-approval' : ($is_existing_quote_order || $is_quote ? 'quote' : ($is_existing_active_order ? 'create' : 'draft'))));

  rumble_apply_new_order_payload($order, $payload, $intent, $is_new_order, $force_draft);
  if (function_exists('rumble_log_event')) {
    $verb = $is_new_order ? 'Created' : 'Saved';
    $type = in_array($intent, ['prospect', 'draft', 'quote', 'art-approval'], true) ? $intent : 'order';
    rumble_log_event('save_order', $verb.' '.$type.' #'.$order->get_order_number().'.', ['object_type' => 'order', 'object_id' => $order->get_id()]);
  }

  wp_send_json_success([
    'message' => $intent === 'prospect' ? 'Prospect saved.' : ($intent === 'draft' ? 'Draft saved.' : ($intent === 'art-approval' ? 'Saved for design approval.' : ($intent === 'quote' ? 'Quote saved.' : 'Order created.'))),
    'missing_requirements' => in_array($intent, ['draft', 'art-approval'], true) ? $missing_requirements : [],
    'stay_on_edit' => $intent === 'art-approval' && !empty($missing_requirements),
    'order_id' => $order->get_id(),
    'order_date' => rumble_order_created_date_value($order),
    'edit_url' => method_exists($order, 'get_edit_order_url') ? $order->get_edit_order_url() : admin_url('post.php?post='.$order->get_id().'&action=edit'),
    'status' => $order->get_status(),
  ]);
}

function rumble_new_order_should_force_draft($payload){
  $source = sanitize_title((string) ($payload['source'] ?? $payload['form_source'] ?? ''));
  if (in_array($source, ['contact', 'contact-page'], true)) return true;

  $referer = wp_get_referer();
  if (!$referer && !empty($_SERVER['HTTP_REFERER'])) {
    $referer = wp_unslash((string) $_SERVER['HTTP_REFERER']);
  }
  $path = $referer ? trim((string) wp_parse_url($referer, PHP_URL_PATH), '/') : '';

  return $path === 'contact';
}

function rumble_apply_new_order_payload($order, $payload, $intent, $is_new_order = false, $force_draft_status = false){
  $submitted_order_date = rumble_clean($payload['order_date'] ?? '');
  $order_date = $submitted_order_date;
  if ($is_new_order && !$order_date) $order_date = current_time('Y-m-d');
  if (!$order_date) $order_date = rumble_order_created_date_value($order);
  $payload['order_date'] = $order_date;
  if (!rumble_clean($payload['entered_by'] ?? '')) {
    $payload['entered_by'] = rumble_clean($order->get_meta('_rumble_entered_by')) ?: rumble_current_user_first_name();
  }

  $customer = [
    'first_name' => rumble_clean($payload['buyer_first'] ?? ''),
    'last_name' => rumble_clean($payload['buyer_last'] ?? ''),
    'company' => rumble_clean($payload['company'] ?? ''),
    'phone' => rumble_clean($payload['phone'] ?? ''),
    'email' => $recipient_emails[0] ?? '',
  ];

  if ($customer['email'] && is_email($customer['email'])) {
    $user = get_user_by('email', $customer['email']);
    if ($user) $order->set_customer_id($user->ID);
  }

  $billing = [
    'first_name' => $customer['first_name'],
    'last_name' => $customer['last_name'],
    'company' => $customer['company'],
    'address_1' => rumble_clean($payload['billing_street'] ?? ''),
    'city' => rumble_clean($payload['billing_city'] ?? ''),
    'state' => rumble_clean($payload['billing_state'] ?? ''),
    'postcode' => rumble_clean($payload['billing_zip'] ?? ''),
    'phone' => $customer['phone'],
    'email' => $customer['email'],
  ];
  $ship_to = rumble_clean($payload['ship_to'] ?? '');
  $shipping = [
    'first_name' => $customer['first_name'],
    'last_name' => $customer['last_name'],
    'company' => $ship_to ?: $customer['company'],
    'address_1' => rumble_clean($payload['shipping_street'] ?? ''),
    'city' => rumble_clean($payload['shipping_city'] ?? ''),
    'state' => rumble_clean($payload['shipping_state'] ?? ''),
    'postcode' => rumble_clean($payload['shipping_zip'] ?? ''),
    'phone' => $customer['phone'],
  ];
  $order->set_address($billing, 'billing');
  $order->set_address($shipping, 'shipping');

  $payload['items'] = rumble_preserve_existing_order_item_art_links($payload['items'] ?? [], $order);
  $payload['items'] = rumble_normalize_new_order_payload_items($payload['items']);

  $order->remove_order_items(null);
  $items = rumble_new_order_items($payload['items'] ?? []);
  foreach ($items as $item) {
    $order_item = new WC_Order_Item_Product();
    $order_item->set_name($item['name']);
    $order_item->set_quantity($item['qty']);
    $order_item->set_subtotal($item['subtotal']);
    $order_item->set_total($item['subtotal']);
    if (!empty($item['taxes'])) $order_item->set_taxes(['subtotal' => $item['taxes'], 'total' => $item['taxes']]);
    foreach ($item['meta'] as $key => $value) {
      if ($value !== '') $order_item->add_meta_data($key, $value, true);
    }
    $order->add_item($order_item);
  }

  rumble_add_fee_item($order, 'Design / Setup', rumble_money($payload['art_setup_total'] ?? 0));
  rumble_add_fee_item($order, 'Rush Fee', rumble_money($payload['rush_fee'] ?? 0));
  rumble_add_shipping_item($order, rumble_money($payload['shipping_fee'] ?? 0));

  $order->set_payment_method('cheque');
  $has_customer_notes_field = array_key_exists('notes', $payload);
  $has_private_notes_field = array_key_exists('private_notes', $payload);
  $customer_notes = $has_customer_notes_field ? rumble_clean_multiline_note($payload['notes']) : rumble_clean_multiline_note($order->get_customer_note());
  $private_notes = $has_private_notes_field ? rumble_clean_multiline_note($payload['private_notes']) : rumble_clean_multiline_note($order->get_meta('_rumble_private_notes'));
  $order->set_customer_note($customer_notes);
  $payload['notes'] = $customer_notes;
  $payload['private_notes'] = $private_notes;
  $payload['is_quote'] = $intent === 'quote' ? '1' : '';
  $payload['art_approval'] = $intent === 'art-approval' ? '1' : '';
  $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
  $order->update_meta_data('_rumble_job_name', rumble_clean($payload['job_name'] ?? ''));
  $order->update_meta_data('_rumble_production_date', rumble_clean($payload['production_date'] ?? $order->get_meta('_rumble_production_date')));
  $order->update_meta_data('_rumble_needed_by', rumble_clean($payload['needed_by'] ?? ''));
	  $order->update_meta_data('_rumble_event_date', rumble_clean($payload['event_date'] ?? ''));
	  $order->update_meta_data('_rumble_entered_by', rumble_clean($payload['entered_by'] ?? ''));
	  $order->update_meta_data('_rumble_outside_sales', rumble_clean($payload['outside_sales'] ?? ''));
	  $order->update_meta_data('_rumble_inside_sales', rumble_clean($payload['inside_sales'] ?? ''));
	  $order->update_meta_data('_rumble_designer', rumble_clean($payload['designer'] ?? ''));
	  $order->update_meta_data('_rumble_delivery_notes', rumble_clean($payload['delivery_notes'] ?? ''));
  $order->update_meta_data('_rumble_hard_deadline_reason', rumble_clean($payload['hard_deadline_reason'] ?? ''));
  $order->update_meta_data('_rumble_private_notes', $private_notes);
  $order->update_meta_data('_rumble_deposit', rumble_money($payload['deposit'] ?? 0));
  $order->update_meta_data('_rumble_balance_due', rumble_money($payload['balance_due'] ?? 0));
  $order->update_meta_data('_rumble_buyer_signature', rumble_clean($payload['buyer_signature'] ?? ''));
  $order->update_meta_data('_rumble_signature_date', rumble_clean($payload['signature_date'] ?? ''));
  $order->update_meta_data('_rumble_is_quote', $intent === 'quote' ? '1' : '');
  $order->update_meta_data('_rumble_intake_state', in_array($intent, ['prospect', 'draft', 'quote', 'art-approval'], true) ? $intent : 'created');

  if ($is_new_order || $submitted_order_date) $order->set_date_created($order_date.' 00:00:00');

  $order->calculate_totals(false);
  $grand_total = rumble_money($payload['grand_total'] ?? 0);
  if ($grand_total > 0) $order->set_total($grand_total);
  $current_status = $order->get_status();
  $draft_statuses = [rumble_draft_order_status(), 'checkout-draft', 'draft', 'prospect'];
  if ($intent === 'prospect') {
    $order->set_status('prospect');
  } elseif ($intent === 'art-approval') {
    $order->set_status('art-approval');
  } elseif ($intent === 'quote') {
    $order->set_status('quote');
  } elseif ($intent === 'draft') {
    if ($force_draft_status || $is_new_order || in_array($current_status, $draft_statuses, true)) {
      $order->set_status(rumble_draft_order_status());
    }
  } elseif ($is_new_order || in_array($current_status, $draft_statuses, true)) {
    $order->set_status('pending');
  }
  if ($has_customer_notes_field) {
    rumble_sync_saved_order_note($order, $customer_notes, true, '_rumble_customer_notes_comment_id');
  }
  if ($has_private_notes_field) {
    rumble_sync_saved_order_note($order, $private_notes, false, '_rumble_private_notes_comment_id');
  }
  $order->save();
}

function rumble_clean_multiline_note($value){
  $value = wp_strip_all_tags((string) $value);
  $value = str_replace(["\r\n", "\r"], "\n", $value);
  $value = preg_replace("/[ \t]+\n/", "\n", $value);
  $value = preg_replace("/\n{3,}/", "\n\n", $value);
  return trim($value);
}

function rumble_sync_saved_order_note($order, $content, $is_customer_note, $comment_meta_key){
  if (!$order instanceof WC_Order) return;

  $content = rumble_clean_multiline_note($content);
  $comment_id = absint($order->get_meta($comment_meta_key));
  $comment = $comment_id ? get_comment($comment_id) : null;
  $valid_comment = $comment && (int) $comment->comment_post_ID === (int) $order->get_id();

  if ($content === '') {
    if ($valid_comment) wp_delete_comment($comment_id, true);
    $order->delete_meta_data($comment_meta_key);
    return;
  }

  $entered_by = rumble_current_user_first_name();
  if ($valid_comment) {
    wp_update_comment([
      'comment_ID' => $comment_id,
      'comment_content' => $content,
    ]);
    update_comment_meta($comment_id, 'is_customer_note', $is_customer_note ? '1' : '0');
    if (!$is_customer_note && $entered_by !== '') {
      update_comment_meta($comment_id, 'rumble_entered_by', $entered_by);
    }
    return;
  }

  $user = wp_get_current_user();
  $author = $user && $user->exists() ? ($user->display_name ?: $user->user_login) : 'Rumble';
  $author_email = $user && $user->exists() ? $user->user_email : '';
  $note_id = wp_insert_comment([
    'comment_post_ID' => $order->get_id(),
    'comment_author' => $author,
    'comment_author_email' => $author_email,
    'comment_author_url' => '',
    'comment_content' => $content,
    'comment_agent' => 'WooCommerce',
    'comment_type' => 'order_note',
    'comment_parent' => 0,
    'comment_approved' => 1,
  ]);
  if ($note_id) {
    update_comment_meta($note_id, 'is_customer_note', $is_customer_note ? '1' : '0');
    if (!$is_customer_note && $entered_by !== '') {
      update_comment_meta($note_id, 'rumble_entered_by', $entered_by);
    }
    $order->update_meta_data($comment_meta_key, absint($note_id));
  }
}

function rumble_new_order_payload_is_complete($payload){
  return empty(rumble_new_order_missing_requirements($payload));
}

function rumble_art_approval_missing_requirements($payload){
  $missing = [];
  $company = rumble_clean($payload['company'] ?? '');
  $first = rumble_clean($payload['buyer_first'] ?? '');
  $last = rumble_clean($payload['buyer_last'] ?? '');
  $emails = rumble_email_addresses($payload['email'] ?? '');
  $email = $emails ? $emails[0] : '';

  if (!$company && (!$first || !$last)) $missing[] = 'Customer company or buyer first and last name';
  if (!$email || !is_email($email)) $missing[] = 'Valid client email';

  $has_art_line = false;
  foreach ((array)($payload['items'] ?? []) as $item) {
    if (!is_array($item) || rumble_is_separator($item)) continue;
    $description = rumble_clean($item['description'] ?? '');
    $art_links = rumble_new_order_art_links($item['art_links'] ?? '');
    if ($description !== '' && !empty($art_links)) {
      $has_art_line = true;
      break;
    }
  }
  if (!$has_art_line) $missing[] = 'At least one line item with a description and design URL';

  return $missing;
}

function rumble_new_order_missing_requirements($payload){
  $missing = [];
  $company = rumble_clean($payload['company'] ?? '');
  $first = rumble_clean($payload['buyer_first'] ?? '');
  $last = rumble_clean($payload['buyer_last'] ?? '');
  $phone = rumble_clean($payload['phone'] ?? '');
  $emails = rumble_email_addresses($payload['email'] ?? '');
  $email = $emails ? $emails[0] : '';
  $needed_by = rumble_clean($payload['needed_by'] ?? '');
  $has_fulfillment_method = !empty($payload['pickup']) || !empty($payload['ship']) || !empty($payload['deliver']);

  if (!$company && (!$first || !$last)) $missing[] = 'Customer company or buyer first and last name';
  if (!$needed_by) $missing[] = 'In Hands Date';
  if (!$phone && (!$email || !is_email($email))) $missing[] = 'Phone or valid email';
  if (!$has_fulfillment_method) $missing[] = function_exists('rumble_shipping_provider') && rumble_shipping_provider() === 'none' ? 'Pickup or Deliver' : 'Pickup, Ship, or Deliver';

  $items = $payload['items'] ?? [];
  if (!is_array($items)) {
    $missing[] = 'At least one item with description or item code, quantity, and price';
    return $missing;
  }

  $has_complete_item = false;
  foreach ($items as $item) {
    if (!is_array($item) || rumble_is_separator($item)) continue;
    $name = rumble_clean(($item['description'] ?? '') ?: (($item['vendor_code'] ?? '') . ' ' . ($item['item_code'] ?? '')));
    $qty = absint($item['qty'] ?? 0);
    $price = rumble_money($item['price_each'] ?? 0);
    if ($name && $qty > 0 && $price > 0) {
      $has_complete_item = true;
      break;
    }
  }

  if (!$has_complete_item) $missing[] = 'At least one item with description or item code, quantity, and price';
  return $missing;
}

function rumble_order_created_date_value($order){
  $created = $order && method_exists($order, 'get_date_created') ? $order->get_date_created() : null;
  return $created ? $created->date_i18n('Y-m-d') : current_time('Y-m-d');
}

function rumble_traxs_vendor_code($vendor_code, $item_code){
  $vendor_code = rumble_clean($vendor_code);
  $item_code = rumble_clean($item_code);
  if ($vendor_code !== '' && preg_match('/^([^(]+)\(([^)]+)\)/', $vendor_code)) return $vendor_code;
  if ($vendor_code !== '' && $item_code !== '') return sprintf('%s(%s)', $vendor_code, $item_code);
  return $vendor_code ?: $item_code;
}

function rumble_new_order_items($raw_items){
  $items = [];
  if (!is_array($raw_items)) return $items;

  foreach ($raw_items as $raw) {
    if (!is_array($raw)) continue;
    if (rumble_is_separator($raw)) {
      $heading = rumble_clean($raw['description'] ?? '');
      if ($heading !== '') $items[] = ['name' => $heading, 'qty' => 0, 'subtotal' => 0, 'taxes' => [], 'meta' => ['_rumble_row_type' => 'separator']];
      continue;
    }
    $qty = absint($raw['qty'] ?? 0);
    $price = rumble_money($raw['price_each'] ?? 0);
    $description = rumble_clean($raw['description'] ?? '');
    $vendor = rumble_clean($raw['vendor'] ?? '');
    $vendor_code = rumble_clean($raw['vendor_code'] ?? '');
    $item_code = rumble_clean($raw['item_code'] ?? '');
    $vendor_item = rumble_traxs_vendor_code($vendor_code, $item_code);
    $art_links = rumble_new_order_art_links($raw['art_links'] ?? '');
    if (!$qty && !$price && !$description && !$vendor_code && !$art_links) continue;
    if (!$qty) $qty = 1;
    $subtotal = $price * $qty;
    $taxes = rumble_new_order_tax_enabled($raw['sales_tax'] ?? '') && class_exists('WC_Tax') ? WC_Tax::calc_tax($subtotal, rumble_wc_base_tax_rates(), false) : [];
    $tax_total = array_sum($taxes);

    $sizes = [];
    foreach (['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', 'other' => 'Other'] as $key => $label) {
      $size_qty = absint($raw[$key] ?? 0);
      if ($size_qty) $sizes[] = $label.': '.$size_qty;
    }

    $items[] = [
      'name' => $description ?: ($vendor_item ?: 'Rumble order item'),
      'qty' => $qty,
      'subtotal' => $subtotal,
      'taxes' => $taxes,
      'meta' => [
        'Vendor' => $vendor,
        'Vendor Code' => $vendor_item,
        'vendor_code' => $vendor_item,
        'Item Code' => $item_code,
        'Vendor Item' => $vendor_item,
        'Color' => rumble_clean($raw['color'] ?? ''),
        'Sizes' => implode(', ', $sizes),
        'Decor Method' => rumble_clean($raw['decor_method'] ?? ''),
        'Price Each' => $price ? wc_format_decimal($price, wc_get_price_decimals()) : '',
        'Sales Tax' => $tax_total > 0 ? wc_format_decimal($tax_total, wc_get_price_decimals()) : '',
        'Art Links' => $art_links ? implode("\n", array_column($art_links, 'url')) : '',
        '_rumble_art_links' => $art_links ? wp_json_encode($art_links) : '',
      ],
    ];
  }

  return $items;
}

function rumble_normalize_new_order_payload_items($raw_items){
  if (!is_array($raw_items)) return [];
  $items = [];
  foreach ($raw_items as $raw) {
    if (!is_array($raw)) continue;
    if (rumble_is_separator($raw)) {
      $raw = rumble_separator_payload($raw);
      if ($raw['description'] !== '') $items[] = $raw;
      continue;
    }
    $qty = absint($raw['qty'] ?? 0);
    $price = rumble_money($raw['price_each'] ?? 0);
    $billable_qty = rumble_new_order_billable_qty($raw, $price);
    $saved_total = rumble_money($raw['total'] ?? 0);
    if ($billable_qty > 0 && $price != 0 && ($price < 0 || trim((string) ($raw['total'] ?? '')) === '' || $saved_total <= 0)) {
      $subtotal = $billable_qty * $price;
      $tax_total = 0;
      if (rumble_new_order_tax_enabled($raw['sales_tax'] ?? '') && class_exists('WC_Tax')) {
        $tax_total = array_sum(WC_Tax::calc_tax($subtotal, rumble_wc_base_tax_rates(), false));
      }
      $raw['total'] = wc_format_decimal($subtotal + $tax_total, wc_get_price_decimals());
    }
    $raw['art_links'] = wp_json_encode(rumble_new_order_art_links($raw['art_links'] ?? ''));
    $items[] = $raw;
  }
  return $items;
}

function rumble_new_order_tax_enabled($value){
  return in_array(strtolower(trim((string) $value)), ['1', 'yes', 'true', 'on', 'y'], true);
}

function rumble_new_order_billable_qty($raw, $price = 0){
  if (rumble_is_separator($raw)) return 0;
  if (!is_array($raw)) return 0;
  $qty = absint($raw['qty'] ?? 0);
  if ($qty > 0) return $qty;
  return $price != 0 ? 1 : 0;
}

function rumble_preserve_existing_order_item_art_links($raw_items, $order){
  if (!is_array($raw_items)) return [];
  if (!$order instanceof WC_Order) return $raw_items;

  $existing = rumble_existing_order_item_art_links_by_index($order);
  if (!$existing) return $raw_items;

  $items = [];
  foreach (array_values($raw_items) as $index => $raw) {
    if (!is_array($raw)) {
      $items[] = $raw;
      continue;
    }

    if (rumble_is_separator($raw)) { $items[] = rumble_separator_payload($raw); continue; }
    $has_art_links = array_key_exists('art_links', $raw);
    $raw_art_links = $has_art_links ? $raw['art_links'] : '';
    $explicit_clear = is_string($raw_art_links) && trim(stripslashes($raw_art_links)) === '[]';
    $submitted_links = rumble_new_order_art_links($raw_art_links);

    // The form appends an empty row after deletion. Never restore artwork
    // into that placeholder merely because it occupies an old item's index.
    $has_item_data = false;
    foreach (['description', 'vendor', 'vendor_code', 'item_code', 'color', 'decor_method'] as $key) {
      if (rumble_clean($raw[$key] ?? '') !== '') $has_item_data = true;
    }
    foreach (['qty', 'xs', 's', 'm', 'l', 'xl', 'other'] as $key) {
      if (absint($raw[$key] ?? 0) > 0) $has_item_data = true;
    }
    if (rumble_money($raw['price_each'] ?? 0) != 0) $has_item_data = true;

    if ($has_item_data && !$explicit_clear && empty($submitted_links) && !empty($existing[$index])) {
      $raw['art_links'] = wp_json_encode($existing[$index]);
    }

    $items[] = $raw;
  }

  return $items;
}

function rumble_existing_order_item_art_links_by_index(WC_Order $order){
  $links_by_index = [];
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload_items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];

  foreach (array_values($order->get_items('line_item')) as $index => $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    $links = rumble_order_item_art_links($item);
    if (empty($links) && isset($payload_items[$index]) && is_array($payload_items[$index])) {
      $links = rumble_new_order_art_links($payload_items[$index]['art_links'] ?? '');
    }
    if (!empty($links)) $links_by_index[$index] = $links;
  }

  return $links_by_index;
}

function rumble_order_item_art_links(WC_Order_Item_Product $item){
  foreach (['_rumble_art_links', 'Art Links', 'art_links', 'Art Upload'] as $key) {
    $links = rumble_new_order_art_links($item->get_meta($key, true));
    if (!empty($links)) return $links;
  }
  return [];
}

function rumble_new_order_art_links($raw_links){
  if (is_string($raw_links)) {
    $decoded = json_decode(stripslashes($raw_links), true);
    if (is_array($decoded)) {
      $raw_links = $decoded;
    } else {
      $raw_links = preg_split('/[\r\n,]+/', $raw_links);
    }
  }
  if (!is_array($raw_links)) return [];

  $links = [];
  foreach ($raw_links as $raw_link) {
    $url = is_array($raw_link) ? ($raw_link['url'] ?? '') : $raw_link;
    $url = esc_url_raw(trim((string) $url));
    if ($url === '') continue;

    $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) continue;

    $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    $is_drive_url = $host && preg_match('/(^|\.)google\.com$|(^|\.)drive\.google\.com$/', $host);

    $drive_id = '';
    if ($is_drive_url && preg_match('~/folders/([a-zA-Z0-9_-]+)~', $url, $match)) {
      $drive_id = $match[1];
    } elseif ($is_drive_url && preg_match('~/file/d/([a-zA-Z0-9_-]+)~', $url, $match)) {
      $drive_id = $match[1];
    } elseif ($is_drive_url && preg_match('/[?&]id=([a-zA-Z0-9_-]+)/', $url, $match)) {
      $drive_id = $match[1];
    }

    $location = is_array($raw_link) ? sanitize_key((string) ($raw_link['location'] ?? '')) : '';
    $key = ($drive_id ?: $url).'|'.$location;
    $links[$key] = [
      'url' => $url,
      'drive_id' => sanitize_text_field($drive_id),
      'type' => $is_drive_url && strpos($url, '/folders/') !== false ? 'folder' : 'file',
    ];
    if ($location !== '') $links[$key]['location'] = $location;
  }

  return array_values($links);
}

function rumble_add_fee_item($order, $name, $amount){
  if ($amount <= 0) return;
  $fee = new WC_Order_Item_Fee();
  $fee->set_name($name);
  $fee->set_amount($amount);
  $fee->set_total($amount);
  $order->add_item($fee);
}

function rumble_add_shipping_item($order, $amount){
  if ($amount <= 0) return;
  $shipping = new WC_Order_Item_Shipping();
  $shipping->set_method_title('Shipping');
  $shipping->set_method_id('rumble_shipping');
  $shipping->set_total($amount);
  $order->add_item($shipping);
}

function rumble_money($value){
  return (float) preg_replace('/[^0-9.\-]/', '', (string) $value);
}

function rumble_draft_order_status(){
  return 'rumble-draft';
}

// Restrict destructive controls again on the server, using the saved status.
add_action('wp_ajax_rumble_remove_order', 'rumble_handle_remove_order');
function rumble_handle_remove_order(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  $order = function_exists('wc_get_order') ? wc_get_order(absint($_POST['order_id'] ?? 0)) : false;
  if (!$order) wp_send_json_error(['message'=>'Order not found.'], 404);
  $action = sanitize_key($_POST['operation'] ?? '');
  $status = $order->get_status();
  if ($action === 'delete' && in_array($status, ['rumble-draft', 'checkout-draft', 'draft'], true)) {
    $order->delete(false); // Trash only; preserve the order for later recovery.
  } elseif ($action === 'cancel' && $status === 'quote') {
    $order->update_status('cancelled', 'Rumble: quote cancelled by staff.');
  } else {
    wp_send_json_error(['message'=>'Order status changed. Only Drafts can be deleted and Quotes cancelled. Reload the page.'], 409);
  }
  if (function_exists('rumble_log_event')) rumble_log_event('remove_order', $action === 'delete' ? 'Draft moved to Trash.' : 'Quote cancelled.', ['object_type'=>'order', 'object_id'=>$order->get_id()]);
  wp_send_json_success(['redirect'=>home_url('/rumble/')]);
}
