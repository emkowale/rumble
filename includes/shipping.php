<?php
if (!defined('ABSPATH')) exit;

/** Native shipping preparation. Never buys postage or changes order state. */
const RUMBLE_SHIPPING_OPTION = 'rumble_shipping_settings';
const RUMBLE_SHIPPING_POST_TYPE = 'rumble_shipment';

function rumble_shipping_settings(): array {
  $saved = get_option(RUMBLE_SHIPPING_OPTION, []);
  $settings = array_merge(['mode' => 'production', 'from' => [], 'test_key' => '', 'production_key' => ''], is_array($saved) ? $saved : []);
  $contact = is_array($settings['from']) ? $settings['from'] : [];
  $settings['from'] = array_merge($contact, rumble_store_address());
  if (empty($settings['from']['name'])) $settings['from']['name'] = get_bloginfo('name');
  if (empty($settings['from']['company'])) $settings['from']['company'] = get_bloginfo('name');
  return $settings;
}
function rumble_shipping_can_access(): bool {
  return current_user_can('manage_options') || rumble_current_user_can_access();
}
function rumble_shipping_url(array $args = []): string {
  return add_query_arg($args, admin_url('admin.php?page=rumble-shipping'));
}
function rumble_shipping_is_native(): bool {
  return function_exists('rumble_shipping_provider') && rumble_shipping_provider() === 'easypost';
}
function rumble_shipping_order_is_ready($order): bool {
  if (!$order instanceof WC_Order) return false;
  if ($order->has_status('ready-ship')) return true;

  $state = $order->get_meta('_rumble_popup_fulfillment');
  $master_id = is_array($state) ? absint($state['master_id'] ?? 0) : 0;
  if ($master_id < 1 || ($state['status'] ?? '') !== 'packed') return false;
  $linked_master = absint($order->get_meta('_rumble_popup_master_order_id'));
  if ($linked_master && $linked_master !== $master_id) return false;

  if (function_exists('rumble_wc_bridge_affiliate_fulfillment')) {
    $fulfillment = rumble_wc_bridge_affiliate_fulfillment($order);
    if (empty($fulfillment['ship']) || !empty($fulfillment['pickup']) || !empty($fulfillment['deliver'])) return false;
  }
  return true;
}
function rumble_shipping_order_can_partial_ship($order): bool {
  if (!$order instanceof WC_Order) return false;
  $popup_state = $order->get_meta('_rumble_popup_fulfillment');
  $popup_ready = is_array($popup_state) && ($popup_state['status'] ?? '') === 'packed';
  if (in_array($order->get_status(), ['refunded', 'failed', 'trash'], true)) return false;
  if (in_array($order->get_status(), ['completed', 'cancelled'], true) && !$popup_ready) return false;
  if (function_exists('rumble_wc_bridge_affiliate_fulfillment')) {
    $fulfillment = rumble_wc_bridge_affiliate_fulfillment($order);
    if (is_array($fulfillment) && array_intersect(['ship', 'pickup', 'deliver'], array_keys($fulfillment))) {
      if (empty($fulfillment['ship']) || !empty($fulfillment['pickup']) || !empty($fulfillment['deliver'])) return false;
    }
  }
  return true;
}
function rumble_shipping_order_url($order): string {
  $id = $order instanceof WC_Order ? $order->get_id() : absint($order);
  return rumble_shipping_url(['order_id' => $id]);
}
function rumble_shipping_label_url(int $shipment_id): string {
  return add_query_arg([
    'action' => 'rumble_shipping_label_pdf',
    'shipment_id' => $shipment_id,
    '_wpnonce' => wp_create_nonce('rumble_shipping'),
  ], admin_url('admin-post.php'));
}
function rumble_shipping_record_has_active_label(array $record): bool {
  $refund_status = sanitize_key((string) ($record['refund_status'] ?? ''));
  return ($record['status'] ?? '') === 'purchased' && !empty($record['label_pdf']) && ($refund_status === '' || $refund_status === 'rejected');
}
function rumble_shipping_latest_label_id(WC_Order $order): int {
  $ids = array_reverse(array_values(array_filter(array_map('absint', (array) $order->get_meta('_rumble_easypost_shipment_ids', true)))));
  foreach ($ids as $id) {
    $record = get_post_meta($id, '_rumble_shipment', true);
    if (get_post_type($id) === RUMBLE_SHIPPING_POST_TYPE && is_array($record) && rumble_shipping_record_has_active_label($record)) return $id;
  }
  return 0;
}

/** Return active purchased packages with carrier tracking links for order controls. */
function rumble_shipping_order_tracking(WC_Order $order): array {
  $packages = [];
  $shipment_ids = array_unique(array_filter(array_map('absint', (array) $order->get_meta('_rumble_easypost_shipment_ids', true))));
  foreach ($shipment_ids as $shipment_id) {
    $record = get_post_meta($shipment_id, '_rumble_shipment', true);
    if (get_post_type($shipment_id) !== RUMBLE_SHIPPING_POST_TYPE || !is_array($record) || !rumble_shipping_record_has_active_label($record)) continue;
    $tracking = preg_replace('/[^A-Za-z0-9]/', '', (string) ($record['tracking_code'] ?? ''));
    if ($tracking === '') continue;
    $carrier = strtoupper(trim((string) ($record['purchased_carrier'] ?? '')));
    $url = '';
    if (strpos($carrier, 'UPS') !== false) $url = 'https://www.ups.com/track?tracknum=' . rawurlencode($tracking);
    elseif (strpos($carrier, 'FEDEX') !== false) $url = 'https://www.fedex.com/fedextrack/?trknbr=' . rawurlencode($tracking);
    elseif (strpos($carrier, 'USPS') !== false) $url = 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . rawurlencode($tracking);
    if ($url === '') continue;
    $packages[] = ['carrier' => rumble_shipping_carrier_label($carrier) ?: $carrier, 'tracking' => $tracking, 'url' => $url];
  }
  return $packages;
}

function rumble_shipping_render_tracking_link(WC_Order $order, string $class = 'rumble-shipping-link'): void {
  $packages = rumble_shipping_order_tracking($order);
  if (!$packages) return;
  $label = count($packages) === 1 ? 'Track Package' : 'Track Packages';
  echo '<details class="rumble-status-dropdown rumble-tracking-dropdown">';
  echo '<summary aria-label="' . esc_attr($label) . '">' . esc_html($label) . '</summary><div>';
  foreach ($packages as $package) {
    echo '<a target="_blank" rel="noopener noreferrer" href="' . esc_url($package['url']) . '"><strong>' . esc_html($package['carrier']) . '</strong><span>' . esc_html($package['tracking']) . '</span></a>';
  }
  echo '</div></details>';
}

function rumble_shipping_order_package_summary(WC_Order $order): array {
  $shipped = [];
  foreach ((array) $order->get_meta('_rumble_easypost_shipment_ids', true) as $shipment_id) {
    $record = get_post_meta(absint($shipment_id), '_rumble_shipment', true);
    if (!is_array($record) || !rumble_shipping_record_has_active_label($record)) continue;
    foreach ((array) ($record['package_items'] ?? []) as $item_id => $quantities) {
      $item_id = absint($item_id);
      if (!$item_id) continue;
      if (is_array($quantities)) foreach ($quantities as $size => $quantity) {
        $size = strtoupper((string) $size);
        $size = in_array($size, ['XS', 'S', 'M', 'L', 'XL'], true) ? $size : 'OTHER';
        $shipped[$item_id][$size] = ($shipped[$item_id][$size] ?? 0) + max(0, (int) $quantity);
      }
      else $shipped[$item_id]['OTHER'] = ($shipped[$item_id]['OTHER'] ?? 0) + max(0, (int) $quantities);
    }
  }
  $items = [];
  foreach ($order->get_items('line_item') as $item_id => $item) {
    $ordered = max(0, (int) $item->get_quantity());
    $name = (string) $item->get_name();
    $color = trim((string) $item->get_meta('Color'));
    $sizes = trim((string) $item->get_meta('Sizes'));
    $ordered_sizes = ['XS' => 0, 'S' => 0, 'M' => 0, 'L' => 0, 'XL' => 0, 'OTHER' => 0];
    if (function_exists('rumble_order_item_size_breakdown')) {
      $breakdown = rumble_order_item_size_breakdown($item);
      foreach (['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', 'other' => 'OTHER'] as $key => $label) $ordered_sizes[$label] = absint($breakdown[$key] ?? 0);
    } else foreach (explode(',', $sizes) as $part) {
      if (!preg_match('/^\s*(XS|S|M|L|XL|2XL|3XL|4XL|5XL|6XL|Other)\s*:\s*(\d+)/i', $part, $match)) continue;
      $size = strtoupper($match[1]); $size = in_array($size, ['XS', 'S', 'M', 'L', 'XL'], true) ? $size : 'OTHER';
      $ordered_sizes[$size] += absint($match[2]);
    }
    if (array_sum($ordered_sizes) === 0) $ordered_sizes['OTHER'] = $ordered;
    $size_rows = [];
    foreach ($ordered_sizes as $size => $quantity) if ($quantity > 0) {
      $sent = min($quantity, (int) ($shipped[$item_id][$size] ?? 0));
      $size_rows[$size] = ['ordered' => $quantity, 'shipped' => $sent, 'remaining' => max(0, $quantity - $sent)];
    }
    $items[] = ['name' => $name, 'color' => $color, 'item_id' => (int) $item_id, 'sizes' => $size_rows];
  }
  return $items;
}

function rumble_shipping_validate_package_items(WC_Order $order, array $input): array {
  $summary = rumble_shipping_order_package_summary($order);
  $allowed = [];
  foreach ($summary as $item) foreach ((array) ($item['sizes'] ?? []) as $size => $size_data) $allowed[(int) $item['item_id']][strtoupper((string) $size)] = (int) $size_data['remaining'];
  $selected = [];
  foreach ($input as $item_id => $quantities) {
    $item_id = absint($item_id); if (!is_array($quantities) || !array_key_exists($item_id, $allowed)) return new WP_Error('shipping_package_items', 'Choose quantities only from the remaining items on this order.');
    foreach ($quantities as $size => $quantity) {
      $size = strtoupper((string) $size); $quantity = is_numeric($quantity) ? (int) $quantity : 0;
      if ($quantity < 0 || !array_key_exists($size, $allowed[$item_id]) || $quantity > $allowed[$item_id][$size]) return new WP_Error('shipping_package_items', 'Choose quantities only from the remaining items on this order.');
      if ($quantity > 0) $selected[$item_id][$size] = $quantity;
    }
  }
  if (!$selected) return new WP_Error('shipping_package_items', 'Choose at least one item for this package.');
  return $selected;
}

function rumble_shipping_package_description(WC_Order $order, array $package_items): string {
  $parts = [];
  foreach ($order->get_items('line_item') as $item_id => $item) {
    $quantities = $package_items[$item_id] ?? [];
    if (!is_array($quantities)) continue;
    $sizes = [];
    foreach ($quantities as $size => $quantity) if ((int) $quantity > 0) $sizes[] = (($size === 'OTHER') ? 'Other' : $size) . ': ' . (int) $quantity;
    if ($sizes) $parts[] = $item->get_name() . ' (' . implode(', ', $sizes) . ')';
  }
  return implode('; ', $parts);
}

function rumble_shipping_add_purchase_note(int $shipment_id, array $record): void {
  $order = !empty($record['order_id']) ? wc_get_order((int) $record['order_id']) : false;
  if (!$order instanceof WC_Order || !empty($record['purchase_note_added'])) return;
  $package = rumble_shipping_package_description($order, (array) ($record['package_items'] ?? []));
  $tracking = sanitize_text_field((string) ($record['tracking_code'] ?? ''));
  $note = 'Shipping label created';
  if ($package !== '') $note .= '. Package: ' . $package;
  if ($tracking !== '') $note .= '. Tracking: ' . $tracking;
  $order->add_order_note($note, false, true);
  $record['purchase_note_added'] = time();
  update_post_meta($shipment_id, '_rumble_shipment', $record);
}

function rumble_shipping_render_remaining($order): void {
  if (!$order instanceof WC_Order || !rumble_shipping_is_native()) return;
  $items = rumble_shipping_order_package_summary($order);
  if (!$items) return;
  echo '<div class="rumble-shipping-remaining"><h3>Shipping Remaining</h3><div class="rumble-detail-items rumble-detail-items-grid rumble-shipping-package-items"><div class="rumble-detail-items-row rumble-detail-items-head"><span>Description</span><span>Color</span><span>XS</span><span>S</span><span>M</span><span>L</span><span>XL</span><span>Other</span></div>';
  $has_remaining = false;
  foreach ($items as $item) {
    $sizes = (array) ($item['sizes'] ?? []);
    if (!array_filter($sizes, static fn($size) => (int) ($size['remaining'] ?? 0) > 0)) continue;
    $has_remaining = true;
    echo '<div class="rumble-detail-items-row"><span>' . esc_html($item['name']) . '</span><span>' . esc_html($item['color'] ?: '-') . '</span>';
    foreach (['XS', 'S', 'M', 'L', 'XL', 'OTHER'] as $size) echo '<span>' . esc_html((string) ($sizes[$size]['remaining'] ?? '-')) . '</span>';
    echo '</div>';
  }
  if (!$has_remaining) echo '<div class="rumble-shipping-remaining-complete">All item quantities have been assigned to active shipping labels.</div>';
  echo '</div></div>';
}
function rumble_shipping_render_order_link($order, string $class = 'rumble-shipping-link'): void {
  if (!rumble_shipping_is_native() || !$order instanceof WC_Order) return;
  $label_id = rumble_shipping_latest_label_id($order);
  if ($label_id) {
    echo '<a class="' . esc_attr($class) . '" target="_blank" rel="noopener" href="' . esc_url(rumble_shipping_label_url($label_id)) . '">Reprint Shipping Label</a>';
    if (rumble_shipping_order_can_partial_ship($order)) echo ' <button type="button" class="' . esc_attr($class) . '" data-rumble-shipping-label data-order-id="' . esc_attr((string) $order->get_id()) . '">Ship Another Package</button>';
    return;
  }
  if (!rumble_shipping_order_can_partial_ship($order)) return;
  echo '<button type="button" class="' . esc_attr($class) . '" data-rumble-shipping-label data-order-id="' . esc_attr((string) $order->get_id()) . '">Print Shipping Label</button>';
}
function rumble_shipping_secret(string $value, bool $decrypt = false): string {
  if ($value === '' || !function_exists('openssl_encrypt')) return '';
  $key = hash('sha256', wp_salt('auth') . '|rumble-shipping-v1', true);
  if ($decrypt) {
    $raw = base64_decode($value, true);
    if ($raw === false || strlen($raw) < 29) return '';
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
  }
  $iv = random_bytes(12);
  $tag = '';
  $encrypted = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
  return $encrypted === false ? '' : base64_encode($iv . $tag . $encrypted);
}
function rumble_shipping_api(string $path, string $mode, array $body = [], string $method = 'GET') {
  if (!in_array($mode, ['test', 'production'], true)) return new WP_Error('shipping_mode', 'Invalid shipping mode.');
  $allowed = ($method === 'GET' && (in_array($path, ['/carrier_accounts', '/payment_methods'], true) || preg_match('#^/shipments/shp_[A-Za-z0-9]+$#', $path)))
    || ($method === 'POST' && ($path === '/shipments' || preg_match('#^/shipments/shp_[A-Za-z0-9]+/(buy|refund)$#', $path)));
  if (!$allowed) return new WP_Error('shipping_endpoint', 'Unsupported shipping operation.');
  $settings = rumble_shipping_settings();
  $key = rumble_shipping_secret((string) $settings[$mode . '_key'], true);
  if ($key === '') return new WP_Error('shipping_key', 'Save an EasyPost ' . $mode . ' API key in Rumble settings first.');
  $args = ['method' => $method, 'timeout' => 30, 'redirection' => 0, 'headers' => ['Authorization' => 'Basic ' . base64_encode($key . ':'), 'Content-Type' => 'application/json', 'Accept' => 'application/json']];
  if ($method === 'POST') $args['body'] = wp_json_encode($body);
  $response = wp_remote_request('https://api.easypost.com/v2' . $path, $args);
  // Do not expose provider payloads, which can contain addresses or credentials.
  if (is_wp_error($response)) return new WP_Error('shipping_network', 'EasyPost could not be reached. Please try again.');
  $code = wp_remote_retrieve_response_code($response);
  $data = json_decode(wp_remote_retrieve_body($response), true);
  if ($code < 200 || $code >= 300) {
    $provider_code = sanitize_text_field((string) ($data['error']['code'] ?? ''));
    if (in_array($code, [401, 403], true)) {
      $message = 'EasyPost rejected the API key. Check that it is active and belongs to the selected mode.';
    } elseif ($provider_code === 'ADDRESS.VERIFY.FAILURE') {
      $message = 'EasyPost could not verify an address. Check the saved ship-from address and the customer destination. No postage was purchased.';
    } else {
      $message = 'EasyPost could not complete the request (HTTP ' . (int) $code . '). Check the addresses, parcel, billing, and enabled carriers.';
    }
    return new WP_Error('shipping_api', $message);
  }
  return is_array($data) ? $data : new WP_Error('shipping_response', 'EasyPost returned an unreadable response.');
}

function rumble_shipping_billing_ready(string $mode) {
  if ($mode !== 'production') return true;
  $result = rumble_shipping_api('/payment_methods', 'production');
  if (is_wp_error($result)) return $result;
  foreach (['primary_payment_method', 'secondary_payment_method'] as $key) if (!empty($result[$key]['id'])) return true;
  return new WP_Error('shipping_billing', 'EasyPost production billing is not set up. Add a payment method and fund or enable automatic funding for the EasyPost Wallet, then try again. No postage was purchased.');
}

function rumble_shipping_selected_rate(array $record): ?array {
  foreach ((array) ($record['rates'] ?? []) as $rate) {
    if (($rate['id'] ?? '') === ($record['selected_rate'] ?? '')) return $rate;
  }
  return null;
}

function rumble_shipping_purchase_data(array $shipment): array {
  $label = is_array($shipment['postage_label'] ?? null) ? $shipment['postage_label'] : [];
  $rate = is_array($shipment['selected_rate'] ?? null) ? $shipment['selected_rate'] : [];
  $tracker = is_array($shipment['tracker'] ?? null) ? $shipment['tracker'] : [];
  return [
    'status' => 'purchased',
    'tracking_code' => sanitize_text_field((string) ($shipment['tracking_code'] ?? '')),
    'tracker_id' => sanitize_text_field((string) ($tracker['id'] ?? '')),
    'provider_status' => sanitize_text_field((string) ($shipment['status'] ?? '')),
    'purchased_rate_id' => sanitize_text_field((string) ($rate['id'] ?? '')),
    'purchased_carrier' => sanitize_text_field((string) ($rate['carrier'] ?? '')),
    'purchased_service' => sanitize_text_field((string) ($rate['service'] ?? '')),
    'purchased_cost' => is_numeric($rate['rate'] ?? null) ? (string) $rate['rate'] : '',
    'label_pdf_url' => esc_url_raw((string) ($label['label_pdf_url'] ?? ($label['label_url'] ?? ''))),
    'label_id' => sanitize_text_field((string) ($label['id'] ?? '')),
    'refund_status' => sanitize_text_field((string) ($shipment['refund_status'] ?? '')),
  ];
}

function rumble_shipping_popup_status_for_record(array $record): string {
  $refund_status = sanitize_key((string) ($record['refund_status'] ?? ''));
  return $refund_status !== '' && $refund_status !== 'rejected' ? 'packed' : 'shipped';
}

function rumble_shipping_sync_popup_status(array $record): void {
  $order_id = absint($record['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order) return;
  $state = $order->get_meta('_rumble_popup_fulfillment');
  $master_id = is_array($state) ? absint($state['master_id'] ?? 0) : 0;
  if ($master_id < 1 || absint($order->get_meta('_rumble_popup_master_order_id')) !== $master_id) return;

  $next_status = rumble_shipping_popup_status_for_record($record);
  $current_status = sanitize_key((string) ($state['status'] ?? ''));
  if ($current_status === $next_status) return;
  if ($next_status === 'shipped' && $current_status !== 'packed') return;
  if ($next_status === 'packed' && $current_status !== 'shipped') return;

  $state['status'] = $next_status;
  $state['revision'] = (int) ($state['revision'] ?? 0) + 1;
  $state['by'] = 'EasyPost';
  $state['user_id'] = get_current_user_id();
  $state['at'] = current_time('mysql');
  $order->update_meta_data('_rumble_popup_fulfillment', $state);
  $order->save();

  $master = wc_get_order($master_id);
  if ($master instanceof WC_Order) {
    $number = $order->get_meta('_affiliate_meta_id') ?: $order->get_order_number();
    $reason = $next_status === 'shipped' ? 'EasyPost label purchased' : 'EasyPost label voided or refund requested';
    $master->add_order_note('Customer order #' . $number . ': Package status changed from ' . ucfirst(str_replace('_', ' ', $current_status)) . ' to ' . ucfirst($next_status) . ' — ' . $reason . '.', false, true);
    if ($next_status === 'shipped' && function_exists('rumble_popup_complete_if_fulfilled')) rumble_popup_complete_if_fulfilled($master);
  }
}

function rumble_shipping_fetch_label(string $url) {
  if ($url === '' || wp_http_validate_url($url) === false) return new WP_Error('shipping_label_url', 'EasyPost did not return a valid label URL.');
  $response = wp_safe_remote_get($url, ['timeout' => 30, 'redirection' => 3, 'limit_response_size' => 5 * MB_IN_BYTES]);
  if (is_wp_error($response)) return new WP_Error('shipping_label_download', 'The purchased label could not be downloaded. Use Refresh Purchase to try again.');
  $body = wp_remote_retrieve_body($response);
  if (wp_remote_retrieve_response_code($response) !== 200 || !str_starts_with($body, '%PDF-')) return new WP_Error('shipping_label_pdf', 'EasyPost did not return a readable PDF label. Use Refresh Purchase to try again.');
  return $body;
}

function rumble_shipping_apply_purchase(int $id, array $record, array $shipment) {
  if (($shipment['mode'] ?? '') !== ($record['mode'] ?? '')) return new WP_Error('shipping_mode', 'EasyPost returned a shipment from the wrong mode.');
  if (empty($shipment['postage_label']) || empty($shipment['tracking_code'])) return new WP_Error('shipping_unpurchased', 'EasyPost has not issued postage for this shipment.');
  $record = array_merge($record, rumble_shipping_purchase_data($shipment));
  $record['purchased_at'] = $record['purchased_at'] ?? time();
  $label = rumble_shipping_fetch_label($record['label_pdf_url']);
  if (!is_wp_error($label)) $record['label_pdf'] = rumble_shipping_secret($label);
  update_post_meta($id, '_rumble_shipment', $record);
  if (!empty($record['order_id']) && ($order = wc_get_order((int) $record['order_id'])) instanceof WC_Order) {
    $ids = array_filter(array_map('absint', (array) $order->get_meta('_rumble_easypost_shipment_ids', true)));
    if (!in_array($id, $ids, true)) { $ids[] = $id; $order->update_meta_data('_rumble_easypost_shipment_ids', array_values($ids)); $order->save(); }
  }
  rumble_shipping_add_purchase_note($id, $record);
  rumble_shipping_sync_popup_status($record);
  return $record;
}
function rumble_shipping_address(array $input): array {
  $clean = [];
  foreach (['name', 'company', 'street1', 'street2', 'city', 'state', 'zip', 'country', 'phone'] as $key) $clean[$key] = sanitize_text_field((string) ($input[$key] ?? ''));
  $clean['country'] = strtoupper($clean['country'] ?: 'US');
  $clean['state'] = strtoupper($clean['state']);
  $clean['email'] = sanitize_email((string) ($input['email'] ?? ''));
  return $clean;
}
function rumble_shipping_validate_address(array $address) {
  foreach (['name', 'street1', 'city', 'state', 'zip'] as $field) if (trim((string) ($address[$field] ?? '')) === '') return new WP_Error('shipping_address', 'Complete the name, street, city, state, and ZIP code for both addresses.');
  if (($address['country'] ?? '') !== 'US') return new WP_Error('shipping_country', 'This first shipping release supports US destinations only. International customs will be added separately.');
  return true;
}
function rumble_shipping_parcel(array $input, bool $allow_soft_pack = false) {
  $weight = $input['weight'] ?? '';
  if (($weight === '' || $weight === null) && (array_key_exists('pounds', $input) || array_key_exists('ounces', $input))) {
    $pounds = $input['pounds'] ?? 0;
    $ounces = $input['ounces'] ?? 0;
    if (!is_scalar($pounds) || !is_numeric($pounds) || !is_finite((float) $pounds) || (float) $pounds < 0 || floor((float) $pounds) !== (float) $pounds) return new WP_Error('shipping_parcel', 'Enter pounds as a whole number.');
    if (!is_scalar($ounces) || !is_numeric($ounces) || !is_finite((float) $ounces) || (float) $ounces < 0 || (float) $ounces >= 16) return new WP_Error('shipping_parcel', 'Enter ounces from 0 through 15.99.');
    $weight = ((float) $pounds * 16) + (float) $ounces;
  }
  if (!is_scalar($weight) || !is_numeric($weight) || !is_finite((float) $weight) || (float) $weight <= 0) return new WP_Error('shipping_parcel', 'Enter a packed weight greater than zero.');
  $parcel = ['weight' => (float) $weight];
  $provided = 0;
  foreach (['length', 'width', 'height'] as $field) if (trim((string) ($input[$field] ?? '')) !== '') $provided++;
  if ($allow_soft_pack && $provided === 0) return $parcel;
  if ($provided !== 3) return new WP_Error('shipping_parcel', 'Enter all three dimensions, or leave all three blank for a shipping bag.');
  foreach (['length', 'width', 'height'] as $field) {
    $raw = $input[$field];
    if (!is_scalar($raw) || !is_numeric($raw) || !is_finite((float) $raw) || (float) $raw <= 0) return new WP_Error('shipping_parcel', 'Enter positive dimensions in inches.');
    $parcel[$field] = (float) $raw;
  }
  return $parcel;
}
function rumble_shipping_rates(array $rates): array {
  $rates = array_filter($rates, static function($rate) {
    return is_array($rate) && !empty($rate['id']) && !empty($rate['carrier']) && !empty($rate['service']) && ($rate['currency'] ?? '') === 'USD' && isset($rate['rate']) && is_numeric($rate['rate']) && is_finite((float) $rate['rate']) && (float) $rate['rate'] >= 0;
  });
  usort($rates, static function($a, $b) { return ((float) $a['rate'] <=> (float) $b['rate']) ?: strcmp((string) $a['id'], (string) $b['id']); });
  return array_values($rates);
}
function rumble_shipping_carrier_label(string $carrier): string {
  $carrier = sanitize_text_field($carrier);
  if (preg_match('/^UPS(?:\s*AD|DAP|Default|Wallet)?$/i', $carrier)) return 'UPS';
  if (preg_match('/^FedExDefault$/i', $carrier)) return 'FedEx';
  return $carrier;
}
function rumble_shipping_order_address($order): array {
  $shipping = $order->get_shipping_address_1() !== '';
  $address = $shipping ? $order->get_address('shipping') : $order->get_address('billing');
  return rumble_shipping_address([
    'name' => trim(($address['first_name'] ?? '') . ' ' . ($address['last_name'] ?? '')),
    'company' => $address['company'] ?? '', 'street1' => $address['address_1'] ?? '', 'street2' => $address['address_2'] ?? '',
    'city' => $address['city'] ?? '', 'state' => $address['state'] ?? '', 'zip' => $address['postcode'] ?? '', 'country' => $address['country'] ?? 'US',
    'email' => $order->get_billing_email(), 'phone' => $order->get_billing_phone(),
  ]);
}
function rumble_shipping_notice(string $message, bool $error = false): void {
  set_transient('rumble_shipping_notice_' . get_current_user_id(), ['message' => $message, 'error' => $error], 120);
}
function rumble_shipping_print_notice(): void {
  $key = 'rumble_shipping_notice_' . get_current_user_id();
  $notice = get_transient($key);
  if (!$notice) return;
  delete_transient($key);
  echo '<div class="notice ' . (!empty($notice['error']) ? 'notice-error' : 'notice-success') . '"><p>' . esc_html($notice['message']) . '</p></div>';
}
function rumble_shipping_check_access(bool $admin = false): void {
  if ($admin ? !current_user_can('manage_options') : !rumble_shipping_can_access()) wp_die('You do not have permission to access shipping.', '', ['response' => 403]);
  check_admin_referer('rumble_shipping');
}
function rumble_shipping_save_settings(): void {
  rumble_shipping_check_access(true);
  $settings = rumble_shipping_settings();
  $input = wp_unslash($_POST);
  $settings['mode'] = ($input['mode'] ?? '') === 'test' ? 'test' : 'production';
  foreach (['test', 'production'] as $mode) {
    $value = trim((string) ($input[$mode . '_key'] ?? ''));
    if (!empty($input['clear_' . $mode . '_key'])) $settings[$mode . '_key'] = '';
    elseif ($value !== '') {
      $encrypted = rumble_shipping_secret($value);
      if ($encrypted === '') {
        rumble_shipping_notice('The API key could not be encrypted. Settings were not saved.', true);
        wp_safe_redirect(admin_url('admin.php?page=rumble#rumble-easypost')); exit;
      }
      $settings[$mode . '_key'] = $encrypted;
    }
  }
  update_option(RUMBLE_SHIPPING_OPTION, $settings, false);
  // A previously successful check must not describe a replaced key as verified.
  delete_option('rumble_shipping_connection');
  rumble_shipping_notice('EasyPost settings saved. ' . (rumble_shipping_is_native() ? 'EasyPost is the active Rumble shipping workflow.' : 'ShipStation remains enabled.'));
  wp_safe_redirect(admin_url('admin.php?page=rumble#rumble-easypost')); exit;
}
function rumble_shipping_test_connection(): void {
  rumble_shipping_check_access(true);
  $mode = rumble_shipping_settings()['mode'];
  $result = rumble_shipping_api('/carrier_accounts', $mode);
  $message = is_wp_error($result) ? $result->get_error_message() : 'EasyPost accepted the saved API key. Use Get Rates to verify its mode and carrier availability. No postage was purchased.';
  if (!is_wp_error($result)) update_option('rumble_shipping_connection', ['at' => time(), 'mode' => $mode], false);
  rumble_shipping_notice($message, is_wp_error($result));
  wp_safe_redirect(admin_url('admin.php?page=rumble#rumble-easypost')); exit;
}
function rumble_shipping_handle_quote(): void {
  rumble_shipping_check_access();
  $input = wp_unslash($_POST);
  $settings = rumble_shipping_settings();
  $from = rumble_shipping_address($settings['from']);
  $to = rumble_shipping_address(is_array($input['to'] ?? null) ? $input['to'] : []);
  $parcel = rumble_shipping_parcel(is_array($input['parcel'] ?? null) ? $input['parcel'] : []);
  $order_id = absint($input['order_id'] ?? 0);
  $error = null;
  $order = $order_id ? wc_get_order($order_id) : false;
  if ($order_id && (!$order instanceof WC_Order || $order->get_type() !== 'shop_order')) $error = new WP_Error('shipping_order', 'The linked customer order could not be found.');
  // Save a short-lived form snapshot so API/validation failures do not lose typed data.
  $form = ['to' => $to, 'parcel' => is_wp_error($parcel) ? [] : $parcel, 'order_id' => $order_id, 'reference' => sanitize_text_field((string) ($input['reference'] ?? ''))];
  set_transient('rumble_shipping_form_' . get_current_user_id(), $form, 1800);
  foreach ([$error, rumble_shipping_validate_address($from), rumble_shipping_validate_address($to), $parcel] as $check) if (is_wp_error($check)) { $error = $check; break; }
  if ($error) {
    rumble_shipping_notice($error->get_error_message(), true);
    wp_safe_redirect(rumble_shipping_url()); exit;
  }
  $lock = 'rumble_shipping_quote_lock_' . get_current_user_id();
  $locked_at = (int) get_option($lock, 0);
  if ($locked_at && $locked_at < time() - 120) delete_option($lock);
  if (!add_option($lock, time(), '', false)) {
    rumble_shipping_notice('A rate request is already running. Wait for it to finish.', true);
    wp_safe_redirect(rumble_shipping_url()); exit;
  }
  try {
    $result = rumble_shipping_api('/shipments', $settings['mode'], ['shipment' => [
      'from_address' => $from, 'to_address' => $to, 'parcel' => $parcel,
      'reference' => 'rumble-' . wp_generate_uuid4(), 'options' => ['label_format' => 'PDF', 'label_size' => '4x6'],
    ]], 'POST');
    if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
    if (($result['mode'] ?? '') !== $settings['mode']) throw new RuntimeException('The API key belongs to a different mode. Save it in the matching Test or Production field.');
    if (empty($result['id']) || !str_starts_with((string) $result['id'], 'shp_')) throw new RuntimeException('EasyPost did not return a valid shipment.');
    $rates = rumble_shipping_rates((array) ($result['rates'] ?? []));
    $id = wp_insert_post(['post_type' => RUMBLE_SHIPPING_POST_TYPE, 'post_status' => 'private', 'post_title' => ($order_id ? 'Order #' . $order_id : 'Manual shipment') . ' — ' . $to['name'], 'post_author' => get_current_user_id()], true);
    if (is_wp_error($id)) throw new RuntimeException('The quote could not be saved. No postage was purchased.');
    $record = array_merge($form, ['from' => $from, 'mode' => $settings['mode'], 'easypost_id' => $result['id'], 'rates' => $rates, 'selected_rate' => $rates[0]['id'] ?? '', 'quoted_at' => time(), 'status' => 'quoted', 'created_by' => get_current_user_id(), 'carrier_messages' => []]);
    foreach ((array) ($result['messages'] ?? []) as $message) {
      if (is_array($message)) $record['carrier_messages'][] = sanitize_text_field(($message['carrier'] ?? 'Carrier') . ': ' . ($message['message'] ?? 'Rate unavailable'));
    }
    update_post_meta($id, '_rumble_shipment', $record);
    delete_transient('rumble_shipping_form_' . get_current_user_id());
    rumble_shipping_notice($rates ? 'Rates received. The cheapest returned USD service is selected; choose another service below if needed. No postage was purchased.' : 'No rates were returned. Check carrier messages and your EasyPost carrier setup.', !$rates);
    $redirect = rumble_shipping_url(['shipment_id' => $id]);
  } catch (Throwable $e) {
    rumble_shipping_notice($e->getMessage(), true);
    $redirect = rumble_shipping_url();
  } finally { delete_option($lock); }
  wp_safe_redirect($redirect); exit;
}
function rumble_shipping_select_rate(): void {
  rumble_shipping_check_access();
  $id = absint($_POST['shipment_id'] ?? 0);
  if (get_post_type($id) !== RUMBLE_SHIPPING_POST_TYPE) wp_die('Shipment not found.', '', ['response' => 404]);
  $record = get_post_meta($id, '_rumble_shipment', true);
  $selected = sanitize_text_field(wp_unslash($_POST['rate_id'] ?? ''));
  if (!is_array($record) || !in_array($selected, array_column($record['rates'] ?? [], 'id'), true)) wp_die('Select a rate from this shipment.', '', ['response' => 400]);
  $record['selected_rate'] = $selected;
  update_post_meta($id, '_rumble_shipment', $record);
  rumble_shipping_notice('Shipping service selected. No postage was purchased.');
  wp_safe_redirect(rumble_shipping_url(['shipment_id' => $id])); exit;
}

function rumble_shipping_purchase(): void {
  rumble_shipping_check_access();
  $id = absint($_POST['shipment_id'] ?? 0);
  if (get_post_type($id) !== RUMBLE_SHIPPING_POST_TYPE) wp_die('Shipment not found.', '', ['response' => 404]);
  $lock = 'rumble_shipping_purchase_lock_' . $id;
  $locked_at = (int) get_option($lock, 0);
  if ($locked_at && $locked_at < time() - 180) delete_option($lock);
  if (!add_option($lock, time(), '', false)) {
    rumble_shipping_notice('A purchase or reconciliation is already running for this shipment.', true);
    wp_safe_redirect(rumble_shipping_url(['shipment_id' => $id])); exit;
  }
  try {
    $record = get_post_meta($id, '_rumble_shipment', true);
    if (!is_array($record)) throw new RuntimeException('Shipment not found.');
    if (($record['status'] ?? '') === 'purchased') throw new RuntimeException('Postage was already purchased. Use the saved carrier label.');
    $billing = rumble_shipping_billing_ready((string) $record['mode']);
    if (is_wp_error($billing)) throw new RuntimeException($billing->get_error_message());
    $rate = rumble_shipping_selected_rate($record);
    if (!$rate) throw new RuntimeException('Select and save a shipping service first.');
    if (time() - (int) ($record['quoted_at'] ?? 0) > DAY_IN_SECONDS) throw new RuntimeException('This quote is more than 24 hours old. Create a new quote before buying postage.');
    $shipment_id = sanitize_text_field((string) ($record['easypost_id'] ?? ''));
    $existing = rumble_shipping_api('/shipments/' . $shipment_id, $record['mode']);
    if (is_wp_error($existing)) throw new RuntimeException($existing->get_error_message());
    if (!empty($existing['postage_label'])) {
      $saved = rumble_shipping_apply_purchase($id, $record, $existing);
      if (is_wp_error($saved)) throw new RuntimeException($saved->get_error_message());
      rumble_shipping_notice('The existing EasyPost purchase was recovered. No second purchase was made.');
    } else {
      $available = array_column(rumble_shipping_rates((array) ($existing['rates'] ?? [])), null, 'id');
      if (!isset($available[$rate['id']])) throw new RuntimeException('The selected rate is no longer available. Create a new quote.');
      $result = rumble_shipping_api('/shipments/' . $shipment_id . '/buy', $record['mode'], ['rate' => ['id' => $rate['id']]], 'POST');
      if (is_wp_error($result)) {
        // A timeout can happen after EasyPost charged the account. Retrieve before reporting failure.
        $result = rumble_shipping_api('/shipments/' . $shipment_id, $record['mode']);
        if (is_wp_error($result) || empty($result['postage_label'])) throw new RuntimeException('EasyPost did not confirm the purchase. No retry was attempted. Use Refresh Purchase before trying again.');
      }
      $saved = rumble_shipping_apply_purchase($id, $record, $result);
      if (is_wp_error($saved)) throw new RuntimeException($saved->get_error_message());
      rumble_shipping_notice(($record['mode'] === 'test' ? 'Test postage created.' : 'Postage purchased.') . ' The carrier label and tracking number were saved.');
    }
  } catch (Throwable $e) { rumble_shipping_notice($e->getMessage(), true); }
  finally { delete_option($lock); }
  wp_safe_redirect(rumble_shipping_url(['shipment_id' => $id])); exit;
}

function rumble_shipping_refresh_purchase(): void {
  rumble_shipping_check_access();
  $id = absint($_POST['shipment_id'] ?? 0);
  $record = get_post_meta($id, '_rumble_shipment', true);
  if (get_post_type($id) !== RUMBLE_SHIPPING_POST_TYPE || !is_array($record)) wp_die('Shipment not found.', '', ['response' => 404]);
  $result = rumble_shipping_api('/shipments/' . sanitize_text_field((string) ($record['easypost_id'] ?? '')), $record['mode']);
  if (is_wp_error($result) || empty($result['postage_label'])) rumble_shipping_notice(is_wp_error($result) ? $result->get_error_message() : 'EasyPost has not issued postage for this shipment.', true);
  else {
    $saved = rumble_shipping_apply_purchase($id, $record, $result);
    rumble_shipping_notice(is_wp_error($saved) ? $saved->get_error_message() : 'Purchase, tracking, refund status, and label were refreshed.', is_wp_error($saved));
  }
  wp_safe_redirect(rumble_shipping_url(['shipment_id' => $id])); exit;
}

function rumble_shipping_refund(): void {
  rumble_shipping_check_access();
  $id = absint($_POST['shipment_id'] ?? 0);
  $record = get_post_meta($id, '_rumble_shipment', true);
  if (get_post_type($id) !== RUMBLE_SHIPPING_POST_TYPE || !is_array($record) || ($record['status'] ?? '') !== 'purchased') wp_die('Purchased shipment not found.', '', ['response' => 404]);
  if (!empty($record['refund_status']) && $record['refund_status'] !== 'rejected') {
    rumble_shipping_notice('A refund has already been requested for this shipment.', true);
  } else {
    $shipment_id = sanitize_text_field((string) $record['easypost_id']);
    $result = rumble_shipping_api('/shipments/' . $shipment_id . '/refund', $record['mode'], [], 'POST');
    if (is_wp_error($result)) rumble_shipping_notice($result->get_error_message(), true);
    else {
      $record['refund_status'] = sanitize_text_field((string) ($result['refund_status'] ?? 'submitted'));
      $record['refund_requested_at'] = time();
      update_post_meta($id, '_rumble_shipment', $record);
      rumble_shipping_sync_popup_status($record);
      rumble_shipping_notice('Refund requested. Carrier status: ' . $record['refund_status'] . '.');
    }
  }
  wp_safe_redirect(rumble_shipping_url(['shipment_id' => $id])); exit;
}

add_action('init', static function() {
  register_post_type(RUMBLE_SHIPPING_POST_TYPE, ['label' => 'Rumble Shipments', 'public' => false, 'show_ui' => false, 'show_in_rest' => false, 'supports' => ['title'], 'map_meta_cap' => true]);
});
add_action('admin_menu', static function() {
  if (rumble_shipping_is_native() && rumble_shipping_can_access()) add_submenu_page('rumble', 'Rumble Shipping', 'Shipping', 'read', 'rumble-shipping', 'rumble_shipping_render_page');
});
add_action('woocommerce_admin_order_data_after_order_details', static function($order) {
  if (!$order instanceof WC_Order || !$order->has_status('ready-ship') || !rumble_shipping_is_native()) return;
  echo '<div style="clear:both;margin-top:12px;"><a class="button button-primary" href="' . esc_url(rumble_shipping_order_url($order)) . '">Open EasyPost Shipping</a></div>';
}, 20);
add_action('admin_enqueue_scripts', static function($hook) {
  if ($hook !== 'toplevel_page_rumble' && strpos($hook, '_page_rumble-shipping') === false) return;
  rumble_enqueue_busy_assets();
  wp_enqueue_style('rumble-admin', RUMBLE_URL . 'assets/admin.css', [], filemtime(RUMBLE_PATH . 'assets/admin.css'));
  wp_enqueue_style('rumble-shipping', RUMBLE_URL . 'assets/shipping.css', ['rumble-admin'], filemtime(RUMBLE_PATH . 'assets/shipping.css'));
  wp_enqueue_script('rumble-shipping', RUMBLE_URL . 'assets/shipping.js', ['rumble-busy'], filemtime(RUMBLE_PATH . 'assets/shipping.js'), true);
});
add_action('admin_post_rumble_shipping_settings', 'rumble_shipping_save_settings');
add_action('admin_post_rumble_shipping_test', 'rumble_shipping_test_connection');
add_action('admin_post_rumble_shipping_quote', 'rumble_shipping_handle_quote');
add_action('admin_post_rumble_shipping_select', 'rumble_shipping_select_rate');
add_action('admin_post_rumble_shipping_purchase', 'rumble_shipping_purchase');
add_action('admin_post_rumble_shipping_refresh', 'rumble_shipping_refresh_purchase');
add_action('admin_post_rumble_shipping_refund', 'rumble_shipping_refund');
add_action('admin_post_rumble_shipping_sample_pdf', 'rumble_shipping_sample_pdf');
add_action('admin_post_rumble_shipping_label_pdf', 'rumble_shipping_label_pdf');
add_action('wp_ajax_rumble_shipping_modal_rates', 'rumble_shipping_modal_rates');
add_action('wp_ajax_rumble_shipping_modal_buy', 'rumble_shipping_modal_buy');
add_action('wp_ajax_rumble_shipping_package_items', 'rumble_shipping_package_items');

function rumble_shipping_modal_check(): void {
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message' => 'Unauthorized.'], 403);
  if (!rumble_shipping_is_native()) wp_send_json_error(['message' => 'EasyPost is not the selected shipping software.'], 409);
}

function rumble_shipping_package_items(): void {
  rumble_shipping_modal_check();
  $order = wc_get_order(absint($_POST['order_id'] ?? 0));
  if (!$order instanceof WC_Order) wp_send_json_error(['message' => 'Order not found.'], 404);
  wp_send_json_success(['items' => rumble_shipping_order_package_summary($order)]);
}

function rumble_shipping_modal_rates(): void {
  rumble_shipping_modal_check();
  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  $settings = rumble_shipping_settings();
  $from = rumble_shipping_address($settings['from']);
  if ($order_id) {
    if (!rumble_shipping_order_can_partial_ship($order)) wp_send_json_error(['message' => 'This order is not eligible for shipping. Confirm that its fulfillment method is Ship and that it is not completed or cancelled.'], 400);
    $to = rumble_shipping_order_address($order);
  } else {
    $to = rumble_shipping_address(is_array($_POST['to'] ?? null) ? wp_unslash($_POST['to']) : []);
  }
  $package_items = [];
  if ($order_id) {
    $package_items = rumble_shipping_validate_package_items($order, is_array($_POST['package_items'] ?? null) ? wp_unslash($_POST['package_items']) : []);
    if (is_wp_error($package_items)) wp_send_json_error(['message' => $package_items->get_error_message()], 400);
  }
  $parcel = rumble_shipping_parcel(is_array($_POST['parcel'] ?? null) ? wp_unslash($_POST['parcel']) : [], true);
  foreach ([rumble_shipping_validate_address($from), rumble_shipping_validate_address($to), $parcel] as $check) if (is_wp_error($check)) wp_send_json_error(['message' => $check->get_error_message()], 400);
  $result = rumble_shipping_api('/shipments', $settings['mode'], ['shipment' => ['from_address' => $from, 'to_address' => $to, 'parcel' => $parcel, 'reference' => 'rumble-order-' . $order_id . '-' . wp_generate_uuid4(), 'options' => ['label_format' => 'PDF', 'label_size' => '4x6']]], 'POST');
  if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message()], 502);
  $rates = rumble_shipping_rates((array) ($result['rates'] ?? []));
  if (!$rates) wp_send_json_error(['message' => 'EasyPost returned no rates for this package.'], 400);
  $reference = sanitize_text_field((string) wp_unslash($_POST['reference'] ?? ''));
  $id = wp_insert_post(['post_type' => RUMBLE_SHIPPING_POST_TYPE, 'post_status' => 'private', 'post_title' => ($order_id ? 'Order #' . $order_id : 'Manual shipment') . ' — ' . $to['name'], 'post_author' => get_current_user_id()], true);
  if (is_wp_error($id)) wp_send_json_error(['message' => 'The quote could not be saved.'], 500);
  $carrier_messages = [];
  foreach ((array) ($result['messages'] ?? []) as $carrier_message) {
    if (!is_array($carrier_message)) continue;
    $message = $carrier_message['message'] ?? 'Rate unavailable';
    if (is_array($message)) $message = wp_json_encode($message);
    $carrier_messages[] = sanitize_text_field(($carrier_message['carrier'] ?? 'Carrier') . ': ' . $message);
  }
  update_post_meta($id, '_rumble_shipment', ['to' => $to, 'from' => $from, 'parcel' => $parcel, 'package_items' => $package_items, 'order_id' => $order_id, 'reference' => $reference ?: ($order_id ? 'Order #' . $order->get_order_number() : 'Manual shipment'), 'mode' => $settings['mode'], 'easypost_id' => $result['id'], 'rates' => $rates, 'selected_rate' => $rates[0]['id'], 'quoted_at' => time(), 'status' => 'quoted', 'created_by' => get_current_user_id(), 'carrier_messages' => $carrier_messages]);
  wp_send_json_success(['shipment_id' => $id, 'mode' => $settings['mode'], 'rates' => array_map(static fn($rate) => ['id' => $rate['id'], 'carrier' => $rate['carrier'], 'carrier_label' => rumble_shipping_carrier_label((string) $rate['carrier']), 'service' => $rate['service'], 'rate' => $rate['rate'], 'delivery_days' => $rate['delivery_days'] ?? null], $rates)]);
}

function rumble_shipping_modal_buy(): void {
  rumble_shipping_modal_check();
  $id = absint($_POST['shipment_id'] ?? 0);
  $lock = 'rumble_shipping_purchase_lock_' . $id;
  $locked_at = (int) get_option($lock, 0);
  if ($locked_at && $locked_at < time() - 180) delete_option($lock);
  if (!add_option($lock, time(), '', false)) wp_send_json_error(['message' => 'This label purchase is already running.'], 409);
  register_shutdown_function(static function() use ($lock) { delete_option($lock); });
  $record = get_post_meta($id, '_rumble_shipment', true);
  if (get_post_type($id) !== RUMBLE_SHIPPING_POST_TYPE || !is_array($record)) wp_send_json_error(['message' => 'Shipping quote not found.'], 404);
  $rate_id = sanitize_text_field(wp_unslash($_POST['rate_id'] ?? ''));
  if (!in_array($rate_id, array_column($record['rates'], 'id'), true)) wp_send_json_error(['message' => 'Select a valid rate.'], 400);
  $record['selected_rate'] = $rate_id;
  update_post_meta($id, '_rumble_shipment', $record);
  $billing = rumble_shipping_billing_ready((string) $record['mode']);
  if (is_wp_error($billing)) wp_send_json_error(['message' => $billing->get_error_message()], 402);
  $shipment_id = sanitize_text_field((string) $record['easypost_id']);
  $result = rumble_shipping_api('/shipments/' . $shipment_id, $record['mode']);
  if (!is_wp_error($result) && empty($result['postage_label'])) $result = rumble_shipping_api('/shipments/' . $shipment_id . '/buy', $record['mode'], ['rate' => ['id' => $rate_id]], 'POST');
  if (is_wp_error($result)) {
    $purchase_error = $result;
    $result = rumble_shipping_api('/shipments/' . $shipment_id, $record['mode']);
    if (is_wp_error($result) || empty($result['postage_label'])) wp_send_json_error(['message' => $purchase_error->get_error_message()], 502);
  }
  $saved = rumble_shipping_apply_purchase($id, $record, $result);
  if (is_wp_error($saved)) wp_send_json_error(['message' => $saved->get_error_message()], 500);
  wp_send_json_success(['label_url' => rumble_shipping_label_url($id), 'tracking_code' => $saved['tracking_code'] ?? '', 'mode' => $saved['mode']]);
}

/** Layout preview only. No provider request, tracking number, or valid postage. */
function rumble_shipping_sample_pdf_bytes(array $record): string {
  if (!rumble_workorders_load_pdf()) throw new RuntimeException('The PDF library is unavailable.');
  $pdf = new TCPDF('P', 'mm', [101.6, 152.4], true, 'UTF-8', false);
  $pdf->setPrintHeader(false);
  $pdf->setPrintFooter(false);
  $pdf->SetMargins(5, 5, 5);
  $pdf->SetAutoPageBreak(false);
  $pdf->SetTitle('Rumble sample shipping label - NOT VALID FOR SHIPPING');
  $pdf->AddPage();
  $text = static function(float $y, float $height, string $value, int $size = 10, string $style = '', string $align = 'L') use ($pdf): void {
    $pdf->SetFont('helvetica', $style, $size);
    $pdf->MultiCell(91.6, $height, $value, 0, $align, false, 1, 5, $y, true, 0, false, true, $height, 'T', true);
  };
  $address = static function(array $a): string {
    return implode("\n", array_filter([
      $a['name'] ?? '', $a['company'] ?? '', $a['street1'] ?? '', $a['street2'] ?? '',
      trim(($a['city'] ?? '') . ', ' . ($a['state'] ?? '') . ' ' . ($a['zip'] ?? '')), $a['country'] ?? 'US',
    ], static fn($v) => $v !== ''));
  };
  $rate = null;
  foreach (($record['rates'] ?? []) as $candidate) {
    if (($candidate['id'] ?? '') === ($record['selected_rate'] ?? '')) { $rate = $candidate; break; }
  }
  $text(5, 9, 'SAMPLE - NO POSTAGE', 16, 'B', 'C');
  $text(15, 8, 'NOT VALID FOR SHIPPING', 12, 'B', 'C');
  $pdf->Line(5, 25, 96.6, 25);
  $text(28, 6, 'FROM', 8, 'B');
  $text(34, 30, $address($record['from'] ?? []), 9);
  $pdf->Line(5, 66, 96.6, 66);
  $text(69, 6, 'SHIP TO', 10, 'B');
  $text(76, 35, $address($record['to'] ?? []), 12, 'B');
  $pdf->Line(5, 113, 96.6, 113);
  $service = $rate ? rumble_shipping_carrier_label((string) $rate['carrier']) . ' / ' . $rate['service'] . ' - $' . number_format((float) $rate['rate'], 2) . ' USD' : 'No service selected';
  $text(116, 11, $service, 10, 'B');
  $p = $record['parcel'] ?? [];
  $text(128, 6, ($p['weight'] ?? '?') . ' oz | ' . ($p['length'] ?? '?') . ' x ' . ($p['width'] ?? '?') . ' x ' . ($p['height'] ?? '?') . ' in', 9);
  $text(135, 6, (string) ($record['reference'] ?? 'Sample shipment'), 8);
  $text(142, 6, 'Layout preview only. Carrier label design will differ.', 8, '', 'C');
  return $pdf->Output('rumble-sample-label.pdf', 'S');
}

function rumble_shipping_sample_pdf(): void {
  rumble_shipping_check_access();
  $id = absint($_GET['shipment_id'] ?? 0);
  if (get_post_type($id) !== RUMBLE_SHIPPING_POST_TYPE) wp_die('Shipment not found.', '', ['response' => 404]);
  $record = get_post_meta($id, '_rumble_shipment', true);
  if (!is_array($record)) wp_die('Shipment not found.', '', ['response' => 404]);
  try { $bytes = rumble_shipping_sample_pdf_bytes($record); }
  catch (Throwable $e) { wp_die('The sample PDF could not be generated. Please try again.', '', ['response' => 500]); }
  nocache_headers();
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="rumble-sample-label-' . $id . '.pdf"');
  header('X-Content-Type-Options: nosniff');
  echo $bytes;
  exit;
}

function rumble_shipping_label_pdf(): void {
  rumble_shipping_check_access();
  $id = absint($_GET['shipment_id'] ?? 0);
  $record = get_post_meta($id, '_rumble_shipment', true);
  if (get_post_type($id) !== RUMBLE_SHIPPING_POST_TYPE || !is_array($record) || ($record['status'] ?? '') !== 'purchased') wp_die('Purchased label not found.', '', ['response' => 404]);
  $bytes = rumble_shipping_secret((string) ($record['label_pdf'] ?? ''), true);
  if (!str_starts_with($bytes, '%PDF-')) wp_die('The saved PDF is unavailable. Return to the shipment and use Refresh Purchase.', '', ['response' => 404]);
  // Some carrier services (notably UPS) return a native 4x7 PDF even when
  // EasyPost was requested to use 4x6. Fit the complete saved label to the
  // shop's 4x6 stock at reprint time; never crop the barcode or footer.
  $bytes = rumble_shipping_fit_label_pdf_4x6($bytes);
  nocache_headers();
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="shipping-label-' . $id . '.pdf"');
  header('Content-Length: ' . strlen($bytes));
  header('X-Content-Type-Options: nosniff');
  echo $bytes;
  exit;
}

function rumble_shipping_fit_label_pdf_4x6(string $bytes): string {
  $input = wp_tempnam('rumble-label-input.pdf');
  $output = wp_tempnam('rumble-label-output.pdf');
  if (!$input || !$output || file_put_contents($input, $bytes) === false) {
    if ($input) @unlink($input);
    if ($output) @unlink($output);
    return $bytes;
  }

  $command = 'gs -q -dBATCH -dNOPAUSE -sDEVICE=pdfwrite'
    . ' -dFIXEDMEDIA -dPDFFitPage -dDEVICEWIDTHPOINTS=288 -dDEVICEHEIGHTPOINTS=432'
    . ' -sOutputFile=' . escapeshellarg($output) . ' ' . escapeshellarg($input);
  $exit_code = 1;
  @exec($command, $unused, $exit_code);
  $fitted = ($exit_code === 0 && is_readable($output)) ? file_get_contents($output) : false;
  @unlink($input);
  @unlink($output);
  return is_string($fitted) && str_starts_with($fitted, '%PDF-') ? $fitted : $bytes;
}

function rumble_shipping_form_start(string $action): void {
  echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-rumble-shipping-form>';
  wp_nonce_field('rumble_shipping');
  echo '<input type="hidden" name="action" value="' . esc_attr('rumble_shipping_' . $action) . '">';
}
function rumble_shipping_address_fields(string $prefix, array $values): void {
  $fields = ['name' => 'Name', 'company' => 'Company', 'street1' => 'Street address', 'street2' => 'Apartment / suite', 'city' => 'City', 'state' => 'State', 'zip' => 'ZIP code', 'phone' => 'Phone', 'email' => 'Email (optional)'];
  echo '<div class="rumble-grid">';
  foreach ($fields as $key => $label) {
    $required = in_array($key, ['name', 'street1', 'city', 'state', 'zip'], true);
    echo '<label>' . esc_html($label) . '<input type="' . ($key === 'email' ? 'email' : 'text') . '" name="' . esc_attr($prefix . '[' . $key . ']') . '" value="' . esc_attr($values[$key] ?? '') . '"' . ($required ? ' required' : '') . '></label>';
  }
  echo '<input type="hidden" name="' . esc_attr($prefix . '[country]') . '" value="US"></div>';
}
function rumble_shipping_render_settings(): void {
  if (!current_user_can('manage_options')) return;
  $settings = rumble_shipping_settings();
  rumble_shipping_print_notice();
  echo '<section id="rumble-easypost" class="rumble-integration-card rumble-integration-card--easypost"><div class="rumble-integration-card__header"><div><p class="rumble-integration-kicker">Shipping software</p><h2>EasyPost</h2></div></div><div class="rumble-wrap rumble-shipping-wrap">';
  echo '<p>' . (rumble_shipping_is_native() ? '<strong>EasyPost is active for live testing.</strong> ShipStation exports and shipment updates are blocked.' : 'ShipStation remains enabled while EasyPost is introduced.') . ' EasyPost can quote rates, purchase postage, save carrier labels and tracking, and request refunds. Direct printer delivery and customer notifications are not enabled yet.</p>';
  rumble_shipping_form_start('settings');
  echo '<div class="rumble-grid"><label>Quote mode<select name="mode"><option value="production"' . selected($settings['mode'], 'production', false) . '>Production — actual rates</option><option value="test"' . selected($settings['mode'], 'test', false) . '>Test — simulated rates</option></select></label>';
  foreach (['production' => 'Production', 'test' => 'Test'] as $mode => $label) {
    $saved = $settings[$mode . '_key'] !== '';
    echo '<label>' . esc_html($label) . ' API key<input type="password" autocomplete="new-password" name="' . esc_attr($mode . '_key') . '" value="" placeholder="' . ($saved ? 'Saved — leave blank to keep' : 'Not configured') . '"></label>';
  }
  echo '</div><p>Keys are encrypted on the server and never displayed after saving. Changing WordPress authentication salts requires entering the keys again.</p>';
  foreach (['production', 'test'] as $mode) echo '<label class="rumble-shipping-check"><input type="checkbox" name="clear_' . esc_attr($mode) . '_key" value="1"> Remove saved ' . esc_html($mode) . ' key</label>';
  echo '<h2>Ship-from address</h2><p><strong>' . esc_html(implode(' · ', rumble_store_address_lines())) . '</strong></p><p>EasyPost uses the WooCommerce store address. <a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=general')) . '">Edit it in WooCommerce settings</a>.</p>';
  echo '<p><button type="submit" class="button button-primary">Save EasyPost Settings</button></p></form>';
  rumble_shipping_form_start('test');
  echo '<p><button type="submit" class="button">Test Saved Connection</button> <a class="button" href="' . esc_url(rumble_shipping_url()) . '">Open Shipping</a></p></form></div></section>';
}
function rumble_shipping_render_page(): void {
  if (!rumble_shipping_can_access()) wp_die('You do not have permission to access shipping.', '', ['response' => 403]);
  echo '<div class="wrap"><h1>Rumble Shipping</h1>';
  rumble_shipping_print_notice();
  echo '<div class="rumble-wrap rumble-shipping-wrap"><p><strong>' . (rumble_shipping_is_native() ? 'EasyPost live testing is active. ShipStation is disabled.' : 'ShipStation is still enabled.') . '</strong> Buying an EasyPost label does not change the order status, notify the customer, or print automatically.</p>';
  if (current_user_can('manage_options')) echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=rumble#rumble-easypost')) . '">EasyPost Settings</a></p>';
  $shipment_id = absint($_GET['shipment_id'] ?? 0);
  if ($shipment_id && get_post_type($shipment_id) === RUMBLE_SHIPPING_POST_TYPE) {
    $record = get_post_meta($shipment_id, '_rumble_shipment', true);
    if (is_array($record)) rumble_shipping_render_quote($shipment_id, $record);
  }
  $order_id = absint($_GET['order_id'] ?? 0);
  $draft = get_transient('rumble_shipping_form_' . get_current_user_id());
  $draft = is_array($draft) ? $draft : ['to' => [], 'parcel' => [], 'reference' => '', 'order_id' => 0];
  $order = $order_id ? wc_get_order($order_id) : false;
  if ($order instanceof WC_Order && $order->get_type() === 'shop_order') { $draft['to'] = rumble_shipping_order_address($order); $draft['order_id'] = $order_id; }
  elseif ($order_id) echo '<p role="alert">That customer order was not found.</p>';
  echo '<h2>Load an order or create a manual shipment</h2><form method="get" data-rumble-shipping-form><input type="hidden" name="page" value="rumble-shipping"><div class="rumble-grid"><label>Order ID<input type="number" name="order_id" min="1" step="1" placeholder="Optional" value="' . esc_attr($order_id ?: '') . '"></label></div><p><button class="button" type="submit">Load Order Address</button> <a class="button" href="' . esc_url(rumble_shipping_url(['manual' => 1])) . '">New Manual Shipment</a></p></form>';
  if (!empty($_GET['manual'])) $draft = ['to' => [], 'parcel' => [], 'reference' => '', 'order_id' => 0];
  rumble_shipping_form_start('quote');
  echo '<input type="hidden" name="order_id" value="' . esc_attr((string) $draft['order_id']) . '"><h2>' . ($draft['order_id'] ? 'Order #' . (int) $draft['order_id'] : 'Manual shipment') . '</h2>';
  rumble_shipping_address_fields('to', $draft['to']);
  echo '<div class="rumble-grid"><label>Description / reference<input type="text" name="reference" value="' . esc_attr($draft['reference']) . '"></label>';
  foreach (['length' => 'Length (inches)', 'width' => 'Width (inches)', 'height' => 'Height (inches)', 'weight' => 'Packed weight (ounces)'] as $key => $label) echo '<label>' . esc_html($label) . '<input type="number" min="0.01" step="0.01" required name="parcel[' . esc_attr($key) . ']" value="' . esc_attr($draft['parcel'][$key] ?? '') . '"></label>';
  echo '</div><p>US addresses only. Enter the total packed weight; 1 pound = 16 ounces. Quotes do not reserve prices.</p><p><button class="button button-primary" type="submit">Get Rates</button></p></form>';
  rumble_shipping_render_history();
  echo '</div></div>';
}
function rumble_shipping_render_quote(int $id, array $record): void {
  $purchased = ($record['status'] ?? '') === 'purchased';
  echo '<section class="rumble-item"><h2>Quote #' . $id . ' — ' . esc_html(ucfirst($record['mode'])) . '</h2><p>' . esc_html($record['to']['name'] . ' — ' . $record['to']['street1'] . ', ' . $record['to']['city'] . ', ' . $record['to']['state'] . ' ' . $record['to']['zip']) . '</p><p>' . esc_html($record['reference'] ?: ($record['order_id'] ? 'Order #' . $record['order_id'] : 'Manual shipment')) . '</p>';
  echo '<p>Quoted ' . esc_html(wp_date('M j, Y g:i a', $record['quoted_at'])) . '. ' . ($record['mode'] === 'test' ? 'Simulated rates; not usable for shipping.' : 'Rates may change before purchase.') . '</p>';
  if ($record['rates'] && !$purchased) {
    rumble_shipping_form_start('select');
    echo '<input type="hidden" name="shipment_id" value="' . $id . '"><div class="rumble-grid"><label>Shipping method<select name="rate_id">';
    foreach ($record['rates'] as $i => $rate) {
      $days = isset($rate['delivery_days']) ? ' — ' . (int) $rate['delivery_days'] . ' business days (estimate)' : '';
      $label = rumble_shipping_carrier_label((string) $rate['carrier']) . ' / ' . $rate['service'] . ' — $' . number_format((float) $rate['rate'], 2) . $days . ($i === 0 ? ' — cheapest returned rate' : '');
      echo '<option value="' . esc_attr($rate['id']) . '"' . selected($record['selected_rate'], $rate['id'], false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select></label></div><p><button type="submit" class="button">Save Shipping Method</button></p></form>';
  }
  foreach ($record['carrier_messages'] as $message) echo '<p>' . esc_html($message) . '</p>';
  if ($purchased) {
    echo '<div class="rumble-shipping-purchased"><h3>' . ($record['mode'] === 'test' ? 'Test label created' : 'Postage purchased') . '</h3>';
    echo '<p><strong>' . esc_html(rumble_shipping_carrier_label((string) ($record['purchased_carrier'] ?? '')) . ' / ' . ($record['purchased_service'] ?? '')) . '</strong> — ' . esc_html('$' . number_format((float) ($record['purchased_cost'] ?? 0), 2)) . '</p>';
    echo '<p>Tracking: <strong>' . esc_html((string) ($record['tracking_code'] ?? 'Unavailable')) . '</strong></p>';
    if (!empty($record['refund_status'])) echo '<p>Refund status: <strong>' . esc_html((string) $record['refund_status']) . '</strong></p>';
    $label_url = rumble_shipping_label_url($id);
    echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url($label_url) . '">Open Carrier Label PDF</a></p>';
    rumble_shipping_form_start('refresh');
    echo '<input type="hidden" name="shipment_id" value="' . $id . '"><p><button type="submit" class="button">Refresh Purchase</button></p></form>';
    if (empty($record['refund_status']) || $record['refund_status'] === 'rejected') {
      rumble_shipping_form_start('refund');
      echo '<input type="hidden" name="shipment_id" value="' . $id . '"><p><button type="submit" class="button" data-rumble-refund>Request Refund / Void Label</button></p></form>';
    }
    echo '<p>Reprints always use this saved carrier label and never buy postage again.</p></div>';
  } elseif (!empty($record['rates'])) {
    $rate = rumble_shipping_selected_rate($record);
    if ($rate) {
      rumble_shipping_form_start('purchase');
      echo '<input type="hidden" name="shipment_id" value="' . $id . '"><p><button type="submit" class="button button-primary">' . ($record['mode'] === 'test' ? 'Create Test Label' : 'Buy Postage — $' . esc_html(number_format((float) $rate['rate'], 2))) . '</button></p></form>';
      echo '<p>' . ($record['mode'] === 'test' ? 'Creates simulated test postage without a carrier charge.' : 'This charges the EasyPost account and creates a real shipping label.') . '</p>';
    }
    $sample_url = wp_nonce_url(add_query_arg(['action' => 'rumble_shipping_sample_pdf', 'shipment_id' => $id], admin_url('admin-post.php')), 'rumble_shipping');
    echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url($sample_url) . '">Sample Layout PDF</a></p>';
  }
  echo '</section>';
}
function rumble_shipping_render_history(): void {
  $page = max(1, absint($_GET['history_page'] ?? 1));
  $query = new WP_Query(['post_type' => RUMBLE_SHIPPING_POST_TYPE, 'post_status' => 'private', 'posts_per_page' => 20, 'paged' => $page, 'orderby' => 'ID', 'order' => 'DESC']);
  echo '<h2>Quote history</h2><div class="rumble-shipping-table"><table><thead><tr><th>Quote</th><th>Recipient</th><th>Source</th><th>Mode</th><th>Selected service</th></tr></thead><tbody>';
  foreach ($query->posts as $post) {
    $record = get_post_meta($post->ID, '_rumble_shipment', true);
    if (!is_array($record)) continue;
    $rate_label = 'No rates';
    foreach ($record['rates'] as $rate) if ($rate['id'] === $record['selected_rate']) $rate_label = rumble_shipping_carrier_label((string) $rate['carrier']) . ' / ' . $rate['service'] . ' — $' . number_format((float) $rate['rate'], 2);
    echo '<tr><td><a href="' . esc_url(rumble_shipping_url(['shipment_id' => $post->ID])) . '">#' . (int) $post->ID . '</a></td><td>' . esc_html($record['to']['name']) . '</td><td>' . esc_html($record['order_id'] ? 'Order #' . $record['order_id'] : 'Manual') . '</td><td>' . esc_html($record['mode']) . '</td><td>' . esc_html($rate_label) . '</td></tr>';
  }
  if (!$query->posts) echo '<tr><td colspan="5">No shipping quotes yet.</td></tr>';
  echo '</tbody></table></div>';
  if ($query->max_num_pages > 1) echo '<nav aria-label="Quote history pages">' . wp_kses_post(paginate_links(['base' => rumble_shipping_url(['history_page' => '%#%']), 'format' => '', 'current' => $page, 'total' => $query->max_num_pages])) . '</nav>';
}
