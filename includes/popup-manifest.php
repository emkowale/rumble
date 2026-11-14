<?php
if (!defined('ABSPATH')) exit;

/* The affiliate site sends this only after its popup has closed.  It is the
 * source-of-truth list that prevents a partial hub import becoming a master. */
function rumble_popup_manifest_key(string $site_slug, int $closing_timestamp): string {
  return 'rumble_popup_manifest_' . md5(sanitize_key($site_slug) . '|' . $closing_timestamp);
}

function rumble_popup_manifest_checksum(string $site_slug, int $closing_timestamp, array $source_ids, int $pieces): string {
  $source_ids = array_values(array_unique(array_map('strval', $source_ids)));
  sort($source_ids, SORT_NATURAL);
  return hash('sha256', wp_json_encode([
    'site_slug' => sanitize_key($site_slug),
    'closing_timestamp' => $closing_timestamp,
    'source_order_ids' => $source_ids,
    'pieces' => $pieces,
  ]));
}

function rumble_popup_manifest_get(string $site_slug, int $closing_timestamp): array {
  $manifest = get_option(rumble_popup_manifest_key($site_slug, $closing_timestamp), []);
  return is_array($manifest) ? $manifest : [];
}

function rumble_popup_manifest_find_sources(string $site_slug, array $affiliate_ids): array {
  $found = []; $missing = [];
  foreach (array_values(array_unique(array_map('strval', $affiliate_ids))) as $affiliate_id) {
    $match_ids = wc_get_orders([
      'limit' => -1,
      'return' => 'ids',
      'status' => array_keys(wc_get_order_statuses()),
      'meta_key' => '_affiliate_meta_id',
      'meta_value' => $affiliate_id,
    ]);
    $source = false;
    foreach ($match_ids as $match_id) {
      $candidate = wc_get_order($match_id);
      if (!$candidate instanceof WC_Order) continue;
      if (rumble_wc_bridge_is_popup_master_order($candidate)) continue;
      if (absint($candidate->get_meta('_rumble_popup_duplicate_of')) > 0) continue;
      if ($candidate->get_status() === 'cancelled' && (string) $candidate->get_meta('_rumble_popup_deferred') !== '1') continue;
      if (rumble_wc_bridge_order_affiliate_site_slug($candidate) !== sanitize_key($site_slug)) continue;
      $source = $candidate;
      break;
    }
    if ($source instanceof WC_Order) $found[$affiliate_id] = $source;
    else $missing[] = $affiliate_id;
  }
  return ['orders' => array_values($found), 'missing' => $missing];
}

function rumble_popup_manifest_order_pieces(array $orders): int {
  $pieces = 0;
  foreach ($orders as $order) foreach ($order->get_items('line_item') as $item) $pieces += max(0, (int) $item->get_quantity());
  return $pieces;
}

function rumble_popup_manifest_can_finalize(string $site_slug, int $closing_timestamp): array {
  $manifest = rumble_popup_manifest_get($site_slug, $closing_timestamp);
  if (!$manifest) return ['ready' => false, 'manifest' => [], 'orders' => [], 'missing' => []];
  $resolved = rumble_popup_manifest_find_sources($site_slug, (array) ($manifest['source_order_ids'] ?? []));
  $pieces = rumble_popup_manifest_order_pieces($resolved['orders']);
  $ready = empty($resolved['missing'])
    && count($resolved['orders']) === (int) ($manifest['order_count'] ?? 0)
    && $pieces === (int) ($manifest['pieces'] ?? 0);
  return ['ready' => $ready, 'manifest' => $manifest, 'orders' => $resolved['orders'], 'missing' => $resolved['missing'], 'pieces' => $pieces];
}

function rumble_popup_manifest_rest_permission(WP_REST_Request $request) {
  // WooCommerce authenticates wc-* namespaces and enforces API key write access.
  return current_user_can('edit_shop_orders')
    ? true : new WP_Error('rumble_popup_forbidden', 'Order write access is required.', ['status' => 403]);
}

function rumble_popup_manifest_receive(WP_REST_Request $request) {
  $data = $request->get_json_params();
  if (!is_array($data)) return new WP_Error('rumble_popup_manifest_invalid', 'Expected a JSON manifest.', ['status' => 400]);
  $site_slug = sanitize_key((string) ($data['site_slug'] ?? ''));
  $closing_date = sanitize_text_field((string) ($data['closing_date'] ?? ''));
  $closing_timestamp = absint($data['closing_timestamp'] ?? 0);
  $source_ids = array_values(array_unique(array_filter(array_map('strval', (array) ($data['source_order_ids'] ?? [])))));
  $pieces = absint($data['pieces'] ?? 0);
  if ($site_slug === '' || $closing_date === '' || $closing_timestamp <= 0 || $closing_timestamp > time() || !$source_ids) {
    return new WP_Error('rumble_popup_manifest_missing_fields', 'The popup manifest is missing its store, close, or order information.', ['status' => 400]);
  }
  $checksum = rumble_popup_manifest_checksum($site_slug, $closing_timestamp, $source_ids, $pieces);
  if (!hash_equals($checksum, (string) ($data['checksum'] ?? ''))) {
    return new WP_Error('rumble_popup_manifest_checksum', 'The popup manifest checksum did not match.', ['status' => 400]);
  }
  // Do not re-import orders from a deliberately archived production cycle.
  $existing = rumble_wc_bridge_find_popup_master_order($site_slug, $closing_date, $closing_timestamp);
  if (is_wp_error($existing)) return $existing;
  $manifest = [
    'site_slug' => $site_slug, 'closing_date' => $closing_date,
    'closing_timestamp' => $closing_timestamp, 'source_order_ids' => $source_ids,
    'order_count' => count($source_ids), 'pieces' => $pieces, 'checksum' => $checksum,
    'received_at' => current_time('mysql'),
  ];
  update_option(rumble_popup_manifest_key($site_slug, $closing_timestamp), $manifest, false);
  $result = rumble_popup_manifest_can_finalize($site_slug, $closing_timestamp);
  if (!$result['ready']) {
    rumble_log_event('popup_manifest_pending', 'Popup manifest received; waiting for every affiliate order before consolidation.', [
      'allow_system' => true, 'details' => ['site_slug' => $site_slug, 'expected_orders' => count($source_ids), 'missing_order_ids' => $result['missing'], 'expected_pieces' => $pieces, 'received_pieces' => $result['pieces']],
    ]);
    return new WP_REST_Response(['accepted' => true, 'complete' => false, 'missing_source_order_ids' => $result['missing'], 'expected_order_count' => count($source_ids), 'received_order_count' => count($result['orders'])], 202);
  }
  $state = ['site_slug' => $site_slug, 'closing_date' => $closing_date, 'closing_timestamp' => $closing_timestamp, 'is_popup' => true];
  $master = rumble_wc_bridge_finalize_popup_master($result['orders'], $state);
  if (is_wp_error($master)) {
    rumble_log_event('popup_manifest_conflict', 'Popup manifest was verified but not consolidated because its cycle conflicts with an existing master.', [
      'allow_system' => true,
      'details' => ['site_slug' => $site_slug, 'closing_date' => $closing_date, 'error' => $master->get_error_code(), 'error_data' => $master->get_error_data()],
    ]);
    $error_data = $master->get_error_data();
    $status = is_array($error_data) ? (int) ($error_data['status'] ?? 409) : 409;
    return new WP_REST_Response([
      'accepted' => true,
      'complete' => false,
      'error' => $master->get_error_code(),
      'message' => $master->get_error_message(),
    ], $status);
  }
  if (!$master instanceof WC_Order) return new WP_Error('rumble_popup_create_failed', 'Could not create the production order.', ['status' => 500]);
  rumble_log_event('popup_manifest_confirmed', 'Popup manifest verified and consolidated.', [
    'allow_system' => true, 'object_type' => 'order', 'object_id' => $master instanceof WC_Order ? $master->get_id() : 0,
    'details' => ['site_slug' => $site_slug, 'order_count' => count($result['orders']), 'pieces' => $result['pieces']],
  ]);
  return new WP_REST_Response(['accepted' => true, 'complete' => true, 'master_order_id' => $master instanceof WC_Order ? $master->get_id() : 0, 'order_count' => count($result['orders']), 'pieces' => $result['pieces'], 'master_status' => $master->get_status()], 200);
}

add_action('rest_api_init', function(){
  register_rest_route('wc-rumble/v1', '/popup-manifest', ['methods' => 'POST', 'callback' => 'rumble_popup_manifest_receive', 'permission_callback' => 'rumble_popup_manifest_rest_permission']);
});
