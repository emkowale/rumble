<?php
if (!defined('ABSPATH')) exit;

function rumble_wc_bridge_clean($value){
  return function_exists('rumble_clean') ? rumble_clean($value) : trim(wp_strip_all_tags((string) $value));
}

function rumble_wc_bridge_first_order_meta($order, array $keys){
  foreach ($keys as $key) {
    $value = rumble_wc_bridge_clean($order->get_meta($key));
    if ($value !== '') return $value;
  }
  return '';
}

function rumble_wc_bridge_first_item_meta($item, array $keys){
  foreach ($keys as $key) {
    $value = rumble_wc_bridge_clean($item->get_meta($key));
    if ($value !== '') return $value;
  }
  return '';
}

function rumble_wc_bridge_first_item_or_product_meta($item, array $keys){
  foreach ($keys as $key) {
    $value = rumble_wc_bridge_clean($item->get_meta($key));
    if ($value !== '') return $value;
  }

  $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
  if ($product instanceof WC_Product) {
    foreach ($keys as $key) {
      $value = rumble_wc_bridge_clean($product->get_meta($key));
      if ($value !== '') return $value;
    }
  }

  return '';
}

function rumble_wc_bridge_parse_vendor_code($value){
  $value = rumble_wc_bridge_clean($value);
  if ($value === '') return ['vendor' => '', 'item_code' => ''];
  if (preg_match('/^([^()]+)\(([^)]+)\)/', $value, $match)) {
    return [
      'vendor' => trim($match[1]),
      'item_code' => trim($match[2]),
    ];
  }
  return ['vendor' => $value, 'item_code' => ''];
}

function rumble_wc_bridge_money($value){
  return (float) preg_replace('/[^0-9.\-]/', '', (string) $value);
}

function rumble_wc_bridge_item_total(WC_Order_Item_Product $item){
  $total = (float) $item->get_total();
  if ($total > 0) return $total;

  $subtotal = (float) $item->get_subtotal();
  if ($subtotal > 0) return $subtotal;

  foreach (['Line Total', 'line_total', 'Total', 'Subtotal', '_line_total', '_line_subtotal'] as $key) {
    $value = rumble_wc_bridge_money($item->get_meta($key));
    if ($value > 0) return $value;
  }

  $qty = max(1, absint($item->get_quantity()));
  $unit = rumble_wc_bridge_item_unit_price($item, $qty);
  return $unit > 0 ? $unit * $qty : 0.0;
}

function rumble_wc_bridge_item_unit_price(WC_Order_Item_Product $item, $qty){
  foreach (['Price Each', 'price_each', 'Unit Price', 'unit_price', 'Price', 'price', '_line_unit_price'] as $key) {
    $value = rumble_wc_bridge_money($item->get_meta($key));
    if ($value > 0) return $value;
  }

  $total = (float) $item->get_total();
  if ($total <= 0) $total = (float) $item->get_subtotal();
  if ($total > 0) return $total / max(1, absint($qty));

  $product = $item->get_product();
  if ($product instanceof WC_Product) {
    $price = (float) $product->get_price();
    if ($price > 0) return $price;
  }

  return 0.0;
}

function rumble_wc_bridge_item_tax(WC_Order_Item_Product $item){
  $tax = (float) $item->get_total_tax();
  if ($tax > 0) return $tax;

  foreach (['Sales Tax', 'sales_tax', 'Tax', 'tax', '_line_tax', '_line_subtotal_tax'] as $key) {
    $value = rumble_wc_bridge_money($item->get_meta($key));
    if ($value > 0) return $value;
  }

  return 0.0;
}

function rumble_wc_bridge_item_meta_url($item, array $keys){
  foreach ($keys as $key) {
    $value = trim((string) $item->get_meta($key));
    if ($value !== '' && filter_var($value, FILTER_VALIDATE_URL)) return $value;
  }
  return '';
}

function rumble_wc_bridge_mockup_svg_sibling_url($url){
  $url = trim((string) $url);
  if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return '';
  $path = (string) wp_parse_url($url, PHP_URL_PATH);
  if ($path === '' || stripos($path, '/sunstreaker-mockups/') === false || !preg_match('/\.png$/i', $path)) return '';
  return (string) preg_replace('/\.png((?:\?.*)?)$/i', '.svg$1', $url);
}

function rumble_wc_bridge_best_mockup_url($item){
  $svg = rumble_wc_bridge_item_meta_url($item, ['_sunstreaker_mockup_svg_url']);
  if ($svg !== '') return $svg;

  $png = rumble_wc_bridge_item_meta_url($item, ['_sunstreaker_mockup_png_url', 'mockup_url', 'Mockup']);
  $derived_svg = rumble_wc_bridge_mockup_svg_sibling_url($png);
  if ($derived_svg !== '') return $derived_svg;
  if ($png !== '') return $png;

  return rumble_wc_bridge_item_meta_url($item, [
    '_mockup_image_url',
    '_frenzy_rendered_image_url',
    '_sunstreaker_preview_image_url',
    'Variation Image URL',
    'Product Image',
    'product_image_full',
  ]);
}

function rumble_wc_bridge_affiliate_sku($item){
  $sku = rumble_wc_bridge_first_item_meta($item, ['aff_sku', 'Affiliate SKU', 'resolved_sku', 'bb_sku', 'Variation SKU']);
  if ($sku !== '') return $sku;

  $site = strtolower(rumble_wc_bridge_first_item_meta($item, ['Site Slug', 'site_slug']));
  $product_id = rumble_wc_bridge_first_item_meta($item, ['Affiliate Product ID', 'aff_product_id']);
  $variation_id = rumble_wc_bridge_first_item_meta($item, ['Affiliate Variation ID', 'aff_variation_id']);
  return ($site !== '' && $product_id !== '' && $variation_id !== '') ? "{$site}-{$product_id}-{$variation_id}" : '';
}

function rumble_wc_bridge_site_slug_from_affiliate_sku($sku){
  $sku = strtolower(rumble_wc_bridge_clean($sku));
  if ($sku === '') return '';

  if (preg_match('/^([a-z0-9-]+)-\d+(?:-\d+)?$/', $sku, $match)) {
    return sanitize_key($match[1]);
  }

  return '';
}

function rumble_wc_bridge_site_slug_from_url($url){
  $url = trim((string) $url);
  if ($url === '') return '';

  $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
  if ($host === '') return '';
  if (preg_match('/^([a-z0-9-]+)\.thebeartraxs\.com$/', $host, $match)) {
    return sanitize_key($match[1]);
  }

  return '';
}

function rumble_wc_bridge_site_slug_from_text($text){
  $text = strtolower(trim((string) $text));
  if ($text === '') return '';

  if (preg_match('/\b([a-z0-9-]+)\.thebeartraxs\.com\b/', $text, $match)) {
    return sanitize_key($match[1]);
  }

  return '';
}

function rumble_wc_bridge_item_affiliate_site_slug($item){
  $slug = sanitize_key(rumble_wc_bridge_first_item_meta($item, ['Site Slug', 'site_slug']));
  if ($slug !== '') return $slug;

  foreach (['aff_sku', 'Affiliate SKU', 'resolved_sku', 'bb_sku', 'Variation SKU', 'Parent SKU', 'SKU', '_sku', 'sku'] as $key) {
    $slug = rumble_wc_bridge_site_slug_from_affiliate_sku($item->get_meta($key));
    if ($slug !== '') return $slug;
  }

  $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
  if ($product instanceof WC_Product) {
    foreach (['aff_sku', 'resolved_sku', 'bb_sku', 'Variation SKU', 'Parent SKU', 'SKU', '_sku', 'sku'] as $key) {
      $slug = rumble_wc_bridge_site_slug_from_affiliate_sku($product->get_meta($key));
      if ($slug !== '') return $slug;
    }

    $product_sku = rumble_wc_bridge_site_slug_from_affiliate_sku($product->get_sku());
    if ($product_sku !== '') return $product_sku;
  }

  return '';
}

function rumble_wc_bridge_vendor_item_from_production($production){
  $production = rumble_wc_bridge_clean($production);
  if ($production === '') return ['vendor' => '', 'item_code' => ''];

  $first_line = trim((string) strtok(str_replace(["\r\n", "\r"], "\n", $production), "\n"));
  $source = $first_line !== '' ? $first_line : $production;

  if (preg_match('/^\s*([A-Za-z][A-Za-z0-9&.\' ]+?)\s*\(\s*([A-Za-z0-9][A-Za-z0-9._-]*)\s*\)/', $source, $match)) {
    return ['vendor' => trim($match[1]), 'item_code' => trim($match[2])];
  }

  if (preg_match('/^\s*([A-Za-z][A-Za-z0-9&.\' ]+?)\s*(?:[-–—|:\/]\s+|\s{2,})([A-Za-z0-9][A-Za-z0-9._-]*)\b/', $source, $match)) {
    return ['vendor' => trim($match[1]), 'item_code' => trim($match[2])];
  }

  if (preg_match('/^\s*([A-Za-z][A-Za-z0-9&.\']*)\s+([A-Za-z]{1,6}[0-9][A-Za-z0-9._-]*)\b/', $source, $match)) {
    return ['vendor' => trim($match[1]), 'item_code' => trim($match[2])];
  }

  return ['vendor' => '', 'item_code' => ''];
}

function rumble_wc_bridge_vendor_item_from_order_item(WC_Order_Item_Product $item, array $production_item = []){
  $production_vendor = rumble_wc_bridge_clean($production_item['vendor'] ?? '');
  $production_item_code = rumble_wc_bridge_clean($production_item['item_code'] ?? '');

  $vendor_keys = [
    'Vendor', 'vendor', 'vendor_id', 'vendor id', 'vendor number',
    'Vendor Code', 'vendor_code', 'vendor code', 'vendorcode', 'Parent SKU',
    'quality', 'quality code',
  ];
  $item_keys = [
    'Item Code', 'item_code', 'vendor_item', 'vendor_item_code',
    'vendor item code', 'vendor sku', 'vendor_sku', 'Vendor Item', 'vendor item',
  ];

  $vendor_source = rumble_wc_bridge_first_item_or_product_meta($item, $vendor_keys);
  $item_source = rumble_wc_bridge_first_item_or_product_meta($item, $item_keys);
  $parsed_vendor = rumble_wc_bridge_parse_vendor_code($vendor_source);
  $parsed_item = rumble_wc_bridge_parse_vendor_code($item_source);

  $vendor = $production_vendor ?: ($parsed_vendor['vendor'] ?: $vendor_source);
  $item_code = $production_item_code ?: ($parsed_item['item_code'] ?: ($parsed_vendor['item_code'] ?: $item_source));

  if ($vendor === '') {
    $vendor = rumble_wc_bridge_first_item_meta($item, ['Site Slug', 'site_slug']);
  }
  if ($item_code === '') {
    $item_code = rumble_wc_bridge_first_item_or_product_meta($item, ['Variation SKU']);
  }

  return [
    'vendor' => $vendor,
    'item_code' => $item_code,
  ];
}

function rumble_wc_bridge_size_bucket($size){
  $size = strtoupper(trim((string) $size));
  $size = preg_replace('/\s+/', ' ', $size);
  if ($size === 'XS' || $size === 'X-SMALL' || $size === 'X SMALL' || $size === 'EXTRA SMALL') return 'xs';
  if ($size === 'S' || $size === 'SM' || $size === 'SMALL') return 's';
  if ($size === 'M' || $size === 'MED' || $size === 'MEDIUM') return 'm';
  if ($size === 'L' || $size === 'LG' || $size === 'LARGE') return 'l';
  if ($size === 'XL' || $size === 'X-LARGE' || $size === 'X LARGE' || $size === 'EXTRA LARGE') return 'xl';
  return $size !== '' ? 'other' : '';
}

function rumble_wc_bridge_size_breakdown($item, $qty){
  $sizes = ['xs' => 0, 's' => 0, 'm' => 0, 'l' => 0, 'xl' => 0, 'other' => 0];

  foreach (['xs' => ['XS', 'X-Small', 'Extra Small'], 's' => ['S', 'Small'], 'm' => ['M', 'Medium'], 'l' => ['L', 'Large'], 'xl' => ['XL', 'X-Large'], 'other' => ['Other']] as $bucket => $keys) {
    foreach ($keys as $key) {
      $value = absint($item->get_meta($key));
      if ($value > 0) $sizes[$bucket] += $value;
    }
  }

  $raw = rumble_wc_bridge_first_item_meta($item, [
    'Sizes', 'Size', 'size', 'pa_size', 'attribute_pa_size', 'variation_size', 'Variation Size',
  ]);
  if ($raw !== '') {
    $matched = false;
    if (preg_match_all('/([A-Za-z0-9\-\s]+?)\s*[:xX-]\s*(\d+)/', $raw, $matches, PREG_SET_ORDER)) {
      foreach ($matches as $match) {
        $bucket = rumble_wc_bridge_size_bucket($match[1]);
        if ($bucket === '') continue;
        $sizes[$bucket] += absint($match[2]);
        $matched = true;
      }
    }
    if (!$matched) {
      $bucket = rumble_wc_bridge_size_bucket($raw);
      if ($bucket !== '') $sizes[$bucket] += max(1, absint($qty));
    }
  }

  return $sizes;
}

function rumble_wc_bridge_art_links($item){
  $located = [];
  foreach (['front', 'back'] as $location) {
    $url = esc_url_raw((string) $item->get_meta('_sunstreaker_'.$location.'_art_url', true));
    if ($url !== '') $located[] = ['url' => $url, 'drive_id' => '', 'type' => 'file', 'location' => $location];
  }
  if (function_exists('rumble_order_item_art_links') && $item instanceof WC_Order_Item_Product) {
    $links = rumble_order_item_art_links($item);
    if (!empty($links)) {
      $urls = array_column($located, 'url');
      return array_merge($located, array_values(array_filter($links, static function ($link) use ($urls) {
        return !in_array($link['url'], $urls, true);
      })));
    }
  }

  if ($located) return $located;

  if (function_exists('rumble_new_order_art_links')) {
    foreach (['_rumble_art_links', 'Art Links', 'art_links', 'Art Upload'] as $key) {
      $links = rumble_new_order_art_links($item->get_meta($key, true));
      if (!empty($links)) return $links;
    }
  }

  $mockup = rumble_wc_bridge_best_mockup_url($item);
  if ($mockup === '') return [];
  return [[
    'url' => esc_url_raw($mockup),
    'drive_id' => '',
    'type' => 'file',
  ]];
}

function rumble_wc_bridge_date_value($value){
  $value = rumble_wc_bridge_clean($value);
  if ($value === '') return '';
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return $value;
  $timestamp = strtotime($value);
  return $timestamp ? date('Y-m-d', $timestamp) : '';
}

function rumble_wc_bridge_order_has_affiliate_markers(WC_Order $order){
  if ((string) $order->get_meta('_affiliate_meta_id') !== '') return true;
  foreach ([
    '_swhub_affiliate_site_slug',
    '_swhub_affiliate_site_url',
    '_swhub_affiliate_store_name',
    '_rumble_affiliate_site_slug',
    '_rumble_affiliate_site_url',
    '_rumble_affiliate_store_name',
    '_rumble_store_closing_date',
  ] as $key) {
    if (rumble_wc_bridge_clean($order->get_meta($key)) !== '') return true;
  }
  foreach (['_swhub_affiliate_site_url', '_rumble_affiliate_site_url', 'site_url', '_rumble_job_name'] as $key) {
    if (rumble_wc_bridge_site_slug_from_url($order->get_meta($key)) !== '') return true;
  }
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    foreach (['job_name', 'company', 'notes', 'private_notes', 'site_url', 'store_name'] as $key) {
      if (rumble_wc_bridge_site_slug_from_text($payload[$key] ?? '') !== '') return true;
    }
  }
  foreach ($order->get_items('line_item') as $item) {
    if (rumble_wc_bridge_item_affiliate_site_slug($item) !== '') return true;
    foreach (['Site Slug', 'site_slug', 'Affiliate Product ID', 'aff_product_id', 'Affiliate Variation ID', 'aff_variation_id', 'Production', 'Variation SKU', 'Parent SKU', 'SKU', '_sku', 'sku', 'Affiliate SKU', 'aff_sku', 'resolved_sku', 'bb_sku'] as $key) {
      if (rumble_wc_bridge_clean($item->get_meta($key)) !== '') return true;
    }
  }
  return false;
}

function rumble_wc_bridge_existing_affiliate_source_order(WC_Order $order){
  if (!function_exists('wc_get_orders')) return false;
  $source_id = trim((string) $order->get_meta('_affiliate_meta_id'));
  $site_slug = rumble_wc_bridge_order_affiliate_site_slug($order);
  if ($source_id === '' || $site_slug === '') return false;

  $matches = wc_get_orders([
    'limit' => -1,
    'status' => array_keys(wc_get_order_statuses()),
    'meta_key' => '_affiliate_meta_id',
    'meta_value' => $source_id,
    'exclude' => [$order->get_id()],
  ]);
  foreach ($matches as $match) {
    if (!$match instanceof WC_Order) continue;
    if (rumble_wc_bridge_is_popup_master_order($match)) continue;
    if (rumble_wc_bridge_order_affiliate_site_slug($match) !== $site_slug) continue;
    if ($match->get_status() === 'cancelled') continue;
    return $match;
  }
  return false;
}

function rumble_wc_bridge_order_is_rumble_created(WC_Order $order){
  if (!method_exists($order, 'get_created_via')) return false;
  return in_array($order->get_created_via(), ['rumble_new_order', 'rumble_popup_master'], true);
}

function rumble_wc_bridge_order_affiliate_site_slug(WC_Order $order){
  $slug = sanitize_key(rumble_wc_bridge_first_order_meta($order, [
    '_swhub_affiliate_site_slug',
    '_rumble_affiliate_site_slug',
    'site_slug',
  ]));
  if ($slug !== '') return $slug;

  foreach (['_swhub_affiliate_site_url', '_rumble_affiliate_site_url', 'site_url', '_rumble_job_name'] as $key) {
    $slug = rumble_wc_bridge_site_slug_from_url($order->get_meta($key));
    if ($slug !== '') return $slug;
  }

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    foreach (['site_slug', 'site_url', 'job_name', 'company', 'notes', 'private_notes', 'store_name'] as $key) {
      $value = $payload[$key] ?? '';
      $slug = $key === 'site_slug'
        ? sanitize_key((string) $value)
        : rumble_wc_bridge_site_slug_from_text($value);
      if ($slug !== '') return $slug;
    }
  }

  foreach ($order->get_items('line_item') as $item) {
    $slug = rumble_wc_bridge_item_affiliate_site_slug($item);
    if ($slug !== '') return $slug;
  }

  return '';
}

function rumble_wc_bridge_order_affiliate_site_url(WC_Order $order){
  $url = esc_url_raw(rumble_wc_bridge_first_order_meta($order, [
    '_swhub_affiliate_site_url',
    '_rumble_affiliate_site_url',
    'site_url',
  ]));
  if ($url !== '') return untrailingslashit($url);

  $slug = rumble_wc_bridge_order_affiliate_site_slug($order);
  if ($slug === '' || in_array($slug, ['site', 'thebeartraxs'], true)) return '';

  return 'https://' . $slug . '.thebeartraxs.com';
}

function rumble_wc_bridge_store_name_is_slug_fallback(string $store_name, string $slug): bool {
  $store_name = strtolower(trim($store_name));
  $slug = strtolower(trim($slug));
  if ($store_name === '' || $slug === '') return false;

  $normalized_store = preg_replace('/[^a-z0-9]+/', '', $store_name);
  $normalized_slug = preg_replace('/[^a-z0-9]+/', '', str_replace(['-', '_'], ' ', $slug));
  return $normalized_store !== '' && $normalized_store === $normalized_slug;
}

function rumble_wc_bridge_fetch_affiliate_site_title(string $site_url): string {
  $site_url = untrailingslashit(esc_url_raw($site_url));
  if ($site_url === '') return '';

  $cache_key = 'rumble_affiliate_title_' . md5($site_url);
  $cached = get_transient($cache_key);
  if (is_string($cached) && $cached !== '') return $cached;

  $title = '';
  $response = wp_remote_get($site_url . '/wp-json', [
    'timeout' => 10,
    'redirection' => 5,
    'user-agent' => 'BearTraxs Rumble Store Title Resolver',
  ]);
  if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) >= 200 && (int) wp_remote_retrieve_response_code($response) < 300) {
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if (is_array($data)) {
      $title = trim((string) ($data['name'] ?? ''));
    }
  }

  if ($title === '') {
    $response = wp_remote_get($site_url . '/', [
      'timeout' => 10,
      'redirection' => 5,
      'user-agent' => 'BearTraxs Rumble Store Title Resolver',
    ]);
    if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) >= 200 && (int) wp_remote_retrieve_response_code($response) < 300) {
      $html = (string) wp_remote_retrieve_body($response);
      if (preg_match('/<title>(.*?)<\/title>/is', $html, $match)) {
        $title = trim(wp_strip_all_tags(html_entity_decode((string) $match[1], ENT_QUOTES, 'UTF-8')));
        $title = preg_replace('/\s*[|\-].*$/', '', (string) $title);
        $title = trim((string) $title);
      }
    }
  }

  if ($title !== '') {
    set_transient($cache_key, $title, DAY_IN_SECONDS);
  }

  return $title;
}

function rumble_wc_bridge_order_matches_store(WC_Order $order, array $needles){
  $normalized_needles = [];
  foreach ($needles as $needle) {
    $needle = strtolower(trim((string) $needle));
    if ($needle !== '') $normalized_needles[] = $needle;
  }
  if (empty($normalized_needles)) return false;

  $values = [];

  foreach ([
    '_swhub_affiliate_site_slug',
    '_swhub_affiliate_site_url',
    '_swhub_affiliate_store_name',
    '_rumble_affiliate_site_slug',
    '_rumble_affiliate_site_url',
    '_rumble_affiliate_store_name',
    '_rumble_job_name',
    'site_slug',
    'site_url',
    'store_name',
  ] as $key) {
    $value = rumble_wc_bridge_clean($order->get_meta($key));
    if ($value !== '') $values[] = strtolower($value);
  }

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    foreach (['job_name', 'company', 'notes', 'private_notes'] as $key) {
      $value = rumble_wc_bridge_clean($payload[$key] ?? '');
      if ($value !== '') $values[] = strtolower($value);
    }
  }

  foreach ($order->get_items('line_item') as $item) {
    $item_values = [
      rumble_wc_bridge_item_affiliate_site_slug($item),
      rumble_wc_bridge_affiliate_sku($item),
      rumble_wc_bridge_clean($item->get_name()),
    ];
    foreach ([
      'Site Slug', 'site_slug', 'Affiliate SKU', 'aff_sku', 'resolved_sku', 'bb_sku',
      'Variation SKU', 'Parent SKU', 'SKU', '_sku', 'sku', 'Production', 'Vendor Code',
    ] as $key) {
      $item_values[] = rumble_wc_bridge_clean($item->get_meta($key));
    }
    foreach ($item_values as $value) {
      $value = strtolower(trim((string) $value));
      if ($value !== '') $values[] = $value;
    }
  }

  foreach ($values as $value) {
    foreach ($normalized_needles as $needle) {
      if ($needle !== '' && strpos($value, $needle) !== false) return true;
    }
  }

  return false;
}

function rumble_wc_bridge_store_page_candidates(WC_Order $order){
  $site_url = rumble_wc_bridge_order_affiliate_site_url($order);
  if ($site_url === '') return [];

  $candidates = [
    untrailingslashit($site_url) . '/',
    untrailingslashit($site_url) . '/shop/',
  ];

  return array_values(array_unique(array_filter($candidates)));
}

function rumble_wc_bridge_closing_date_cache_key(WC_Order $order){
  $site_url = rumble_wc_bridge_order_affiliate_site_url($order);
  $site_slug = rumble_wc_bridge_order_affiliate_site_slug($order);
  if ($site_url === '' && $site_slug === '') return '';

  return 'rumble_store_close_v4_' . md5($site_url !== '' ? $site_url : $site_slug);
}

function rumble_wc_bridge_format_store_timestamp($timestamp){
  $timestamp = (int) $timestamp;
  if ($timestamp <= 0) return '';
  if (function_exists('wp_date')) return wp_date('Y-m-d', $timestamp, wp_timezone());
  return date('Y-m-d', $timestamp);
}

function rumble_wc_bridge_store_end_of_day_timestamp(string $date): int {
  $date = trim($date);
  if ($date === '') return 0;

  try {
    $tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone(wp_timezone_string() ?: 'UTC');
    $dt = new DateTimeImmutable($date . ' 23:59:59', $tz);
    return $dt->getTimestamp();
  } catch (Throwable $e) {
    return 0;
  }
}

function rumble_wc_bridge_popup_effective_closing_timestamp(array $store_state): int {
  $closing_date = trim((string) ($store_state['closing_date'] ?? ''));
  $closing_timestamp = absint($store_state['closing_timestamp'] ?? 0);
  $end_of_day = rumble_wc_bridge_store_end_of_day_timestamp($closing_date);
  if ($end_of_day <= 0) return $closing_timestamp;
  if ($closing_timestamp <= 0) return $end_of_day;

  $closing_local_date = function_exists('wp_date')
    ? wp_date('Y-m-d H:i:s', $closing_timestamp, wp_timezone())
    : date('Y-m-d H:i:s', $closing_timestamp);

  if (substr($closing_local_date, 0, 10) === $closing_date && substr($closing_local_date, 11) === '00:00:00') {
    return $end_of_day;
  }

  return $closing_timestamp;
}

function rumble_wc_bridge_extract_existing_closing_date(WC_Order $order){
  foreach ([
    '_rumble_store_closing_date',
    '_swhub_store_closing_date',
    'store_closing_date',
    'closing_date',
    '_closing_date',
  ] as $key) {
    $value = rumble_wc_bridge_date_value($order->get_meta($key));
    if ($value !== '') return $value;
  }

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    foreach (['store_closing_date', 'closing_date', 'terminal_date', 'end_date'] as $key) {
      $value = rumble_wc_bridge_date_value($payload[$key] ?? '');
      if ($value !== '') return $value;
    }
  }

  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    foreach (['Store Closing Date', 'store_closing_date', 'Closing Date', 'closing_date', 'Terminal Date', 'terminal_date'] as $key) {
      $value = rumble_wc_bridge_date_value($item->get_meta($key));
      if ($value !== '') return $value;
    }
  }

  return '';
}

function rumble_wc_bridge_html_indicates_popup_store($html){
  $html = strtolower((string) $html);
  if ($html === '') return false;

  return strpos($html, 'data-popup-store="1"') !== false
    || strpos($html, 'data-popup-store-close=') !== false
    || strpos($html, 'btx-popup-store-banner') !== false
    || strpos($html, 'btx-popup-store-active') !== false;
}

function rumble_wc_bridge_parse_store_closing_timestamp_from_html($html): int {
  $html = (string) $html;
  if ($html === '') return 0;

  if (preg_match_all('/data-popup-store-close=["\'](\d{10,16})["\']/i', $html, $matches)) {
    $timestamps = [];
    foreach ((array) ($matches[1] ?? []) as $raw) {
      $timestamp = (int) trim((string) $raw);
      if ($timestamp > 9999999999) $timestamp = (int) floor($timestamp / 1000);
      if ($timestamp > 0) $timestamps[] = $timestamp;
    }
    if ($timestamps) return min($timestamps);
  }

  if (preg_match_all('/<time[^>]*datetime=["\']([^"\']+)["\']/i', $html, $matches)) {
    $timestamps = [];
    foreach ((array) ($matches[1] ?? []) as $raw) {
      $raw = trim((string) $raw);
      if (!preg_match('/[T\s]\d{1,2}:\d{2}/', $raw)) continue;
      $timestamp = strtotime($raw);
      if ($timestamp) $timestamps[] = $timestamp;
    }
    if ($timestamps) return min($timestamps);
  }

  // A date without a time is not an exact popup closing timestamp. Do not
  // invent an end-of-day time for routing or consolidation.
  return 0;
}

function rumble_wc_bridge_parse_store_closing_date_from_html($html){
  $html = (string) $html;
  if ($html === '') return '';

  if (preg_match_all('/data-popup-store-close=["\'](\d{10,16})["\']/i', $html, $matches)) {
    $best = '';
    foreach ((array) ($matches[1] ?? []) as $raw) {
      $timestamp = (int) trim((string) $raw);
      if ($timestamp > 9999999999) $timestamp = (int) floor($timestamp / 1000);
      $candidate = rumble_wc_bridge_format_store_timestamp($timestamp);
      if ($candidate !== '' && ($best === '' || $candidate < $best)) $best = $candidate;
    }
    if ($best !== '') return $best;
  }

  if (preg_match_all('/<time[^>]*datetime=["\']([^"\']+)["\']/i', $html, $matches)) {
    $best = '';
    foreach ((array) ($matches[1] ?? []) as $raw) {
      $timestamp = strtotime(trim((string) $raw));
      if (!$timestamp) continue;
      $candidate = rumble_wc_bridge_format_store_timestamp($timestamp);
      if ($candidate !== '' && ($best === '' || $candidate < $best)) $best = $candidate;
    }
    if ($best !== '') return $best;
  }

  if (preg_match_all('/data-terminal-date=["\']([^"\']+)["\']/i', $html, $matches)) {
    $best = '';
    foreach ((array) ($matches[1] ?? []) as $raw) {
      $timestamp = strtotime(str_replace('/', '-', trim((string) $raw)));
      if (!$timestamp) continue;
      $candidate = gmdate('Y-m-d', $timestamp);
      if ($best === '' || $candidate < $best) $best = $candidate;
    }
    if ($best !== '') return $best;
  }

  $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');
  $text = preg_replace('/\s+/', ' ', (string) $text);
  if (!is_string($text) || $text === '') return '';

  $patterns = [
    '/(?:store\s+)?closes?(?:\s+on|\s*:)?\s+([A-Z][a-z]{2,8}\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s*\(?\d{1,2}\/\d{1,2}\/\d{2,4}\)?)?)/i',
    '/(?:store\s+)?closes?(?:\s+on|\s*:)?\s+([A-Z][a-z]{2,8}\s+\d{1,2},\s+\d{4})/i',
    '/closing\s+date(?:\s*:)?\s+([A-Z][a-z]{2,8}\s+\d{1,2},\s+\d{4})/i',
    '/(?:store\s+)?closed\s+as\s+of(?:\s*:)?\s+([A-Z][a-z]{2,8}\s+\d{1,2},\s+\d{4})/i',
    '/(?:store\s+)?closed(?:\s+on|\s*:)?\s+([A-Z][a-z]{2,8}\s+\d{1,2},\s+\d{4})/i',
    '/(?:store\s+)?ends?(?:\s+on|\s*:)?\s+([A-Z][a-z]{2,8}\s+\d{1,2},\s+\d{4})/i',
    '/(?:store\s+)?closes?(?:\s+on|\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{2})/i',
    '/closing\s+date(?:\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{2})/i',
    '/(?:store\s+)?closed\s+as\s+of(?:\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{2,4})/i',
    '/(?:store\s+)?closed(?:\s+on|\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{2,4})/i',
    '/(?:store\s+)?ends?(?:\s+on|\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{2})/i',
    '/(?:store\s+)?closes?(?:\s+on|\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{4})/i',
    '/closing\s+date(?:\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{4})/i',
    '/(?:store\s+)?ends?(?:\s+on|\s*:)?\s+(\d{1,2}\/\d{1,2}\/\d{4})/i',
  ];

  foreach ($patterns as $pattern) {
    if (!preg_match($pattern, $text, $match)) continue;
    $raw = trim((string) ($match[1] ?? ''));
    $raw = preg_replace('/(\d)(st|nd|rd|th)\b/i', '$1', $raw);
    if (preg_match('/\((\d{1,2}\/\d{1,2}\/\d{2,4})\)/', $raw, $inner_match)) {
      $raw = $inner_match[1];
    }
    $timestamp = strtotime($raw);
    if (!$timestamp) continue;
    return gmdate('Y-m-d', $timestamp);
  }

  return '';
}

function rumble_wc_bridge_order_affiliate_store_name(WC_Order $order){
  $store_name = rumble_wc_bridge_first_order_meta($order, [
    '_swhub_affiliate_store_name',
    '_rumble_affiliate_store_name',
    'store_name',
  ]);
  $slug = rumble_wc_bridge_order_affiliate_site_slug($order);
  $site_url = rumble_wc_bridge_order_affiliate_site_url($order);

  if ($site_url !== '' && ($store_name === '' || rumble_wc_bridge_store_name_is_slug_fallback($store_name, $slug))) {
    $site_title = rumble_wc_bridge_fetch_affiliate_site_title($site_url);
    if ($site_title !== '') return $site_title;
  }

  if ($store_name !== '') return $store_name;
  if ($slug === '') return '';

  return ucwords(str_replace(['-', '_'], ' ', $slug));
}

function rumble_wc_bridge_affiliate_job_name(WC_Order $order){
  $store_name = rumble_wc_bridge_order_affiliate_store_name($order);
  if ($store_name !== '') return $store_name;

  $site_url = rumble_wc_bridge_order_affiliate_site_url($order);
  if ($site_url !== '') return untrailingslashit($site_url) . '/';

  return rumble_wc_bridge_order_affiliate_site_slug($order);
}

function rumble_wc_bridge_affiliate_fulfillment(WC_Order $order){
  $result = ['pickup' => '', 'ship' => '', 'deliver' => ''];

  foreach ($order->get_shipping_methods() as $method) {
    if (!$method instanceof WC_Order_Item_Shipping) continue;
    $method_id = strtolower(rumble_wc_bridge_clean($method->get_method_id()));
    $method_title = strtolower(rumble_wc_bridge_clean($method->get_method_title()));
    $combined = trim($method_id . ' ' . $method_title);
    if ($combined === '') continue;

    if (preg_match('/pickup|local[_ -]?pickup/', $combined)) {
      $result['pickup'] = '1';
      return $result;
    }

    if (preg_match('/deliver|delivery/', $combined)) {
      $result['deliver'] = '1';
      return $result;
    }

    if (preg_match('/ship|shipping|flat_rate|free_shipping|local_delivery/', $combined)) {
      $result['ship'] = '1';
      return $result;
    }
  }

  if (trim($order->get_shipping_address_1() . $order->get_shipping_postcode()) !== '') {
    $result['ship'] = '1';
  }

  return $result;
}

function rumble_wc_bridge_fetch_store_closing_state(WC_Order $order, bool $force_refresh = false){
  $cache_key = rumble_wc_bridge_closing_date_cache_key($order);
  if (!$force_refresh && $cache_key !== '') {
    $cached = get_transient($cache_key);
    if (is_array($cached)) return $cached;
  }

  $state = [
    'site_slug' => rumble_wc_bridge_order_affiliate_site_slug($order),
    'site_url' => rumble_wc_bridge_order_affiliate_site_url($order),
    'closing_date' => rumble_wc_bridge_extract_existing_closing_date($order),
    'closing_timestamp' => absint($order->get_meta('_rumble_store_closing_timestamp')),
    'closing_date_source' => rumble_wc_bridge_extract_existing_closing_date($order) !== '' ? 'existing' : '',
    'is_popup' => (string) $order->get_meta('_rumble_store_type') === 'popup',
    'page_reachable' => false,
    'matched_live_closing_date' => false,
    'checked_at' => current_time('mysql'),
  ];

  foreach (rumble_wc_bridge_store_page_candidates($order) as $url) {
    $response = wp_remote_get($url, [
      'timeout' => 10,
      'redirection' => 5,
      'user-agent' => 'BearTraxs Rumble Store Classifier',
    ]);
    if (is_wp_error($response)) continue;

    $status_code = (int) wp_remote_retrieve_response_code($response);
    if ($status_code < 200 || $status_code >= 300) continue;
    $state['page_reachable'] = true;

    $body = wp_remote_retrieve_body($response);
    $closing_date = rumble_wc_bridge_parse_store_closing_date_from_html($body);
    $closing_timestamp = rumble_wc_bridge_parse_store_closing_timestamp_from_html($body);
    $is_popup = rumble_wc_bridge_html_indicates_popup_store($body);
    if ($is_popup) $state['is_popup'] = true;
    if ($closing_date === '' && !$closing_timestamp) continue;
    $state['site_url'] = untrailingslashit($url);
    $state['closing_date'] = $closing_date ?: wp_date('Y-m-d', $closing_timestamp, wp_timezone());
    $state['closing_timestamp'] = $closing_timestamp;
    $state['closing_date_source'] = 'live_page';
    $state['matched_live_closing_date'] = true;
    if (!$is_popup && $state['is_popup'] !== true) $state['is_popup'] = false;
    break;
  }

  if ($cache_key !== '') {
    set_transient($cache_key, $state, HOUR_IN_SECONDS);
  }

  return $state;
}

function rumble_wc_bridge_has_store_snapshot(WC_Order $order): bool {
  return in_array((string) $order->get_meta('_rumble_store_type'), ['popup', 'store'], true);
}

function rumble_wc_bridge_capture_store_snapshot(WC_Order $order): bool {
  if (!rumble_wc_bridge_order_has_affiliate_markers($order)) return false;
  $has_snapshot = rumble_wc_bridge_has_store_snapshot($order);
  if ($has_snapshot && (string) $order->get_meta('_rumble_store_type') === 'popup') return false;

  // A prior generic "store" snapshot is not authoritative when the live
  // affiliate page identifies an open popup. This can happen when the order's
  // REST metadata arrives in a separate request.
  $store_state = rumble_wc_bridge_fetch_store_closing_state($order, true);
  if ($has_snapshot && empty($store_state['is_popup'])) return false;
  foreach ([
    '_rumble_affiliate_site_slug' => (string) ($store_state['site_slug'] ?? ''),
    '_rumble_affiliate_site_url' => (string) ($store_state['site_url'] ?? ''),
    '_rumble_affiliate_store_name' => rumble_wc_bridge_order_affiliate_store_name($order),
    '_rumble_store_closing_date' => (string) ($store_state['closing_date'] ?? ''),
    '_rumble_store_closing_timestamp' => absint($store_state['closing_timestamp'] ?? 0),
    '_rumble_store_type' => !empty($store_state['is_popup']) ? 'popup' : 'store',
    '_rumble_store_checked_at' => (string) ($store_state['checked_at'] ?? ''),
    '_rumble_store_classified_at' => current_time('mysql'),
  ] as $key => $value) {
    $order->update_meta_data($key, $value);
  }
  $order->delete_meta_data('_rumble_affiliate_snapshot_pending');
  return true;
}

function rumble_wc_bridge_snapshot_store_state(WC_Order $order): array {
  $store_type = (string) $order->get_meta('_rumble_store_type');
  $closing_date = rumble_wc_bridge_extract_existing_closing_date($order);
  $closing_timestamp = absint($order->get_meta('_rumble_store_closing_timestamp'));

  if ($closing_date === '' && $closing_timestamp > 0) {
    $closing_date = rumble_wc_bridge_format_store_timestamp($closing_timestamp);
  }

  return [
    'site_slug' => rumble_wc_bridge_order_affiliate_site_slug($order),
    'site_url' => rumble_wc_bridge_order_affiliate_site_url($order),
    'closing_date' => $closing_date,
    'closing_timestamp' => $closing_timestamp,
    'is_popup' => $store_type === 'popup',
    'page_reachable' => false,
    'matched_live_closing_date' => false,
    'checked_at' => (string) $order->get_meta('_rumble_store_checked_at'),
  ];
}

function rumble_wc_bridge_defer_popup_source_order(WC_Order $order, string $reason = ''): void {
  if (rumble_wc_bridge_is_popup_master_order($order)) return;
  $order->update_meta_data('_rumble_popup_deferred', '1');
  $order->update_meta_data('_rumble_popup_deferred_at', current_time('mysql'));
  if ($reason !== '') $order->update_meta_data('_rumble_popup_deferred_reason', $reason);
  if ($order->get_status() !== 'cancelled') $order->set_status('cancelled');
  $order->save();
}

function rumble_wc_bridge_resolve_popup_source_master(WC_Order $source) {
  $master_id = absint($source->get_meta('_rumble_popup_master_order_id'));
  $master = $master_id > 0 ? wc_get_order($master_id) : false;
  if ($master instanceof WC_Order && rumble_wc_bridge_is_verified_popup_master_order($master)) return $master;

  if ($master instanceof WC_Order) {
    $replacement_id = absint($master->get_meta('_rumble_popup_duplicate_of'));
    $replacement = $replacement_id > 0 ? wc_get_order($replacement_id) : false;
    if ($replacement instanceof WC_Order && rumble_wc_bridge_is_verified_popup_master_order($replacement)) return $replacement;
  }
  return false;
}

function rumble_wc_bridge_imported_order_status(WC_Order $order){
  if (rumble_wc_bridge_order_is_rumble_created($order)) return 'pending';
  if (absint($order->get_meta('_rumble_popup_duplicate_of')) > 0) return 'cancelled';
  if (!rumble_wc_bridge_is_popup_master_order($order) && !empty(rumble_wc_bridge_snapshot_store_state($order)['is_popup'])) return 'cancelled';
  if (rumble_wc_bridge_is_consolidated_popup_source($order)) return $order->get_status();

  if (!rumble_wc_bridge_order_has_affiliate_markers($order)) return 'on-hold';

  $store_state = rumble_wc_bridge_snapshot_store_state($order);
  $closing_timestamp = absint($store_state['closing_timestamp'] ?? 0);
  $created = $order->get_date_created();
  $created_timestamp = $created ? $created->getTimestamp() : 0;
  return 'on-hold';
}

function rumble_wc_bridge_is_popup_master_order(WC_Order $order): bool {
  return (string) $order->get_meta('_rumble_popup_master_order') === '1';
}

function rumble_wc_bridge_order_has_popup_master_signature(WC_Order $order): bool {
  $source_ids = rumble_wc_bridge_popup_master_source_order_ids($order);
  if ($source_ids) return true;

  if (method_exists($order, 'get_created_via') && (string) $order->get_created_via() === 'rumble_popup_master') {
    return true;
  }

  $private_notes = (string) $order->get_meta('_rumble_private_notes');
  if ($private_notes === '') {
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    if (is_array($payload)) {
      $private_notes = (string) ($payload['private_notes'] ?? '');
    }
  }

  return stripos($private_notes, 'Popup store master order.') !== false;
}

function rumble_wc_bridge_is_verified_popup_master_order(WC_Order $order): bool {
  if (!rumble_wc_bridge_is_popup_master_order($order)) return false;
  return rumble_wc_bridge_order_has_popup_master_signature($order);
}

function rumble_wc_bridge_normalize_popup_master_order(WC_Order $order): void {
  if (!rumble_wc_bridge_is_popup_master_order($order)) return;

  $changed = false;
  $order_id = (int) $order->get_id();
  $popup_site_slug = sanitize_key((string) $order->get_meta('_rumble_popup_master_store_slug'));
  $popup_store_name = rumble_wc_bridge_clean($order->get_meta('_rumble_popup_master_store_name'));
  $popup_closing_date = rumble_wc_bridge_clean($order->get_meta('_rumble_popup_master_closing_date'));

  if (absint($order->get_meta('_rumble_popup_master_order_id')) === $order_id) {
    $order->delete_meta_data('_rumble_popup_master_order_id');
    $order->delete_meta_data('_rumble_popup_consolidated');
    $order->delete_meta_data('_rumble_popup_consolidated_at');
    $changed = true;
  }

  $source_ids = rumble_wc_bridge_popup_master_source_order_ids($order);
  if ($source_ids) {
    $normalized = array_values(array_filter(array_map('absint', $source_ids), function($source_id) use ($order_id){
      return $source_id > 0 && $source_id !== $order_id;
    }));
    if ($normalized !== $source_ids) {
      $order->update_meta_data('_rumble_popup_master_source_order_ids', wp_json_encode($normalized));
      $changed = true;
    }
  }

  if ($popup_site_slug !== '' && (string) $order->get_meta('_rumble_affiliate_site_slug') !== $popup_site_slug) {
    $order->update_meta_data('_rumble_affiliate_site_slug', $popup_site_slug);
    $changed = true;
  }
  if ($popup_store_name !== '' && (string) $order->get_meta('_rumble_affiliate_store_name') !== $popup_store_name) {
    $order->update_meta_data('_rumble_affiliate_store_name', $popup_store_name);
    $changed = true;
  }
  if ($popup_closing_date !== '' && (string) $order->get_meta('_rumble_store_closing_date') !== $popup_closing_date) {
    $order->update_meta_data('_rumble_store_closing_date', $popup_closing_date);
    $changed = true;
  }
  if ((string) $order->get_meta('_rumble_store_type') !== 'popup') {
    $order->update_meta_data('_rumble_store_type', 'popup');
    $changed = true;
  }
  // A popup master starts in Order Goods, but Rumble owns its production
  // status after that. Do not reset Processing/Completed during refreshes.
  if (in_array($order->get_status(), ['pending', 'ecom'], true)) {
    $order->set_status('on-hold');
    if (function_exists('rumble_log_event')) {
      rumble_log_event('popup_master_normalized', 'Popup master restored to Order Goods.', [
        'allow_system' => true,
        'object_type' => 'order',
        'object_id' => $order_id,
      ]);
    }
    $changed = true;
  }

  if ($changed) {
    $order->save();
  }
}

function rumble_wc_bridge_is_consolidated_popup_source(WC_Order $order): bool {
  if (rumble_wc_bridge_is_popup_master_order($order)) {
    rumble_wc_bridge_normalize_popup_master_order($order);
    return false;
  }
  return absint($order->get_meta('_rumble_popup_master_order_id')) > 0;
}

function rumble_wc_bridge_closed_popup_store_state(array $store_state): bool {
  $closing_timestamp = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
  return !empty($store_state['is_popup'])
    && $closing_timestamp > 0
    && $closing_timestamp <= current_time('timestamp', true);
}

function rumble_wc_bridge_popup_master_group_key(string $site_slug, int $closing_timestamp): string {
  return sanitize_key($site_slug).'|'.absint($closing_timestamp);
}

function rumble_wc_bridge_popup_master_group_key_from_state(array $store_state): string {
  $site_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
  $closing_timestamp = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
  return rumble_wc_bridge_popup_master_group_key($site_slug, $closing_timestamp);
}

function rumble_wc_bridge_popup_master_completion_option_key(string $site_slug, int $closing_timestamp): string {
  return 'rumble_popup_master_completed_' . md5(rumble_wc_bridge_popup_master_group_key($site_slug, $closing_timestamp));
}

function rumble_wc_bridge_popup_manifest_fallback_grace_period(): int {
  $default = 12 * HOUR_IN_SECONDS;
  return max(HOUR_IN_SECONDS, (int) apply_filters('rumble_popup_manifest_fallback_grace_period', $default));
}

function rumble_wc_bridge_popup_manifest_missing_fallback_ready(array $store_state, array $group_orders): bool {
  $site_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
  $closing_date = trim((string) ($store_state['closing_date'] ?? ''));
  $closing_timestamp = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
  if ($site_slug === '' || $closing_date === '' || $closing_timestamp <= 0 || !$group_orders) return false;
  if ($closing_timestamp > (current_time('timestamp', true) - rumble_wc_bridge_popup_manifest_fallback_grace_period())) return false;

  foreach ($group_orders as $order) {
    if (!$order instanceof WC_Order) return false;
    $snapshot = rumble_wc_bridge_snapshot_store_state($order);
    if (sanitize_key((string) ($snapshot['site_slug'] ?? '')) !== $site_slug) return false;
    if (rumble_wc_bridge_popup_effective_closing_timestamp($snapshot) !== $closing_timestamp) return false;
  }

  return true;
}

function rumble_wc_bridge_get_popup_master_completion(string $site_slug, int $closing_timestamp): array {
  $value = get_option(rumble_wc_bridge_popup_master_completion_option_key($site_slug, $closing_timestamp), []);
  return is_array($value) ? $value : [];
}

function rumble_wc_bridge_mark_popup_master_completed(string $site_slug, int $closing_timestamp, WC_Order $master, array $source_ids): void {
  update_option(rumble_wc_bridge_popup_master_completion_option_key($site_slug, $closing_timestamp), [
    'master_order_id' => (int) $master->get_id(),
    'source_order_ids' => array_values(array_unique(array_filter(array_map('absint', $source_ids)))),
    'completed_at' => current_time('mysql'),
  ], false);
}

function rumble_wc_bridge_popup_master_already_completed(string $site_slug, int $closing_timestamp): bool {
  $completion = rumble_wc_bridge_get_popup_master_completion($site_slug, $closing_timestamp);
  if (empty($completion['master_order_id'])) return false;
  $master = function_exists('wc_get_order') ? wc_get_order(absint($completion['master_order_id'])) : false;
  return $master instanceof WC_Order && rumble_wc_bridge_is_verified_popup_master_order($master);
}

function rumble_wc_bridge_backfill_popup_master_completion_markers(): void {
  if (!function_exists('wc_get_orders')) return;

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'ASC',
    'status' => array_keys(wc_get_order_statuses()),
  ]);

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (!rumble_wc_bridge_is_verified_popup_master_order($order)) continue;

    $site_slug = sanitize_key((string) $order->get_meta('_rumble_popup_master_store_slug'));
    $closing_timestamp = absint($order->get_meta('_rumble_popup_master_closing_timestamp'));
    if ($site_slug === '' || $closing_timestamp <= 0) continue;
    if (rumble_wc_bridge_popup_master_already_completed($site_slug, $closing_timestamp)) continue;

    rumble_wc_bridge_mark_popup_master_completed(
      $site_slug,
      $closing_timestamp,
      $order,
      rumble_wc_bridge_popup_master_source_order_ids($order)
    );
  }
}

function rumble_wc_bridge_popup_master_source_order_ids(WC_Order $order): array {
  $raw = $order->get_meta('_rumble_popup_master_source_order_ids');
  if (is_array($raw)) {
    return array_values(array_filter(array_map('absint', $raw)));
  }
  $decoded = json_decode((string) $raw, true);
  if (is_array($decoded)) {
    return array_values(array_filter(array_map('absint', $decoded)));
  }
  return array_values(array_filter(array_map('absint', preg_split('/[\s,]+/', (string) $raw))));
}

function rumble_wc_bridge_popup_master_origin_snapshot(WC_Order $order): array {
  $raw = $order->get_meta('_rumble_popup_master_origin_snapshot');
  if (is_array($raw)) return $raw;
  $decoded = json_decode((string) $raw, true);
  return is_array($decoded) ? $decoded : [];
}

function rumble_wc_bridge_popup_master_capture_origin_snapshot(WC_Order $order): array {
  $existing = rumble_wc_bridge_popup_master_origin_snapshot($order);
  if ($existing) return $existing;

  $lines = function_exists('rumble_workorders_lines_for_order') ? rumble_workorders_lines_for_order($order) : [];
  $snapshot = [
    'order_id' => (int) $order->get_id(),
    'order_number' => (string) $order->get_order_number(),
    'grand_total' => (float) $order->get_total(),
    'lines' => is_array($lines) ? $lines : [],
  ];
  $order->update_meta_data('_rumble_popup_master_origin_snapshot', wp_json_encode($snapshot));
  $order->save();
  return $snapshot;
}

function rumble_wc_bridge_popup_master_source_ids_from_orders(array $orders): array {
  $source_ids = [];
  foreach ($orders as $order) {
    if ($order instanceof WC_Order) $source_ids[] = (int) $order->get_id();
  }
  $source_ids = array_values(array_unique(array_filter($source_ids)));
  sort($source_ids, SORT_NUMERIC);
  return $source_ids;
}

function rumble_wc_bridge_popup_master_cycle_lock_key(string $site_slug, string $closing_date): string {
  return 'rumble_popup_master_lock_' . md5(sanitize_key($site_slug) . '|' . trim($closing_date));
}

function rumble_wc_bridge_acquire_popup_master_cycle_lock(string $site_slug, string $closing_date): bool {
  $key = rumble_wc_bridge_popup_master_cycle_lock_key($site_slug, $closing_date);
  if (add_option($key, time(), '', false)) return true;

  // A failed request must not block a future close cycle forever.
  if ((int) get_option($key, 0) < (time() - 5 * MINUTE_IN_SECONDS)) {
    delete_option($key);
    return add_option($key, time(), '', false);
  }
  return false;
}

function rumble_wc_bridge_release_popup_master_cycle_lock(string $site_slug, string $closing_date): void {
  delete_option(rumble_wc_bridge_popup_master_cycle_lock_key($site_slug, $closing_date));
}

function rumble_wc_bridge_find_popup_master_order(string $site_slug, string $closing_date, int $closing_timestamp, array $expected_source_ids = []){
  if (!function_exists('wc_get_orders')) return false;
  $order_ids = wc_get_orders([
    'limit' => -1,
    'return' => 'ids',
    'orderby' => 'date',
    'order' => 'ASC',
    'status' => array_merge(array_keys(wc_get_order_statuses()), ['trash']),
    'meta_key' => '_rumble_popup_master_order',
    'meta_value' => '1',
  ]);
  if (!$order_ids) return false;

  $matching_orders = [];
  foreach ($order_ids as $order_id) {
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) continue;
    if (!rumble_wc_bridge_is_popup_master_order($order)) continue;
    if (!rumble_wc_bridge_is_verified_popup_master_order($order)) continue;
    if (sanitize_key((string) $order->get_meta('_rumble_popup_master_store_slug')) !== sanitize_key($site_slug)) continue;
    if ((string) $order->get_meta('_rumble_popup_master_closing_date') !== $closing_date) continue;
    if (in_array($order->get_status(), ['trash', 'cancelled'], true)) {
      return new WP_Error('rumble_popup_cycle_archived', 'This popup cycle already has an archived production order; review it before recovery.', ['status' => 409, 'existing_master_order_id' => $order->get_id()]);
    }
    // The popup closing date identifies the cycle. Older stores were saved at
    // 23:59:59 while Starscream now closes at 23:00:00; treating those as
    // separate cycles creates a duplicate production master.
    $matching_orders[] = $order;
  }

  if (!$matching_orders) return false;

  $expected_source_ids = array_values(array_unique(array_filter(array_map('absint', $expected_source_ids))));
  sort($expected_source_ids, SORT_NUMERIC);

  usort($matching_orders, static function(WC_Order $a, WC_Order $b): int {
    $a_via = method_exists($a, 'get_created_via') ? (string) $a->get_created_via() : '';
    $b_via = method_exists($b, 'get_created_via') ? (string) $b->get_created_via() : '';

    $score = static function(string $created_via): int {
      if ($created_via === 'rumble_popup_master') return 4;
      if (in_array($created_via, ['rumble_new_order', 'rest-api', 'api'], true)) return 3;
      if ($created_via === 'checkout') return 1;
      return 2;
    };

    $a_score = $score($a_via);
    $b_score = $score($b_via);
    if ($a_score !== $b_score) return $b_score <=> $a_score;

    return (int) $a->get_id() <=> (int) $b->get_id();
  });

  $same_sources = [];
  foreach ($matching_orders as $order) {
    $candidate_source_ids = rumble_wc_bridge_popup_master_source_order_ids($order);
    sort($candidate_source_ids, SORT_NUMERIC);
    if ($expected_source_ids && $candidate_source_ids !== $expected_source_ids) {
      return new WP_Error('rumble_popup_master_cycle_conflict', 'This popup cycle already has a master with a different source-order list.', [
        'status' => 409,
        'existing_master_order_id' => (int) $order->get_id(),
      ]);
    }
    $same_sources[] = $order;
  }

  $primary = array_shift($same_sources);
  rumble_wc_bridge_normalize_popup_master_order($primary);
  foreach ($same_sources as $order) {

    $order->delete_meta_data('_rumble_popup_master_order');
    $order->delete_meta_data('_rumble_popup_master_store_slug');
    $order->delete_meta_data('_rumble_popup_master_store_name');
    $order->delete_meta_data('_rumble_popup_master_closing_date');
    $order->delete_meta_data('_rumble_popup_master_source_order_ids');
    $order->delete_meta_data('_rumble_popup_master_updated_at');
    $order->delete_meta_data('_rumble_popup_master_origin_snapshot');
    $order->delete_meta_data('_rumble_popup_master_order_id');
    $order->delete_meta_data('_rumble_popup_consolidated');
    $order->delete_meta_data('_rumble_popup_consolidated_at');
    $order->update_meta_data('_rumble_popup_duplicate_of', (string) $primary->get_id());
    if ($order->get_status() !== 'cancelled') {
      $order->set_status('cancelled');
      if (function_exists('rumble_log_event')) {
        rumble_log_event('popup_master_duplicate_cancelled', 'Duplicate popup master cancelled in favor of order #'.$primary->get_order_number().'.', [
          'allow_system' => true,
          'object_type' => 'order',
          'object_id' => $order->get_id(),
          'details' => ['primary_order_id' => $primary->get_id()],
        ]);
      }
    }
    $order->save();
  }

  return $primary instanceof WC_Order ? $primary : false;
}

function rumble_wc_bridge_finalize_popup_master(array $orders, array $store_state) {
  $site_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
  $closing_date = trim((string) ($store_state['closing_date'] ?? ''));
  $closing_timestamp = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
  if ($site_slug === '' || $closing_date === '' || $closing_timestamp <= 0) {
    return new WP_Error('rumble_popup_master_invalid_cycle', 'The popup store cycle is incomplete.', ['status' => 400]);
  }
  if (!rumble_wc_bridge_acquire_popup_master_cycle_lock($site_slug, $closing_date)) {
    return new WP_Error('rumble_popup_master_locked', 'This popup cycle is already being consolidated.', ['status' => 409]);
  }

  try {
    $master = rumble_wc_bridge_find_popup_master_order(
      $site_slug,
      $closing_date,
      $closing_timestamp,
      rumble_wc_bridge_popup_master_source_ids_from_orders($orders)
    );
    if (is_wp_error($master)) return $master;
    // An acknowledged cycle is immutable; retries must not reset production or rebuild lines.
    if ($master instanceof WC_Order) return $master;
    return rumble_wc_bridge_upsert_popup_master_order($master, $orders, $store_state);
  } finally {
    rumble_wc_bridge_release_popup_master_cycle_lock($site_slug, $closing_date);
  }
}

function rumble_wc_bridge_popup_master_payload(array $orders, array $store_state, $master_order = null): array {
  $first = $orders ? reset($orders) : null;
  $store_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
  $store_name = $first instanceof WC_Order ? rumble_wc_bridge_order_affiliate_store_name($first) : '';
  if ($store_name === '') $store_name = $store_slug;
  $closing_date = (string) ($store_state['closing_date'] ?? '');

  $lines = [];
  $subtotal_total = 0.0;
  $tax_total = 0.0;
  $grand_total = 0.0;
  $order_numbers = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    $order_numbers[] = (string) $order->get_order_number();
    $subtotal_total += max(0, (float) $order->get_total() - (float) $order->get_total_tax() - ((float) $order->get_shipping_total() + (float) $order->get_shipping_tax()));
    $tax_total += (float) $order->get_total_tax();
    $grand_total += (float) $order->get_total();
    if (function_exists('rumble_workorders_lines_for_order')) {
      $lines = array_merge($lines, rumble_workorders_lines_for_order($order));
    }
  }

  if ($master_order instanceof WC_Order) {
    $origin_snapshot = rumble_wc_bridge_popup_master_origin_snapshot($master_order);
    $origin_number = trim((string) ($origin_snapshot['order_number'] ?? ''));
    $origin_total = (float) ($origin_snapshot['grand_total'] ?? 0);
    $origin_subtotal = (float) ($origin_snapshot['subtotal'] ?? 0);
    $origin_tax = (float) ($origin_snapshot['tax'] ?? 0);
    $origin_lines = is_array($origin_snapshot['lines'] ?? null) ? $origin_snapshot['lines'] : [];

    if ($origin_number !== '') {
      $order_numbers[] = $origin_number.' (origin)';
    }
    if ($origin_subtotal > 0) {
      $subtotal_total += $origin_subtotal;
    }
    if ($origin_tax > 0) {
      $tax_total += $origin_tax;
    }
    if ($origin_total > 0) {
      $grand_total += $origin_total;
    }
    if ($origin_lines) {
      $lines = array_merge($lines, $origin_lines);
    }
  }

  $grouped = function_exists('rumble_workorders_group_lines') ? rumble_workorders_group_lines($lines) : [];
  $items = [];
  foreach ($grouped as $item) {
    if (!is_array($item)) continue;
    $size_breakdown = is_array($item['size_breakdown'] ?? null) ? $item['size_breakdown'] : [];
    $description = function_exists('rumble_workorders_description_label')
      ? rumble_workorders_description_label($item)
      : trim((string) ($item['product'] ?? ''));
    $items[] = [
      'qty' => max(1, absint($item['qty'] ?? 0)),
      'description' => $description,
      'vendor' => (string) ($item['vendor'] ?? ''),
      'vendor_code' => (string) (($item['vendor_code'] ?? '') ?: ($item['vendor'] ?? '')),
      'item_code' => (string) ($item['item_code'] ?? ''),
      'color' => (string) ($item['color'] ?? ''),
      'xs' => (int) ($size_breakdown['xs'] ?? 0),
      's' => (int) ($size_breakdown['s'] ?? 0),
      'm' => (int) ($size_breakdown['m'] ?? 0),
      'l' => (int) ($size_breakdown['l'] ?? 0),
      'xl' => (int) ($size_breakdown['xl'] ?? 0),
      'other' => (int) ($size_breakdown['other'] ?? 0),
      'decor_method' => (string) ($item['production'] ?? ''),
      'price_each' => ((float) ($item['subtotal'] ?? 0) > 0 && (int) ($item['qty'] ?? 0) > 0)
        ? wc_format_decimal(((float) $item['subtotal']) / max(1, (int) $item['qty']), wc_get_price_decimals())
        : '',
      'sales_tax' => (float) ($item['tax_total'] ?? 0) > 0 ? '1' : '',
      'total' => (float) ($item['grand_total'] ?? 0) > 0 ? wc_format_decimal((float) $item['grand_total'], wc_get_price_decimals()) : '',
      'art_links' => wp_json_encode(is_array($item['art_links'] ?? null) ? $item['art_links'] : []),
    ];
  }

  return [
    'order_date' => current_time('Y-m-d'),
    'company' => $store_name,
    'job_name' => $store_name,
    'buyer_first' => '',
    'buyer_last' => '',
    'billing_street' => '',
    'billing_city' => '',
    'billing_state' => '',
    'billing_zip' => '',
    'phone' => '',
    'email' => '',
    'ship_to' => $store_name,
    'shipping_street' => '',
    'shipping_city' => '',
    'shipping_state' => '',
    'shipping_zip' => '',
    'needed_by' => $closing_date,
    'event_date' => $closing_date,
    'entered_by' => 'Rumble',
    'outside_sales' => '',
    'inside_sales' => '',
    'designer' => '',
    'delivery_notes' => '',
    'hard_deadline_reason' => '',
    'notes' => '',
    'private_notes' => "Popup store master order.\nStore: ".$store_name."\nClosing Date: ".$closing_date."\nSource Orders: ".implode(', ', $order_numbers),
    'sub_total' => $subtotal_total > 0 ? wc_format_decimal($subtotal_total, wc_get_price_decimals()) : '',
    'tax' => $tax_total > 0 ? wc_format_decimal($tax_total, wc_get_price_decimals()) : '',
    'grand_total' => $grand_total > 0 ? wc_format_decimal($grand_total, wc_get_price_decimals()) : '',
    'ship' => '1',
    'pickup' => '',
    'deliver' => '',
    'items' => $items,
  ];
}

function rumble_wc_bridge_upsert_popup_master_order($master_order, array $orders, array $store_state){
  if (!function_exists('wc_create_order') || !function_exists('rumble_apply_new_order_payload')) return false;
  $is_new = !($master_order instanceof WC_Order);
  $master = $master_order instanceof WC_Order ? $master_order : wc_create_order(['created_via' => 'rumble_popup_master']);
  if (!$master instanceof WC_Order) return false;
  $order_goods_status = 'on-hold';
  $previous_source_ids = $master instanceof WC_Order ? rumble_wc_bridge_popup_master_source_order_ids($master) : [];

  if ($previous_source_ids) {
    foreach ($previous_source_ids as $previous_source_id) {
      if (!$previous_source_id) continue;
      $already_loaded = false;
      foreach ($orders as $existing_order) {
        if ($existing_order instanceof WC_Order && (int) $existing_order->get_id() === (int) $previous_source_id) {
          $already_loaded = true;
          break;
        }
      }
      if ($already_loaded) continue;
      $previous_order = function_exists('wc_get_order') ? wc_get_order($previous_source_id) : false;
      if ($previous_order instanceof WC_Order) {
        $orders[] = $previous_order;
      }
    }
  }

  if (!$is_new && method_exists($master, 'get_created_via') && $master->get_created_via() !== 'rumble_popup_master') {
    rumble_wc_bridge_popup_master_capture_origin_snapshot($master);
  }

  $payload = rumble_wc_bridge_popup_master_payload($orders, $store_state, $master);
  rumble_apply_new_order_payload($master, $payload, 'pending', $is_new, false);

  $site_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
  $closing_date = (string) ($store_state['closing_date'] ?? '');
  $closing_timestamp = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
  $store_name = '';
  if ($orders) {
    $first = reset($orders);
    if ($first instanceof WC_Order) $store_name = rumble_wc_bridge_order_affiliate_store_name($first);
  }
  if ($store_name === '') $store_name = $site_slug;

  $source_ids = [];
  $source_numbers = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    $source_ids[] = (int) $order->get_id();
    $source_numbers[] = (string) $order->get_order_number();
  }

  $master->update_meta_data('_rumble_popup_master_order', '1');
  $master->update_meta_data('_rumble_popup_master_store_slug', $site_slug);
  $master->update_meta_data('_rumble_popup_master_store_name', $store_name);
  $master->update_meta_data('_rumble_popup_master_closing_date', $closing_date);
  $master->update_meta_data('_rumble_popup_master_closing_timestamp', $closing_timestamp);
  $master->update_meta_data('_rumble_popup_master_source_order_ids', wp_json_encode(array_values($source_ids)));
  $master->update_meta_data('_rumble_affiliate_site_slug', $site_slug);
  $master->update_meta_data('_rumble_affiliate_store_name', $store_name);
  $master->update_meta_data('_rumble_store_closing_date', $closing_date);
  $master->update_meta_data('_rumble_store_type', 'popup');
  $master->update_meta_data('_rumble_popup_master_updated_at', current_time('mysql'));
  $master->delete_meta_data('_rumble_popup_master_order_id');
  $master->delete_meta_data('_rumble_popup_consolidated');
  $master->delete_meta_data('_rumble_popup_consolidated_at');
  $master->set_status($order_goods_status);
  $master->save();

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if ((int) $order->get_id() === (int) $master->get_id()) continue;
    $order->update_meta_data('_rumble_popup_master_order_id', (string) $master->get_id());
    $order->update_meta_data('_rumble_popup_consolidated', '1');
    $order->update_meta_data('_rumble_popup_consolidated_at', current_time('mysql'));
    // Source records are audit data only. The combined master is the sole
    // production order that may appear in Order Goods.
    rumble_wc_bridge_defer_popup_source_order($order, 'consolidated');
  }

  sort($previous_source_ids);
  $sorted_source_ids = $source_ids;
  sort($sorted_source_ids);
  if ($is_new || $previous_source_ids !== $sorted_source_ids) {
    if (function_exists('rumble_log_event')) {
      rumble_log_event('popup_store_consolidated', 'Popup store consolidated into master #'.$master->get_order_number().'.', [
        'allow_system' => true,
        'object_type' => 'order',
        'object_id' => $master->get_id(),
        'details' => ['source_order_ids' => $source_ids, 'source_order_numbers' => $source_numbers],
      ]);
    }
  }

  rumble_wc_bridge_mark_popup_master_completed($site_slug, $closing_timestamp, $master, $source_ids);

  return $master;
}

function rumble_wc_bridge_paginated_order_ids(array $statuses, int $batch_size = 200): array {
  if (!function_exists('wc_get_orders')) return [];

  $page = 1;
  $ids = [];
  do {
    $result = wc_get_orders([
      'limit' => $batch_size,
      'page' => $page,
      'paginate' => true,
      'return' => 'ids',
      'orderby' => 'date',
      'order' => 'ASC',
      'status' => $statuses,
    ]);

    $batch = [];
    $max_pages = 0;
    if (is_object($result)) {
      $batch = array_map('absint', (array) ($result->orders ?? []));
      $max_pages = absint($result->max_num_pages ?? 0);
    } elseif (is_array($result)) {
      $batch = array_map('absint', $result);
    }

    foreach ($batch as $order_id) {
      if ($order_id > 0) $ids[] = $order_id;
    }

    if (!$batch) break;
    if ($max_pages > 0 && $page >= $max_pages) break;
    $page++;
  } while (true);

  return array_values(array_unique($ids));
}

function rumble_wc_bridge_consolidate_closed_popup_orders(bool $force_refresh = false){
  if (!function_exists('wc_get_orders')) return;

  $groups = [];
  foreach (rumble_wc_bridge_paginated_order_ids(['ecom', 'on-hold', 'pending', 'processing']) as $order_id) {
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) continue;
    $is_popup_master = rumble_wc_bridge_is_verified_popup_master_order($order);
    if ($is_popup_master) {
      $store_state = rumble_wc_bridge_fetch_store_closing_state($order, $force_refresh);
      $live_close = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
      $master_close = absint($order->get_meta('_rumble_popup_master_closing_timestamp'));
      $has_live_popup_state = !empty($store_state['is_popup'])
        && !empty($store_state['matched_live_closing_date'])
        && $live_close > 0;

      // A popup can reopen for a new selling window after its prior batch has
      // moved into production. Never let that later event reopen the closed
      // master order from the earlier event.
      $is_later_popup_cycle = $has_live_popup_state && $master_close > 0 && $live_close > $master_close;
      if ($has_live_popup_state && !$is_later_popup_cycle) {
        $order->update_meta_data('_rumble_store_closing_date', (string) ($store_state['closing_date'] ?? ''));
        $order->update_meta_data('_rumble_store_closing_timestamp', absint($store_state['closing_timestamp'] ?? 0));
        $order->update_meta_data('_rumble_store_checked_at', (string) ($store_state['checked_at'] ?? current_time('mysql')));
        $order->save();
      }
      continue;
    }
    if (rumble_wc_bridge_order_is_rumble_created($order)) continue;
    $is_consolidated_source = rumble_wc_bridge_is_consolidated_popup_source($order);
    if (!rumble_wc_bridge_order_has_affiliate_markers($order)) continue;

    // The popup page is the authority at daily close time. A store extension
    // must also return imported source orders to Popup Store so they are not
    // released to purchasing while customers can still place orders.
    $snapshot_state = rumble_wc_bridge_snapshot_store_state($order);
    $snapshot_close = rumble_wc_bridge_popup_effective_closing_timestamp($snapshot_state);
    $store_state = rumble_wc_bridge_fetch_store_closing_state($order);
    $live_close = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
    $has_live_popup_state = !empty($store_state['is_popup'])
      && !empty($store_state['matched_live_closing_date'])
      && $live_close > 0;

    if ($has_live_popup_state && $live_close !== $snapshot_close) {
      $order->update_meta_data('_rumble_store_closing_date', (string) ($store_state['closing_date'] ?? ''));
      $order->update_meta_data('_rumble_store_closing_timestamp', absint($store_state['closing_timestamp'] ?? 0));
      $order->update_meta_data('_rumble_store_checked_at', (string) ($store_state['checked_at'] ?? current_time('mysql')));
      $order->save();
    }
    if (!$has_live_popup_state) $store_state = $snapshot_state;

    // A source already assigned to a master remains there unless the store
    // was recently extended to a later live close date. This avoids reopening
    // old stores if a site slug is reused for a future event.
    if ($is_consolidated_source && !$force_refresh) {
      $recent_cutoff = current_time('timestamp', true) - (7 * DAY_IN_SECONDS);
      if (!$has_live_popup_state || $snapshot_close <= 0 || $snapshot_close < $recent_cutoff || $live_close <= $snapshot_close) continue;
    }
    if (!rumble_wc_bridge_closed_popup_store_state($store_state)) continue;

    $site_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
    $closing_date = (string) ($store_state['closing_date'] ?? '');
    $closing_timestamp = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
    $created = $order->get_date_created();
    $created_timestamp = $created ? $created->getTimestamp() : 0;
    if ($site_slug === '' || $closing_date === '' || $closing_timestamp <= 0 || $created_timestamp <= 0 || $created_timestamp > $closing_timestamp) continue;

    $group_key = rumble_wc_bridge_popup_master_group_key_from_state([
      'site_slug' => $site_slug,
      'closing_date' => $closing_date,
      'closing_timestamp' => $closing_timestamp,
    ]);
    if (!isset($groups[$group_key])) {
      $groups[$group_key] = [
        'store_state' => $store_state,
        'orders' => [],
      ];
    }
    $groups[$group_key]['orders'][$order->get_id()] = $order;
  }

  foreach ($groups as $group) {
    $group_orders = array_values($group['orders']);
    if (!$group_orders) continue;
    $store_state = is_array($group['store_state'] ?? null) ? $group['store_state'] : [];
    $site_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
    $closing_date = (string) ($store_state['closing_date'] ?? '');
    $closing_timestamp = rumble_wc_bridge_popup_effective_closing_timestamp($store_state);
    if ($site_slug === '' || $closing_date === '' || $closing_timestamp <= 0) continue;

    // Soundwave's close manifest is the affiliate site's authoritative list.
    // Never create a new production master from a partial hub import.
    if (function_exists('rumble_popup_manifest_can_finalize')) {
      $manifest_result = rumble_popup_manifest_can_finalize($site_slug, $closing_timestamp);
      if (empty($manifest_result['manifest'])) {
        $log_key = 'rumble_popup_manifest_waiting_' . md5($site_slug . '|' . $closing_timestamp);
        if (!get_transient($log_key)) {
          rumble_log_event('popup_manifest_waiting', 'Closed popup is waiting for Soundwave to verify its complete order list.', ['allow_system' => true, 'details' => ['site_slug' => $site_slug, 'closing_date' => $closing_date]]);
          set_transient($log_key, 1, DAY_IN_SECONDS);
        }
        continue;
      }
      if (empty($manifest_result['ready'])) continue;
      $group_orders = (array) $manifest_result['orders'];
    }

    $master = rumble_wc_bridge_finalize_popup_master($group_orders, $store_state);
    if (is_wp_error($master)) {
      rumble_log_event('popup_master_conflict', 'Popup store consolidation was stopped because its cycle conflicts with an existing master.', [
        'allow_system' => true,
        'details' => ['site_slug' => $site_slug, 'closing_date' => $closing_date, 'error' => $master->get_error_code()],
      ]);
    }
  }
}

function rumble_wc_bridge_archive_premature_popup_master(WC_Order $master): void {
  foreach (rumble_wc_bridge_popup_master_source_order_ids($master) as $source_id) {
    $source = wc_get_order($source_id);
    if (!$source instanceof WC_Order) continue;
    if (absint($source->get_meta('_rumble_popup_master_order_id')) === (int) $master->get_id()) {
      $source->delete_meta_data('_rumble_popup_master_order_id');
      $source->delete_meta_data('_rumble_popup_consolidated');
      $source->delete_meta_data('_rumble_popup_consolidated_at');
    }
    rumble_wc_bridge_defer_popup_source_order($source, 'store_open');
  }

  $master->delete_meta_data('_rumble_popup_master_order');
  $master->delete_meta_data('_rumble_popup_master_store_slug');
  $master->delete_meta_data('_rumble_popup_master_store_name');
  $master->delete_meta_data('_rumble_popup_master_closing_date');
  $master->delete_meta_data('_rumble_popup_master_source_order_ids');
  $master->update_meta_data('_rumble_popup_premature_master', '1');
  if ($master->get_status() !== 'cancelled') $master->set_status('cancelled');
  $master->save();
}

function rumble_wc_bridge_cleanup_popup_source_queue(): array {
  if (!function_exists('wc_get_orders')) return ['deferred' => 0, 'archived_masters' => 0];
  $result = ['deferred' => 0, 'archived_masters' => 0];
  $orders = wc_get_orders(['limit' => -1, 'status' => 'any']);

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (!in_array($order->get_status(), ['ecom', 'on-hold', 'pending', 'processing'], true)) continue;
    if (!rumble_wc_bridge_is_verified_popup_master_order($order)) continue;
    $live = rumble_wc_bridge_fetch_store_closing_state($order, true);
    $live_close = rumble_wc_bridge_popup_effective_closing_timestamp($live);
    if (!empty($live['is_popup']) && !empty($live['matched_live_closing_date']) && $live_close > current_time('timestamp', true)) {
      rumble_wc_bridge_archive_premature_popup_master($order);
      $result['archived_masters']++;
    }
  }

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order || rumble_wc_bridge_is_popup_master_order($order)) continue;
    if (!in_array($order->get_status(), ['ecom', 'on-hold', 'pending', 'processing'], true)) continue;
    if (absint($order->get_meta('_rumble_popup_duplicate_of')) > 0) {
      rumble_wc_bridge_defer_popup_source_order($order, 'duplicate');
      $result['deferred']++;
      continue;
    }
    if (!rumble_wc_bridge_order_has_affiliate_markers($order)) continue;
    $snapshot = rumble_wc_bridge_snapshot_store_state($order);
    if (empty($snapshot['is_popup'])) continue;

    $master = rumble_wc_bridge_resolve_popup_source_master($order);
    if ($master instanceof WC_Order && absint($order->get_meta('_rumble_popup_master_order_id')) !== (int) $master->get_id()) {
      $order->update_meta_data('_rumble_popup_master_order_id', (string) $master->get_id());
    }
    // The master pass above refreshed this store's live popup state. Reuse it
    // for every source order so an admin cleanup cannot time out.
    rumble_wc_bridge_defer_popup_source_order($order, $master instanceof WC_Order ? 'consolidated' : 'popup_source');
    $result['deferred']++;
  }
  return $result;
}

function rumble_wc_bridge_debug_closed_popup_groups(): array {
  if (!function_exists('wc_get_orders')) return [];

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'ASC',
    'status' => ['ecom', 'on-hold', 'pending', 'processing', 'cancelled'],
  ]);

  $groups = [];
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;

    $site_slug = '';
    $closing_date = '';
    $closing_timestamp = 0;
    if (rumble_wc_bridge_is_popup_master_order($order)) {
      $site_slug = sanitize_key((string) $order->get_meta('_rumble_popup_master_store_slug'));
      $closing_date = (string) $order->get_meta('_rumble_popup_master_closing_date');
      $closing_timestamp = absint($order->get_meta('_rumble_popup_master_closing_timestamp'));
    } else {
      $store_state = rumble_wc_bridge_snapshot_store_state($order);
      if (!rumble_wc_bridge_closed_popup_store_state($store_state)) continue;
      $site_slug = sanitize_key((string) ($store_state['site_slug'] ?? ''));
      $closing_date = (string) ($store_state['closing_date'] ?? '');
      $closing_timestamp = absint($store_state['closing_timestamp'] ?? 0);
    }

    if ($site_slug === '' || $closing_date === '' || $closing_timestamp <= 0) continue;
    $group_key = rumble_wc_bridge_popup_master_group_key($site_slug, $closing_timestamp);
    if (!isset($groups[$group_key])) {
      $groups[$group_key] = [
        'site_slug' => $site_slug,
        'closing_date' => $closing_date,
        'completed' => rumble_wc_bridge_get_popup_master_completion($site_slug, $closing_timestamp),
        'verified_master_ids' => [],
        'source_order_ids' => [],
      ];
    }

    if (rumble_wc_bridge_is_verified_popup_master_order($order)) {
      $groups[$group_key]['verified_master_ids'][] = (int) $order->get_id();
    }
    if (rumble_wc_bridge_is_consolidated_popup_source($order)) {
      $groups[$group_key]['source_order_ids'][] = (int) $order->get_id();
    }
  }

  foreach ($groups as &$group) {
    $group['verified_master_ids'] = array_values(array_unique(array_filter(array_map('absint', $group['verified_master_ids']))));
    $group['source_order_ids'] = array_values(array_unique(array_filter(array_map('absint', $group['source_order_ids']))));
  }
  unset($group);

  ksort($groups);
  return $groups;
}

function rumble_wc_bridge_maybe_refresh_popup_master_orders(): void {
  // The dashboard needs a live refresh too: a store can be extended after
  // imported orders have already been moved to Order Goods.
  $lock_key = 'rumble_popup_store_refresh_lock_v2';
  if (get_transient($lock_key)) return;

  rumble_wc_bridge_consolidate_closed_popup_orders(true);
  set_transient($lock_key, 1, 5 * MINUTE_IN_SECONDS);
}

function rumble_wc_bridge_schedule_popup_refresh(): void {
  if (wp_next_scheduled('rumble_wc_bridge_popup_refresh_event')) return;
  wp_schedule_event(time() + (5 * MINUTE_IN_SECONDS), 'hourly', 'rumble_wc_bridge_popup_refresh_event');
}

function rumble_wc_bridge_clear_popup_refresh_schedule(): void {
  $timestamp = wp_next_scheduled('rumble_wc_bridge_popup_refresh_event');
  while ($timestamp) {
    wp_unschedule_event($timestamp, 'rumble_wc_bridge_popup_refresh_event');
    $timestamp = wp_next_scheduled('rumble_wc_bridge_popup_refresh_event');
  }
}

add_action('init', 'rumble_wc_bridge_schedule_popup_refresh', 30);
add_action('rumble_wc_bridge_popup_refresh_event', function(): void {
  rumble_wc_bridge_consolidate_closed_popup_orders(false);
});

function rumble_wc_bridge_workflow_statuses(){
  return ['quote', 'pending', 'waiting-payment', 'ecom', 'on-hold', 'on-order', 'ready-pickup', 'ready-ship', 'ready-delivery', 'processing', 'completed'];
}

function rumble_wc_bridge_draft_statuses(){
  return ['draft', 'checkout-draft', 'rumble-draft'];
}

function rumble_wc_bridge_order_has_real_content(WC_Order $order){
  return count($order->get_items('line_item')) > 0;
}

function rumble_wc_bridge_should_auto_intake(WC_Order $order, $creating = false){
  if (rumble_wc_bridge_is_popup_master_order($order)) return false;
  if (rumble_wc_bridge_order_is_rumble_created($order)) return false;
  if ((string) $order->get_meta('_rumble_email_intake') === '1') {
    // Orders-mailbox imports are held for human review, regardless of how much
    // order data the parser was able to extract from the message.
    return false;
  }
  if ((string) $order->get_meta('_rumble_customer_intake') === '1') {
    // Contact-page customer intake orders stay under explicit human control.
    // Do not auto-promote them into Order Goods.
    return false;
  }
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    $source = sanitize_title((string) ($payload['source'] ?? $payload['form_source'] ?? ''));
    if (in_array($source, ['contact', 'contact-page'], true)) return false;
  }
  if (rumble_wc_bridge_order_has_affiliate_markers($order)) return true;
  if (in_array($order->get_status(), rumble_wc_bridge_workflow_statuses(), true)) return true;
  if (in_array($order->get_status(), rumble_wc_bridge_draft_statuses(), true) && rumble_wc_bridge_order_has_real_content($order)) return true;
  return $creating && method_exists($order, 'get_created_via') && in_array($order->get_created_via(), ['rest-api', 'api'], true);
}

function rumble_wc_bridge_payload_from_order(WC_Order $order){
  $created = $order->get_date_created();
  $grand_total = (float) $order->get_total();
  $order_tax_total = (float) $order->get_total_tax();
  $shipping_total = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
  $needed_by = rumble_wc_bridge_date_value(rumble_wc_bridge_first_order_meta($order, [
    '_rumble_needed_by', 'needed_by', 'in_hands_date', 'In Hands Date', 'Need By', 'Needed By', 'Due Date',
  ]));
  $event_date = rumble_wc_bridge_date_value(rumble_wc_bridge_first_order_meta($order, [
    '_rumble_event_date', 'event_date', 'Event Date',
  ]));

  $items = [];
  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    if (rumble_is_separator($item)) { $items[] = rumble_separator_payload(['description' => $item->get_name()]); continue; }
    $qty = max(1, absint($item->get_quantity()));
    $line_total = rumble_wc_bridge_item_total($item);
    $line_tax_total = rumble_wc_bridge_item_tax($item);
    $unit_price = rumble_wc_bridge_item_unit_price($item, $qty);
    if ($unit_price <= 0 && $line_total > 0) $unit_price = $line_total / $qty;
    $production = rumble_wc_bridge_first_item_meta($item, ['Production']);
    $production_item = rumble_wc_bridge_vendor_item_from_production($production);
    $affiliate_sku = rumble_wc_bridge_affiliate_sku($item);
    $vendor_item = rumble_wc_bridge_vendor_item_from_order_item($item, $production_item);
    $vendor = $vendor_item['vendor'];
    $vendor_code = $vendor;
    if ($vendor_code === '') $vendor_code = $affiliate_sku;
    $item_code = $vendor_item['item_code'];
    if ($item_code === '' && $affiliate_sku !== '') $item_code = $affiliate_sku;
    $sizes = rumble_wc_bridge_size_breakdown($item, $qty);
    $art_links = rumble_wc_bridge_art_links($item);
    $reports = function_exists('sunstreaker_order_artwork_reports') ? sunstreaker_order_artwork_reports($item) : [];
    $decor_method = $reports ? rumble_workorders_line_decor_method($item) : '';
    $items[] = [
      'qty' => $qty,
      'description' => rumble_wc_bridge_clean($item->get_name()),
      'vendor' => $vendor,
      'vendor_code' => $vendor_code,
      'item_code' => $item_code,
      'color' => rumble_wc_bridge_first_item_meta($item, ['Color', 'Colour']),
      's' => $sizes['s'],
      'm' => $sizes['m'],
      'l' => $sizes['l'],
      'xl' => $sizes['xl'],
      'other' => $sizes['other'],
      'decor_method' => $decor_method ?: rumble_wc_bridge_first_item_meta($item, ['Decor Method', 'Decoration Method', 'Production', 'Print Location']),
      'price_each' => $unit_price > 0 ? wc_format_decimal($unit_price, wc_get_price_decimals()) : '',
      'sales_tax' => $line_tax_total > 0 ? '1' : '',
      'total' => wc_format_decimal($line_total + $line_tax_total, wc_get_price_decimals()),
      'art_links' => wp_json_encode($art_links),
    ];
  }

  return [
    'order_date' => $created ? $created->date_i18n('Y-m-d') : current_time('Y-m-d'),
    'company' => $order->get_billing_company(),
    'job_name' => rumble_wc_bridge_clean($order->get_meta('_rumble_job_name')),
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
    'needed_by' => $needed_by,
    'event_date' => $event_date,
    'entered_by' => rumble_wc_bridge_clean($order->get_meta('_rumble_entered_by')),
    'outside_sales' => rumble_wc_bridge_clean($order->get_meta('_rumble_outside_sales')),
    'inside_sales' => rumble_wc_bridge_clean($order->get_meta('_rumble_inside_sales')),
    'designer' => rumble_wc_bridge_clean($order->get_meta('_rumble_designer')),
    'delivery_notes' => rumble_wc_bridge_clean($order->get_meta('_rumble_delivery_notes')),
    'hard_deadline_reason' => rumble_wc_bridge_clean($order->get_meta('_rumble_hard_deadline_reason')),
    'notes' => $order->get_customer_note(),
    'private_notes' => rumble_wc_bridge_clean($order->get_meta('_rumble_private_notes')),
    'shipping_fee' => $shipping_total ? wc_format_decimal($shipping_total, wc_get_price_decimals()) : '',
    'sub_total' => $grand_total ? wc_format_decimal(max(0, $grand_total - $order_tax_total - $shipping_total), wc_get_price_decimals()) : '',
    'tax' => $order_tax_total ? wc_format_decimal($order_tax_total, wc_get_price_decimals()) : '',
    'grand_total' => $grand_total ? wc_format_decimal($grand_total, wc_get_price_decimals()) : '',
    'items' => $items,
  ];
}

function rumble_wc_bridge_sync_order(WC_Order $order, $creating = false){
  if (!rumble_wc_bridge_should_auto_intake($order, $creating)) return false;

  $changed = false;
  $is_affiliate_order = rumble_wc_bridge_order_has_affiliate_markers($order);
  $is_woo_origin_order = !rumble_wc_bridge_order_is_rumble_created($order);
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $fresh_payload = rumble_wc_bridge_payload_from_order($order);
  if (!is_array($payload)) {
    $payload = $fresh_payload;
    $changed = true;
  } elseif ($is_woo_origin_order || $is_affiliate_order || empty($payload['items'])) {
    $payload['items'] = $fresh_payload['items'];
    foreach (['company', 'buyer_first', 'buyer_last', 'phone', 'email', 'shipping_street', 'shipping_city', 'shipping_state', 'shipping_zip'] as $key) {
      if (empty($payload[$key]) && !empty($fresh_payload[$key])) $payload[$key] = $fresh_payload[$key];
    }
    foreach (['sub_total', 'tax', 'grand_total'] as $key) {
      $payload[$key] = $fresh_payload[$key];
    }
    $changed = true;
  }

  if ($is_affiliate_order) {
    $affiliate_job_name = rumble_wc_bridge_clean(rumble_wc_bridge_affiliate_job_name($order));
    if ($affiliate_job_name !== '' && (string) ($payload['job_name'] ?? '') !== $affiliate_job_name) {
      $payload['job_name'] = $affiliate_job_name;
      $changed = true;
    }

    $affiliate_fulfillment = rumble_wc_bridge_affiliate_fulfillment($order);
    foreach (['pickup', 'ship', 'deliver'] as $key) {
      $value = (string) ($affiliate_fulfillment[$key] ?? '');
      if ((string) ($payload[$key] ?? '') !== $value) {
        $payload[$key] = $value;
        $changed = true;
      }
    }
  }

  if ($changed) $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));

  // Affiliate metadata can arrive in a REST update immediately after the
  // create request. The pending marker bridges those two requests without
  // ever reclassifying older orders.
  $captured_store_snapshot = false;
  if ($is_affiliate_order && (!rumble_wc_bridge_has_store_snapshot($order) || (string) $order->get_meta('_rumble_store_type') === 'store')
    && ($creating || (string) $order->get_meta('_rumble_affiliate_snapshot_pending') === '1')) {
    $captured_store_snapshot = rumble_wc_bridge_capture_store_snapshot($order);
    $changed = $changed || $captured_store_snapshot;
  }

  foreach ([
    '_rumble_needed_by' => $payload['needed_by'] ?? '',
    '_rumble_event_date' => $payload['event_date'] ?? '',
    '_rumble_job_name' => $payload['job_name'] ?? '',
  ] as $key => $value) {
    if ((string) $order->get_meta($key) === '' && rumble_wc_bridge_clean($value) !== '') {
      $order->update_meta_data($key, rumble_wc_bridge_clean($value));
      $changed = true;
    }
  }

  if ($is_affiliate_order) {
    $affiliate_job_name = rumble_wc_bridge_clean(rumble_wc_bridge_affiliate_job_name($order));
    if ($affiliate_job_name !== '' && (string) $order->get_meta('_rumble_job_name') !== $affiliate_job_name) {
      $order->update_meta_data('_rumble_job_name', $affiliate_job_name);
      $changed = true;
    }
  }

  if (in_array($order->get_status(), rumble_wc_bridge_draft_statuses(), true)) {
    $target_status = rumble_wc_bridge_imported_order_status($order);
    $order->set_status($target_status);
    if (function_exists('rumble_log_event')) {
      rumble_log_event('order_workflow_intake', 'WooCommerce order moved from draft into the Rumble workflow.', [
        'allow_system' => true,
        'object_type' => 'order',
        'object_id' => $order->get_id(),
      ]);
    }
    $changed = true;
  }

  if ($is_affiliate_order && !absint($order->get_meta('_rumble_invoice_id')) && (in_array($order->get_status(), ['pending', 'ecom', 'on-hold'], true)
    || $captured_store_snapshot)) {
    $target_status = rumble_wc_bridge_imported_order_status($order);
    if ($order->get_status() !== $target_status) {
      $from_status = $order->get_status();
      $order->set_status($target_status);
      if (function_exists('rumble_log_event')) {
        rumble_log_event('affiliate_store_status', $target_status === 'ecom'
          ? 'Affiliate store order moved to Popup Store while the store remains open.'
          : 'Affiliate store order moved to Order Goods.', [
            'allow_system' => true,
            'object_type' => 'order',
            'object_id' => $order->get_id(),
            'details' => ['from_status' => $from_status, 'to_status' => $target_status],
          ]);
      }
      $changed = true;
    }
  }

  if ((string) $order->get_meta('_rumble_intake_state') !== 'created') {
    $order->update_meta_data('_rumble_intake_state', 'created');
    $changed = true;
  }

  if ($changed) $order->save();
  return $changed;
}

function rumble_wc_bridge_handle_rest_order($order, $request, bool $creating): void {
  if (!$order instanceof WC_Order) return;

  // The affiliate site's order ID is the source-of-truth identifier. A retry
  // must not create a second production source order on the hub.
  if ($creating && !rumble_wc_bridge_order_is_rumble_created($order)) {
    $existing_source = rumble_wc_bridge_existing_affiliate_source_order($order);
    if ($existing_source instanceof WC_Order) {
      $order->update_meta_data('_rumble_popup_duplicate_of', (string) $existing_source->get_id());
      $order->set_status('cancelled');
      $order->save();
      if (function_exists('rumble_log_event')) {
        rumble_log_event('affiliate_order_duplicate_cancelled', 'Duplicate affiliate import cancelled in favor of order #'.$existing_source->get_order_number().'.', [
          'allow_system' => true,
          'object_type' => 'order',
          'object_id' => $order->get_id(),
          'details' => ['source_order_id' => $existing_source->get_id()],
        ]);
      }
      return;
    }
  }

  if ($creating && !rumble_wc_bridge_order_is_rumble_created($order)) {
    // The sender can POST a bare order and PATCH affiliate metadata immediately
    // afterward. This marker belongs only to that new order and is consumed by
    // its first affiliate classification, never by historical orders.
    $order->update_meta_data('_rumble_affiliate_snapshot_pending', '1');
  }

  rumble_wc_bridge_sync_order($order, $creating);
}

// WooCommerce v3 creates and updates orders through the *_object hook. Keep
// the legacy hook for older controllers, and cover the v4 actions as well.
add_action('woocommerce_rest_insert_shop_order', 'rumble_wc_bridge_handle_rest_order', 30, 3);
add_action('woocommerce_rest_insert_shop_order_object', 'rumble_wc_bridge_handle_rest_order', 30, 3);
add_action('woocommerce_rest_api_v4_orders_created', function(WC_Order $order, $request): void {
  rumble_wc_bridge_handle_rest_order($order, $request, true);
}, 30, 2);
add_action('woocommerce_rest_api_v4_orders_updated', function(WC_Order $order, $request): void {
  rumble_wc_bridge_handle_rest_order($order, $request, false);
}, 30, 2);

add_action('woocommerce_order_status_changed', function($order_id, $from, $to, $order){
  static $syncing = [];

  if (!in_array($to, ['pending', 'ecom', 'on-hold'], true)) return;
  if (!empty($syncing[$order_id])) return;

  if (!$order instanceof WC_Order && function_exists('wc_get_order')) {
    $order = wc_get_order($order_id);
  }
  if (!$order instanceof WC_Order) return;
  if (!rumble_wc_bridge_order_has_soundwave_data($order)) return;

  $syncing[$order_id] = true;
  rumble_wc_bridge_sync_order($order, false);
  unset($syncing[$order_id]);
}, 40, 4);

function rumble_wc_bridge_reconcile_non_popup_orders(){
  if (!function_exists('wc_get_orders')) return;
  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => ['pending', 'ecom', 'on-hold'],
  ]);
  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (!rumble_wc_bridge_order_has_affiliate_markers($order)) continue;
    if ((string) $order->get_meta('_rumble_store_type') !== 'store') continue;
    rumble_wc_bridge_sync_order($order, false);
  }
}


function rumble_wc_bridge_backfill_draft_orders(){
  if (!function_exists('wc_get_orders')) return;
  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => rumble_wc_bridge_draft_statuses(),
  ]);
  foreach ($orders as $order) {
    if ($order instanceof WC_Order) rumble_wc_bridge_sync_order($order, false);
  }
}

function rumble_wc_bridge_repair_order_id($order_id){
  if (!function_exists('wc_get_order')) return false;
  $order = wc_get_order(absint($order_id));
  return $order instanceof WC_Order ? rumble_wc_bridge_sync_order($order, false) : false;
}

function rumble_wc_bridge_repair_processing_affiliate_orders(){
  if (!function_exists('wc_get_orders')) return ['checked' => 0, 'changed' => 0, 'orders' => []];

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => ['processing'],
  ]);

  $result = ['checked' => 0, 'changed' => 0, 'orders' => []];

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (!rumble_wc_bridge_order_has_soundwave_data($order)) continue;

    $result['checked']++;
    $before = $order->get_status();
    $changed = false;

    $site_slug = rumble_wc_bridge_order_affiliate_site_slug($order);
    $site_url = rumble_wc_bridge_order_affiliate_site_url($order);
    $store_name = rumble_wc_bridge_order_affiliate_store_name($order);
    $store_state = rumble_wc_bridge_snapshot_store_state($order);
    $affiliate_job_name = rumble_wc_bridge_clean(rumble_wc_bridge_affiliate_job_name($order));
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    if (!is_array($payload)) $payload = [];

    if ($affiliate_job_name !== '' && (string) ($payload['job_name'] ?? '') !== $affiliate_job_name) {
      $payload['job_name'] = $affiliate_job_name;
      $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
      $changed = true;
    }

    foreach ([
      '_rumble_job_name' => $affiliate_job_name,
      '_rumble_affiliate_site_slug' => $site_slug,
      '_rumble_affiliate_site_url' => $site_url,
      '_rumble_affiliate_store_name' => $store_name,
    ] as $key => $value) {
      if ((string) $value === '') continue;
      if ((string) $order->get_meta($key) !== (string) $value) {
        $order->update_meta_data($key, $value);
        $changed = true;
      }
    }

    if ($changed) {
      $order->save();
    }

    $after = $order->get_status();

    if ($changed || $before !== $after) {
      $result['changed']++;
      $result['orders'][] = [
        'id' => $order->get_id(),
        'number' => $order->get_order_number(),
        'from' => $before,
        'to' => $after,
      ];
    }
  }

  return $result;
}

function rumble_wc_bridge_order_has_soundwave_data(WC_Order $order){
  if (rumble_wc_bridge_order_has_affiliate_markers($order)) return true;
  if (rumble_wc_bridge_order_is_rumble_created($order)) return false;

  $created_via = method_exists($order, 'get_created_via') ? sanitize_key((string) $order->get_created_via()) : '';
  $is_api_order = in_array($created_via, ['rest-api', 'api'], true);

  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    foreach (['Variation SKU', 'Parent SKU', 'SKU', '_sku', 'sku', 'Affiliate SKU', 'aff_sku', 'resolved_sku', 'bb_sku'] as $key) {
      if (rumble_wc_bridge_site_slug_from_affiliate_sku($item->get_meta($key)) !== '') return true;
    }
    $product = $item->get_product();
    if ($product instanceof WC_Product && rumble_wc_bridge_site_slug_from_affiliate_sku($product->get_sku()) !== '') {
      return true;
    }
  }

  return $is_api_order;
}

function rumble_wc_bridge_order_is_existing_soundwave_backlog(WC_Order $order){
  if (rumble_wc_bridge_order_is_rumble_created($order)) return false;
  if ($order->get_status() !== 'on-hold') return false;
  if (rumble_wc_bridge_order_has_soundwave_data($order)) return true;

  $created_via = method_exists($order, 'get_created_via') ? sanitize_key((string) $order->get_created_via()) : '';
  if (in_array($created_via, ['rest-api', 'api'], true)) return true;

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    $source = sanitize_key((string) ($payload['source'] ?? $payload['form_source'] ?? ''));
    if (in_array($source, ['soundwave', 'affiliate', 'api'], true)) return true;
  }

  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    foreach ([
      'Variation SKU', 'Parent SKU', 'SKU', '_sku', 'sku',
      'Affiliate SKU', 'aff_sku', 'resolved_sku', 'bb_sku',
      'Site Slug', 'site_slug', 'Affiliate Product ID', 'aff_product_id',
      'Affiliate Variation ID', 'aff_variation_id',
    ] as $key) {
      if (rumble_wc_bridge_clean($item->get_meta($key)) !== '') return true;
    }
  }

  return false;
}

function rumble_wc_bridge_force_soundwave_ecom_migration(){
  if (!function_exists('wc_get_orders')) return;

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => ['on-hold', 'pending', 'processing', 'ecom'],
  ]);

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (!rumble_wc_bridge_order_is_existing_soundwave_backlog($order) && !($order->get_status() === 'ecom' && rumble_wc_bridge_order_has_soundwave_data($order))) continue;

    // Duplicate affiliate imports are audit records only. They must never be
    // reclassified as active popup-store orders by the legacy migration.
    if (absint($order->get_meta('_rumble_popup_duplicate_of')) > 0) {
      if ($order->get_status() !== 'cancelled') {
        $order->set_status('cancelled', 'Rumble: duplicate affiliate import remains cancelled.');
        $order->save();
      }
      continue;
    }

    $changed = false;
    $site_slug = rumble_wc_bridge_order_affiliate_site_slug($order);
    $site_url = rumble_wc_bridge_order_affiliate_site_url($order);
    $store_name = rumble_wc_bridge_order_affiliate_store_name($order);
    $store_state = rumble_wc_bridge_snapshot_store_state($order);
    $affiliate_job_name = rumble_wc_bridge_clean(rumble_wc_bridge_affiliate_job_name($order));
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    if (!is_array($payload)) $payload = [];

    if ($affiliate_job_name !== '' && (string) ($payload['job_name'] ?? '') !== $affiliate_job_name) {
      $payload['job_name'] = $affiliate_job_name;
      $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
      $changed = true;
    }

    foreach ([
      '_rumble_job_name' => $affiliate_job_name,
      '_rumble_affiliate_site_slug' => $site_slug,
      '_rumble_affiliate_site_url' => $site_url,
      '_rumble_affiliate_store_name' => $store_name,
    ] as $key => $value) {
      if ((string) $value === '') continue;
      if ((string) $order->get_meta($key) !== (string) $value) {
        $order->update_meta_data($key, $value);
        $changed = true;
      }
    }

    $target_status = rumble_wc_bridge_imported_order_status($order);
    if ($order->get_status() !== $target_status && $target_status === 'on-hold') {
      $order->set_status(
        $target_status,
        'Rumble: Soundwave backlog migration kept this order in Order Goods.'
      );
      $changed = true;
    }

    if ($changed) {
      $order->save();
    } else {
      rumble_wc_bridge_sync_order($order, false);
    }
  }
}

function rumble_wc_bridge_fix_soundwave_affiliate_job_names(){
  if (!function_exists('wc_get_orders')) return 0;

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => array_keys(wc_get_order_statuses()),
  ]);

  $updated = 0;

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (rumble_wc_bridge_order_is_rumble_created($order)) continue;
    if (!rumble_wc_bridge_order_has_soundwave_data($order)) continue;

    $affiliate_job_name = rumble_wc_bridge_clean(rumble_wc_bridge_affiliate_job_name($order));
    if ($affiliate_job_name === '') continue;

    $changed = false;
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    if (!is_array($payload)) $payload = [];

    if ((string) ($payload['job_name'] ?? '') !== $affiliate_job_name) {
      $payload['job_name'] = $affiliate_job_name;
      $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
      $changed = true;
    }

    if ((string) $order->get_meta('_rumble_job_name') !== $affiliate_job_name) {
      $order->update_meta_data('_rumble_job_name', $affiliate_job_name);
      $changed = true;
    }

    if ((string) $order->get_meta('_rumble_affiliate_store_name') !== $affiliate_job_name) {
      $order->update_meta_data('_rumble_affiliate_store_name', $affiliate_job_name);
      $changed = true;
    }

    if ($changed) {
      $order->save();
      $updated++;
    }
  }

  return $updated;
}

function rumble_wc_bridge_fix_soundwave_affiliate_fulfillment(){
  if (!function_exists('wc_get_orders')) return 0;

  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => array_keys(wc_get_order_statuses()),
  ]);

  $updated = 0;

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if (rumble_wc_bridge_order_is_rumble_created($order)) continue;
    if (!rumble_wc_bridge_order_has_soundwave_data($order)) continue;

    $fulfillment = rumble_wc_bridge_affiliate_fulfillment($order);
    if (empty($fulfillment['pickup']) && empty($fulfillment['ship']) && empty($fulfillment['deliver'])) continue;

    $changed = false;
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    if (!is_array($payload)) $payload = [];

    foreach (['pickup', 'ship', 'deliver'] as $key) {
      $value = (string) ($fulfillment[$key] ?? '');
      if ((string) ($payload[$key] ?? '') !== $value) {
        $payload[$key] = $value;
        $changed = true;
      }
    }

    if ($changed) {
      $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
      $order->save();
      $updated++;
    }
  }

  return $updated;
}

function rumble_wc_bridge_force_specific_orders_to_ecom(){
  if (!function_exists('wc_get_orders')) return;

  $target_numbers = ['44493', '44510', '44512', '44513', '44554'];
  $orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'status' => ['on-hold', 'processing', 'ecom', 'wc-on-hold', 'wc-processing', 'wc-ecom'],
  ]);

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;

    $order_id = (string) $order->get_id();
    $order_number = (string) $order->get_order_number();
    if (!in_array($order_id, $target_numbers, true) && !in_array($order_number, $target_numbers, true)) {
      continue;
    }

    $changed = false;
    $affiliate_job_name = rumble_wc_bridge_clean(rumble_wc_bridge_affiliate_job_name($order));
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    if (!is_array($payload)) $payload = [];

    if ($affiliate_job_name !== '' && (string) ($payload['job_name'] ?? '') !== $affiliate_job_name) {
      $payload['job_name'] = $affiliate_job_name;
      $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
      $changed = true;
    }

    if ($affiliate_job_name !== '' && (string) $order->get_meta('_rumble_job_name') !== $affiliate_job_name) {
      $order->update_meta_data('_rumble_job_name', $affiliate_job_name);
      $changed = true;
    }

    if ($order->get_status() !== 'on-hold') {
      $order->set_status('on-hold', 'Rumble: One-time explicit migration kept this imported order in Order Goods.');
      $changed = true;
    }

    if ($changed) $order->save();
  }
}
