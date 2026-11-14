<?php
if (!defined('ABSPATH')) exit;

const RUMBLE_SS_AUTH_KEY = 'rumble_shipstation_auth_key';

add_action('admin_init', 'rumble_register_shipstation_settings');
add_action('update_option_' . RUMBLE_SS_AUTH_KEY, 'rumble_sync_shipstation_auth_key', 10, 2);
add_filter('option_woocommerce_shipstation_settings', 'rumble_shipstation_filter_settings_option');
add_action('update_option_rumble_admin_settings', 'rumble_shipstation_handle_provider_switch', 10, 2);

function rumble_shipstation_handle_provider_switch($old_value, $new_value): void {
  $was_enabled = !is_array($old_value) || !array_key_exists('shipstation_enabled', $old_value) || !empty($old_value['shipstation_enabled']);
  $is_enabled = is_array($new_value) && !empty($new_value['shipstation_enabled']);
  if (!$was_enabled || $is_enabled || !function_exists('wc_get_orders')) return;
  $orders = wc_get_orders(['type' => 'shop_order', 'status' => 'any', 'limit' => -1, 'meta_key' => Rumble_ShipStation::META_READY, 'meta_value' => '1']);
  foreach ((array) $orders as $order) {
    if (!$order instanceof WC_Order) continue;
    $order->update_meta_data(Rumble_ShipStation::META_READY, '0');
    $order->save();
    $order->add_order_note('ShipStation export queue cleared because Rumble switched to EasyPost.');
  }
  if (function_exists('rumble_log_event')) {
    rumble_log_event('shipping_provider_switch', 'ShipStation disabled; pending export flags were cleared for EasyPost live testing.', ['object_type' => 'shipping', 'details' => ['cleared_orders' => count((array) $orders)]]);
  }
}

function rumble_register_shipstation_settings(){
  register_setting('rumble_integrations', RUMBLE_SS_AUTH_KEY, ['sanitize_callback' => 'sanitize_text_field']);
}

function rumble_sync_shipstation_auth_key($old_value, $value){
  $value = sanitize_text_field((string) $value);
  if ($value === '') return;
  update_option('woocommerce_shipstation_auth_key', $value, false);
}

function rumble_shipstation_auth_key(): string {
  $auth_key = (string) get_option(RUMBLE_SS_AUTH_KEY, '');
  if ($auth_key === '') {
    $auth_key = (string) get_option('woocommerce_shipstation_auth_key', '');
  }
  return $auth_key;
}

function rumble_shipstation_plugin_is_loaded(): bool {
  return function_exists('woocommerce_shipstation_instance')
    || class_exists('WC_ShipStation_Integration')
    || class_exists('\WooCommerce\Shipping\ShipStation\Main');
}

function rumble_shipstation_connection_status(): array {
  $plugin_loaded = rumble_shipstation_plugin_is_loaded();
  $auth_key = rumble_shipstation_auth_key();
  $has_auth_key = $auth_key !== '';

  if (function_exists('rumble_shipstation_enabled') && !rumble_shipstation_enabled()) {
    $label = 'Disabled';
    $class = 'is-missing';
    $message = 'ShipStation is disabled in Rumble Administration. EasyPost is active for live testing.';
  } elseif ($plugin_loaded && $has_auth_key) {
    $label = 'Connected';
    $class = 'is-connected';
    $message = 'ShipStation for WooCommerce is active and an authentication key is saved.';
  } elseif (!$plugin_loaded) {
    $label = 'Plugin inactive';
    $class = 'is-missing';
    $message = 'ShipStation for WooCommerce must be active for ShipStation store syncs.';
  } else {
    $label = 'Authentication key needed';
    $class = 'is-missing';
    $message = 'ShipStation for WooCommerce is active, but no ShipStation Authentication Key is saved.';
  }

  $last_success = (int) get_option('woocommerce_shipstation_last_success_ts', 0);
  return [
    'connected' => $plugin_loaded && $has_auth_key,
    'plugin_loaded' => $plugin_loaded,
    'has_auth_key' => $has_auth_key,
    'auth_key' => $auth_key,
    'label' => $label,
    'class' => $class,
    'message' => $message,
    'last_success' => $last_success,
  ];
}

function rumble_shipstation_export_statuses(): array {
  return ['processing', 'ready-ship', 'wc-processing', 'wc-ready-ship'];
}

function rumble_shipstation_merge_statuses($statuses): array {
  $statuses = is_array($statuses) ? $statuses : [];
  foreach (rumble_shipstation_export_statuses() as $status) {
    if (!in_array($status, $statuses, true)) {
      $statuses[] = $status;
    }
  }
  return array_values(array_unique($statuses));
}

function rumble_shipstation_filter_settings_option($settings) {
  if (!is_array($settings)) return $settings;
  if (function_exists('rumble_shipstation_enabled') && !rumble_shipstation_enabled()) return $settings;

  $settings['export_statuses'] = rumble_shipstation_merge_statuses($settings['export_statuses'] ?? []);

  foreach (['AwaitingShipment_status', 'awaiting_shipment_status'] as $key) {
    if (array_key_exists($key, $settings)) {
      $settings[$key] = rumble_shipstation_merge_statuses($settings[$key]);
    }
  }

  return $settings;
}

final class Rumble_ShipStation {
  const NONCE_ACTION = 'rumble_shipstation_export';
  const META_EXPORTED_AT = '_rumble_shipstation_exported_at';
  const META_READY = '_rumble_shipstation_ready';
  const META_REQUESTED_AT = '_rumble_shipstation_export_requested_at';
  const META_ORDER_ID = '_rumble_shipstation_order_id';
  const META_ORDER_KEY = '_rumble_shipstation_order_key';

  public static function init(): void {
    add_action('woocommerce_admin_order_data_after_order_details', [__CLASS__, 'render_wc_order_button']);
    add_action('admin_post_rumble_export_shipstation', [__CLASS__, 'handle_export']);
    add_action('admin_notices', [__CLASS__, 'render_notice']);
    add_action('rest_api_init', [__CLASS__, 'register_rest_routes'], 30);
    add_action('woocommerce_api_wc_shipstation', [__CLASS__, 'prepare_legacy_xml_export'], 5);
    add_action('woocommerce_api_wc_shipstation', [__CLASS__, 'block_disabled_legacy_api'], 1);
    add_action('woocommerce_shipstation_get_orders_before_process_request', [__CLASS__, 'prepare_official_rest_export'], 20, 1);
    add_filter('woocommerce_shipstation_export_order', [__CLASS__, 'filter_rest_export_order'], 10, 2);
    add_filter('woocommerce_shipstation_orders_controller_get_order_data', [__CLASS__, 'normalize_rest_order_data'], 20, 2);
    add_filter('woocommerce_shipstation_no_shipping_item', [__CLASS__, 'filter_no_shipping_item'], 10, 3);
    add_filter('woocommerce_shipstation_fulfillment_item', [__CLASS__, 'filter_rest_fulfillment_item'], 10, 4);
    add_filter('woocommerce_shipstation_export_order_xml', [__CLASS__, 'filter_xml_order'], 10, 1);
    add_filter('rest_pre_dispatch', [__CLASS__, 'block_disabled_rest_routes'], 10, 3);
    add_filter('woocommerce_shipstation_shipnotify_order_shipped', [__CLASS__, 'filter_shipnotify_order_shipped'], 10, 2);
    add_filter('woocommerce_shipstation_shipnotify_send_tracking_note', [__CLASS__, 'filter_shipnotify_tracking_note'], 10, 2);
  }

  public static function enabled(): bool {
    return !function_exists('rumble_shipstation_enabled') || rumble_shipstation_enabled();
  }

  public static function block_disabled_rest_routes($result, $server, $request) {
    if (self::enabled() || !$request instanceof WP_REST_Request) return $result;
    $route = rtrim((string) $request->get_route(), '/');
    if ($route === '/wc-shipstation/v1/orders') {
      return new WP_REST_Response(['sales_orders' => [], 'pagination' => ['page' => 1, 'per_page' => 0, 'total' => 0, 'total_pages' => 0, 'has_more' => false]], 200);
    }
    if ($route === '/wc-shipstation/v1/orders/shipments') {
      return new WP_Error('rumble_shipstation_disabled', 'ShipStation shipment updates are disabled while EasyPost is active.', ['status' => 409]);
    }
    return $result;
  }

  public static function block_disabled_legacy_api(): void {
    if (self::enabled()) return;
    status_header(409);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ShipStation is disabled while EasyPost is active.';
    exit;
  }

  public static function filter_shipnotify_order_shipped($shipped, $order): bool {
    return self::enabled() ? (bool) $shipped : false;
  }

  public static function filter_shipnotify_tracking_note($send, $order): bool {
    return self::enabled() ? (bool) $send : false;
  }

  public static function render_wc_order_button($order): void {
    if (!self::enabled() || !$order instanceof WC_Order || !self::can_export_order($order)) return;
    echo '<div class="rumble-shipstation-admin-button" style="clear:both;margin-top:12px;">';
    self::render_export_button($order, 'woocommerce');
    echo '</div>';
  }

  public static function render_export_button(WC_Order $order, string $context = 'rumble'): void {
    if (!self::enabled()) return;
    $requested_at = (string) $order->get_meta(self::META_REQUESTED_AT, true);
    $label = $context === 'rumble-button' ? 'Export to ShipStation' : ($requested_at !== '' ? 'Re-queue for ShipStation' : 'Export to ShipStation');
    $form_id = in_array($context, ['rumble-button', 'rumble-form'], true)
      ? 'rumble-shipstation-export-rumble-' . $order->get_id()
      : 'rumble-shipstation-export-' . $context . '-' . $order->get_id();
    if ($context === 'rumble-button') {
      ?>
      <button type="submit" form="<?php echo esc_attr($form_id); ?>"><?php echo esc_html($label); ?></button>
      <?php
      return;
    }
    ?>
    <form id="<?php echo esc_attr($form_id); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" <?php echo in_array($context, ['rumble', 'rumble-form'], true) ? 'hidden' : ''; ?>>
      <?php wp_nonce_field(self::NONCE_ACTION); ?>
      <input type="hidden" name="action" value="rumble_export_shipstation">
      <input type="hidden" name="order_id" value="<?php echo esc_attr((string) $order->get_id()); ?>">
      <?php if (in_array($context, ['rumble', 'rumble-form'], true)): ?>
        <input type="hidden" name="redirect_to" value="<?php echo esc_url(rumble_job_details_url($order->get_id())); ?>">
      <?php endif; ?>
      <?php if (!in_array($context, ['rumble', 'rumble-form'], true)): ?>
        <button type="submit" class="button button-primary"><?php echo esc_html($label); ?></button>
        <?php if ($requested_at !== ''): ?>
          <span class="description" style="margin-left:8px;">Queued <?php echo esc_html($requested_at); ?></span>
        <?php endif; ?>
      <?php endif; ?>
    </form>
    <?php if ($context === 'rumble'): ?>
      <button type="submit" form="<?php echo esc_attr($form_id); ?>"><?php echo esc_html($label); ?></button>
    <?php endif; ?>
    <?php
  }

  public static function handle_export(): void {
    if (!rumble_current_user_can_access() && !current_user_can('manage_woocommerce')) {
      wp_die('You do not have permission to export this order.');
    }

    check_admin_referer(self::NONCE_ACTION);

    if (!self::enabled()) {
      $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
      self::redirect_with_notice($order_id, 'error', 'ShipStation is disabled. Open this order in EasyPost Shipping instead.');
    }

    $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
    $order = $order_id ? wc_get_order($order_id) : false;
    if (!$order instanceof WC_Order) {
      self::redirect_with_notice($order_id, 'error', 'Order could not be found.');
    }

    if (!self::popup_customer_master($order) && !self::can_export_order($order)) {
      self::redirect_with_notice($order->get_id(), 'error', 'This order is not eligible for ShipStation export.');
    }

    $requested_at = current_time('mysql');
    $order->update_meta_data(self::META_READY, '1');
    $order->update_meta_data(self::META_REQUESTED_AT, $requested_at);
    $order->update_meta_data(self::META_ORDER_KEY, self::order_key($order));
    $order->delete_meta_data('_shipstation_exported');
    if (!$order->has_status('ready-ship')) {
      $order->set_status('ready-ship');
    }
    if (method_exists($order, 'set_date_modified')) {
      $order->set_date_modified(current_time('timestamp', true));
    }
    $order->save();

    $order->add_order_note('Rumble marked this order ready for ShipStation sync. Run Update Store in ShipStation to import it.');

    if (function_exists('rumble_log_event')) {
      rumble_log_event('shipstation_export', 'Queued order #'.$order->get_order_number().' for ShipStation REST export.', ['object_type' => 'order', 'object_id' => $order->get_id()]);
    }

    self::redirect_with_notice($order->get_id(), 'success', 'Order marked ready for ShipStation. Run Update Store in ShipStation to import it.');
  }

  public static function register_rest_routes(): void {
    // WooCommerce's controller owns this endpoint when its ShipStation plugin is active.
    // It applies Rumble's export filters while retaining the canonical response format.
    $server = rest_get_server();
    $routes = $server ? $server->get_routes() : [];
    if (isset($routes['/wc-shipstation/v1/orders'])) return;

    register_rest_route('wc-shipstation/v1', '/orders', [
      'methods' => WP_REST_Server::READABLE,
      'callback' => [__CLASS__, 'rest_get_orders'],
      'permission_callback' => [__CLASS__, 'rest_permission'],
      'args' => [
        'modified_after' => [
          'type' => 'string',
          'validate_callback' => function($param){ return empty($param) || false !== strtotime((string) $param); },
        ],
        'page' => [
          'type' => 'integer',
          'default' => 1,
          'sanitize_callback' => function($value){ return max(1, absint($value)); },
        ],
        'per_page' => [
          'type' => 'integer',
          'default' => 100,
          'sanitize_callback' => function($value){ return min(max(1, absint($value)), 500); },
        ],
        'order_ids' => [
          'type' => 'array',
          'sanitize_callback' => function($value){
            if (empty($value)) return [];
            $value = is_array($value) ? $value : [$value];
            return array_values(array_filter(array_map('absint', $value)));
          },
        ],
      ],
    ]);
  }

  public static function rest_permission(WP_REST_Request $request) {
    if (function_exists('wc_rest_check_manager_permissions')) {
      return wc_rest_check_manager_permissions('attributes', 'read');
    }
    return current_user_can('manage_woocommerce');
  }

  public static function rest_get_orders(WP_REST_Request $request): WP_REST_Response {
    if (!self::enabled()) return new WP_REST_Response(['sales_orders' => [], 'pagination' => ['page' => 1, 'per_page' => 0, 'total' => 0, 'total_pages' => 0, 'has_more' => false]], 200);
    $page = max(1, absint($request->get_param('page') ?: 1));
    $per_page = min(max(1, absint($request->get_param('per_page') ?: 100)), 500);
    $order_ids = array_filter(array_map('absint', (array) $request->get_param('order_ids')));

    if (!empty($order_ids)) {
      $orders = wc_get_orders([
        'type' => 'shop_order',
        'post__in' => $order_ids,
        'limit' => -1,
        'status' => 'any',
      ]);
      $total = count($orders);
      $total_pages = 1;
    } else {
      $args = [
        'type' => 'shop_order',
        'status' => self::exportable_wc_statuses(),
        'limit' => $per_page,
        'paged' => $page,
        'paginate' => true,
        'orderby' => 'modified',
        'order' => 'DESC',
        'meta_key' => self::META_READY,
        'meta_value' => '1',
      ];

      $modified_after = $request->get_param('modified_after');
      if (!empty($modified_after)) {
        $args['date_modified'] = '>=' . strtotime((string) $modified_after);
      }

      $results = wc_get_orders($args);
      if (is_wp_error($results)) {
        return new WP_REST_Response(['message' => 'Error retrieving orders.'], 500);
      }

      $orders = $results->orders;
      $total = (int) $results->total;
      $total_pages = (int) $results->max_num_pages;
    }

    $sales_orders = [];
    $exported_orders = [];
    foreach ((array) $orders as $order) {
      if (!$order instanceof WC_Order || !self::can_export_order($order)) continue;
      if ((string) $order->get_meta(self::META_READY, true) !== '1') continue;
      $sales_orders[] = self::rest_order_data($order);
      $exported_orders[] = $order;
    }

    foreach ($exported_orders as $order) {
      $order->update_meta_data(self::META_READY, '0');
      $order->update_meta_data(self::META_EXPORTED_AT, current_time('mysql'));
      $order->update_meta_data('_shipstation_exported', 'yes');
      $order->save();
      $order->add_order_note('Rumble sent this order to ShipStation during store sync.');
    }

    return new WP_REST_Response([
      'sales_orders' => $sales_orders,
      'pagination' => [
        'page' => $page,
        'per_page' => $per_page,
        'total' => !empty($order_ids) ? count($sales_orders) : $total,
        'total_pages' => !empty($order_ids) ? 1 : $total_pages,
        'has_more' => empty($order_ids) && $page < $total_pages,
      ],
    ], 200);
  }

  private static function rest_order_data(WC_Order $order): array {
    $ship_to = self::rest_address($order, 'shipping');
    $bill_to = self::rest_address($order, 'billing');

    return [
      'order_id' => $order->get_id(),
      'order_number' => ltrim((string) $order->get_order_number(), '#'),
      'status' => 'AwaitingShipment',
      'paid_date' => self::rest_date($order->get_date_paid()),
      'requested_fulfillments' => [[
        'requested_fulfillment_id' => 'rumble-' . $order->get_id(),
        'ship_to' => $ship_to,
        'items' => self::rest_items($order),
        'extensions' => [
          'custom_field_1' => implode(' | ', $order->get_coupon_codes()),
          'custom_field_2' => 'Rumble',
          'custom_field_3' => self::order_key($order),
        ],
        'shipping_preferences' => [
          'gift' => false,
          'shipping_service' => self::shipping_service($order),
        ],
      ]],
      'bill_to' => $bill_to,
      'currency' => $order->get_currency(),
      'payment' => [
        'payment_status' => 'Paid',
        'taxes' => self::rest_taxes($order),
        'shipping_charges' => self::rest_shipping_charges($order),
        'amount_paid' => (float) $order->get_total(),
        'payment_method' => $order->get_payment_method(),
      ],
      'ship_from' => [
        'name' => '',
        'company' => get_bloginfo('name'),
        'phone' => '',
        'address_line_1' => WC()->countries->get_base_address(),
        'address_line_2' => WC()->countries->get_base_address_2(),
        'address_line_3' => '',
        'city' => WC()->countries->get_base_city(),
        'state_province' => WC()->countries->get_base_state(),
        'postal_code' => WC()->countries->get_base_postcode(),
        'country_code' => WC()->countries->get_base_country(),
      ],
      'order_url' => $order->get_checkout_order_received_url(),
      'notes' => self::rest_notes($order),
      'created_date_time' => self::rest_date($order->get_date_created()),
      'modified_date_time' => self::rest_date($order->get_date_modified()),
      'returns' => [],
    ];
  }

  private static function rest_address(WC_Order $order, string $type): array {
    $prefix = $type === 'shipping' ? 'shipping' : 'billing';
    $first = (string) $order->{"get_{$prefix}_first_name"}();
    $last = (string) $order->{"get_{$prefix}_last_name"}();
    $phone = $type === 'shipping' && method_exists($order, 'get_shipping_phone') ? (string) $order->get_shipping_phone() : '';
    if ($phone === '') $phone = (string) $order->get_billing_phone();
    $country = (string) $order->{"get_{$prefix}_country"}();
    if ($country === '' && $type === 'shipping') {
      $country = (string) $order->get_billing_country();
    }
    if ($country === '' && function_exists('WC') && WC() && WC()->countries) {
      $country = (string) WC()->countries->get_base_country();
    }

    return [
      'email' => $type === 'billing' ? $order->get_billing_email() : '',
      'name' => trim($first . ' ' . $last),
      'phone' => $phone,
      'company' => (string) $order->{"get_{$prefix}_company"}(),
      'address_line_1' => (string) $order->{"get_{$prefix}_address_1"}(),
      'address_line_2' => (string) $order->{"get_{$prefix}_address_2"}(),
      'city' => (string) $order->{"get_{$prefix}_city"}(),
      'state_province' => (string) $order->{"get_{$prefix}_state"}(),
      'postal_code' => (string) $order->{"get_{$prefix}_postcode"}(),
      // ShipStation rejects a fulfillment destination without an ISO country code.
      'country_code' => strtoupper($country),
    ];
  }

  private static function rest_items(WC_Order $order): array {
    $items = [];
    foreach ($order->get_items() as $item) {
      if (!$item instanceof WC_Order_Item_Product) continue;
      $product = $item->get_product();
      if ($product && !$product->needs_shipping()) continue;
      $product_id = $item->get_variation_id() ?: $item->get_product_id();
      $items[] = [
        'line_item_id' => $item->get_id(),
        'description' => $item->get_name(),
        'product' => [
          'product_id' => $product_id,
          'name' => $item->get_name(),
          'description' => $product ? wp_strip_all_tags($product->get_description()) : '',
          'identifiers' => [
            'sku' => $product ? $product->get_sku() : '',
            'isbn' => $product && method_exists($product, 'get_global_unique_id') ? $product->get_global_unique_id() : '',
            'fulfillment_sku' => '',
          ],
          'details' => [],
          'unit_cost' => 0,
          'weight' => self::rest_weight($product),
          'dimensions' => self::rest_dimensions($product),
          'urls' => [
            'image_url' => $product ? wp_get_attachment_url($product->get_image_id()) : '',
            'product_url' => $product ? $product->get_permalink() : '',
            'thumbnail_url' => $product ? wp_get_attachment_image_url($product->get_image_id(), 'woocommerce_thumbnail') : '',
          ],
        ],
        'quantity' => max(0, $item->get_quantity() - abs($order->get_qty_refunded_for_item($item->get_id()))),
        'unit_price' => (float) $order->get_item_total($item, false, true),
        'taxes' => [],
        'item_url' => $product ? $product->get_permalink() : '',
        'modified_date_time' => self::rest_date($order->get_date_modified()),
      ];
    }
    return $items;
  }

  private static function rest_weight($product): array {
    $unit = strtolower((string) get_option('woocommerce_weight_unit', 'lbs'));
    $shipstation_unit = $unit === 'oz' ? 'Ounce' : ($unit === 'g' ? 'Gram' : ($unit === 'kg' ? 'Kilogram' : 'Pound'));
    return [
      'unit' => $shipstation_unit,
      'value' => $product ? (float) wc_get_weight((float) $product->get_weight(), $unit) : 0,
    ];
  }

  private static function rest_dimensions($product): array {
    $unit = strtolower((string) get_option('woocommerce_dimension_unit', 'in'));
    $shipstation_unit = $unit === 'in' ? 'Inch' : 'Centimeter';
    return [
      'length' => $product ? (float) wc_get_dimension((float) $product->get_length(), $unit) : 0,
      'width' => $product ? (float) wc_get_dimension((float) $product->get_width(), $unit) : 0,
      'height' => $product ? (float) wc_get_dimension((float) $product->get_height(), $unit) : 0,
      'unit' => $shipstation_unit,
    ];
  }

  private static function rest_taxes(WC_Order $order): array {
    $taxes = [];
    foreach ($order->get_taxes() as $tax) {
      $taxes[] = [
        'amount' => (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total(),
        'description' => $tax->get_name(),
      ];
    }
    return $taxes;
  }

  private static function rest_shipping_charges(WC_Order $order): array {
    $charges = [];
    foreach ($order->get_shipping_methods() as $method) {
      $charges[] = [
        'amount' => (float) $method->get_total(),
        'description' => $method->get_method_title(),
      ];
    }
    return $charges;
  }

  private static function rest_notes(WC_Order $order): array {
    $notes = [];
    if ($order->get_customer_note() !== '') {
      $notes[] = [
        'type' => 'NotesFromBuyer',
        'text' => html_entity_decode($order->get_customer_note(), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
      ];
    }
    return $notes;
  }

  private static function shipping_service(WC_Order $order): string {
    $titles = [];
    foreach ($order->get_shipping_methods() as $method) {
      $titles[] = $method->get_method_title();
    }
    return implode(', ', array_filter($titles));
  }

  private static function rest_date($date): string {
    if ($date instanceof WC_DateTime || $date instanceof DateTimeInterface) {
      return gmdate('Y-m-d\TH:i:s\Z', $date->getTimestamp());
    }
    return '';
  }

  public static function filter_rest_export_order($should_export, $order_id): bool {
    if (!self::enabled()) return false;
    $order = function_exists('wc_get_order') ? wc_get_order(absint($order_id)) : false;
    if (!$order instanceof WC_Order || !self::is_rumble_order($order)) {
      return (bool) $should_export;
    }

    $ready = (string) $order->get_meta(self::META_READY, true) === '1';
    $exported = (string) $order->get_meta('_shipstation_exported', true) === 'yes';
    if ($exported) {
      if ($ready) {
        $order->update_meta_data(self::META_READY, '0');
        $order->save();
      }
      return false;
    }

    $can_export = self::can_export_order($order);
    $allowed = $can_export && $ready;

    self::log_event(
      $allowed ? 'shipstation_export_allowed' : 'shipstation_export_blocked',
      sprintf(
        'ShipStation export %s for Rumble order #%s.',
        $allowed ? 'allowed' : 'blocked',
        $order->get_order_number()
      ),
      [
        'object_type' => 'order',
        'object_id' => $order->get_id(),
        'details' => [
          'incoming_should_export' => (bool) $should_export,
          'status' => $order->get_status(),
          'ready_meta' => $ready ? '1' : (string) $order->get_meta(self::META_READY, true),
          'can_export' => $can_export,
          'is_ship_order' => self::is_ship_order($order),
        ],
      ]
    );

    return $allowed;
  }

  public static function normalize_rest_order_data($order_data, $order): array {
    if (!$order instanceof WC_Order || !self::is_rumble_order($order) || !is_array($order_data)) {
      return (array) $order_data;
    }

    // ShipStation rejects destination addresses without an ISO country code.
    $country = strtoupper((string) $order->get_shipping_country());
    if ($country === '') {
      $country = strtoupper((string) $order->get_billing_country());
    }
    if ($country === '' && function_exists('WC') && WC() && WC()->countries) {
      $country = strtoupper((string) WC()->countries->get_base_country());
    }

    if ($country === '') {
      return $order_data;
    }

    if (empty($order_data['bill_to']['country_code'])) {
      $order_data['bill_to']['country_code'] = $country;
    }

    foreach ((array) ($order_data['requested_fulfillments'] ?? []) as $index => $fulfillment) {
      if (empty($fulfillment['ship_to']['country_code'])) {
        $order_data['requested_fulfillments'][$index]['ship_to']['country_code'] = $country;
      }
    }

    if (empty($order_data['paid_date']) && !empty($order_data['payment']['payment_status']) && $order_data['payment']['payment_status'] === 'Paid') {
      $paid_at = $order->get_date_paid() ?: $order->get_date_created();
      if ($paid_at instanceof WC_DateTime || $paid_at instanceof DateTimeInterface) {
        $order_data['paid_date'] = gmdate('Y-m-d\\TH:i:s.000\\Z', $paid_at->getTimestamp());
      }
    }

    return $order_data;
  }

  public static function can_export_order(WC_Order $order): bool {
    if (!self::enabled()) return false;
    $eligible = $order->has_status(self::exportable_order_statuses()) && self::is_rumble_order($order) && self::is_ship_order($order);
    return (bool) apply_filters('rumble_shipstation_can_export_order', $eligible, $order);
  }

  public static function filter_no_shipping_item($skip, $product, $item): bool {
    if (!$item instanceof WC_Order_Item_Product || $product) return (bool) $skip;
    $order = function_exists('wc_get_order') ? wc_get_order($item->get_order_id()) : false;
    if (!$order instanceof WC_Order || !self::is_rumble_order($order)) return (bool) $skip;
    return false;
  }

  public static function filter_rest_fulfillment_item($fulfillment_item, $order, $item, $extra_args): array {
    if (!$order instanceof WC_Order || !$item instanceof WC_Order_Item_Product) {
      return (array) $fulfillment_item;
    }
    if (!self::is_rumble_order($order)) return (array) $fulfillment_item;
    if ($item->get_product()) return (array) $fulfillment_item;

    $shipstation_item = self::shipstation_item_from_order_item($order, $item);
    if (!$shipstation_item) return (array) $fulfillment_item;

    return [
      'line_item_id' => $shipstation_item['line_item_id'],
      'description' => $shipstation_item['name'],
      'product' => [
        'product_id' => $shipstation_item['line_item_id'],
        'name' => $shipstation_item['name'],
        'description' => $shipstation_item['name'],
        'identifiers' => [
          'sku' => $shipstation_item['sku'],
          'isbn' => '',
          'fulfillment_sku' => '',
        ],
        'details' => $shipstation_item['details'],
        'unit_cost' => 0,
        'weight' => ['unit' => 'Pound', 'value' => 0],
        'dimensions' => ['length' => 0, 'width' => 0, 'height' => 0, 'unit' => 'Inch'],
        'urls' => ['image_url' => '', 'product_url' => '', 'thumbnail_url' => ''],
      ],
      'quantity' => $shipstation_item['quantity'],
      'unit_price' => $shipstation_item['unit_price'],
      'taxes' => [],
      'item_url' => '',
      'modified_date_time' => self::rest_date($order->get_date_modified()),
    ];
  }

  public static function filter_xml_order($order_xml) {
    if (!$order_xml instanceof DOMElement) return $order_xml;

    $order_id_node = $order_xml->getElementsByTagName('OrderID')->item(0);
    $order_id = $order_id_node ? absint($order_id_node->nodeValue) : 0;
    $order = $order_id && function_exists('wc_get_order') ? wc_get_order($order_id) : false;
    if (!$order instanceof WC_Order || !self::is_rumble_order($order)) return $order_xml;

    $items = self::shipstation_items($order);
    if (!$items) return $order_xml;

    $status_node = $order_xml->getElementsByTagName('OrderStatus')->item(0);
    if ($status_node && $order->has_status('ready-ship')) {
      $status_node->nodeValue = 'processing';
    }

    foreach ($order_xml->getElementsByTagName('Items') as $old_items) {
      $old_items->parentNode->removeChild($old_items);
    }

    $doc = $order_xml->ownerDocument;
    $items_xml = $doc->createElement('Items');
    foreach ($items as $item) {
      $item_xml = $doc->createElement('Item');
      self::xml_text($doc, $item_xml, 'LineItemID', (string) $item['line_item_id']);
      self::xml_text($doc, $item_xml, 'SKU', $item['sku']);
      self::xml_text($doc, $item_xml, 'Name', $item['name']);
      self::xml_text($doc, $item_xml, 'Quantity', (string) $item['quantity']);
      self::xml_text($doc, $item_xml, 'UnitPrice', (string) $item['unit_price']);
      if (!empty($item['details'])) {
        $options_xml = $doc->createElement('Options');
        foreach ($item['details'] as $detail) {
          $option_xml = $doc->createElement('Option');
          self::xml_text($doc, $option_xml, 'Name', (string) ($detail['name'] ?? ''));
          self::xml_text($doc, $option_xml, 'Value', (string) ($detail['value'] ?? ''));
          $options_xml->appendChild($option_xml);
        }
        $item_xml->appendChild($options_xml);
      }
      $items_xml->appendChild($item_xml);
    }
    $order_xml->appendChild($items_xml);

    self::log_event('shipstation_payload_rebuilt', 'Rumble rebuilt ShipStation payload items for order #'.$order->get_order_number().'.', [
      'object_type' => 'order',
      'object_id' => $order->get_id(),
      'details' => ['item_count' => count($items), 'status_sent' => $order->has_status('ready-ship') ? 'processing' : $order->get_status()],
    ]);

    return $order_xml;
  }

  public static function prepare_official_rest_export($request_params): void {
    self::prepare_official_shipstation_export((array) $request_params, 'rest');
  }

  public static function prepare_legacy_xml_export(): void {
    $request = [];
    foreach ((array) $_GET as $key => $value) {
      $request[sanitize_key((string) $key)] = is_scalar($value) ? sanitize_text_field(wp_unslash((string) $value)) : '';
    }

    if (($request['action'] ?? '') !== 'export') return;
    self::prepare_official_shipstation_export($request, 'xml');
  }

  private static function prepare_official_shipstation_export(array $request_params, string $transport): void {
    if (!self::enabled() || !class_exists('WC_ShipStation_Integration')) return;

    $before_export_statuses = (array) WC_ShipStation_Integration::$export_statuses;
    foreach (rumble_shipstation_export_statuses() as $status) {
      if (!in_array($status, WC_ShipStation_Integration::$export_statuses, true)) {
        WC_ShipStation_Integration::$export_statuses[] = $status;
      }
    }

    $awaiting_shipment = defined('WC_ShipStation_Integration::AWAITING_SHIPMENT_STATUS')
      ? WC_ShipStation_Integration::AWAITING_SHIPMENT_STATUS
      : 'AwaitingShipment';
    if (isset(WC_ShipStation_Integration::$status_mapping[$awaiting_shipment]) && is_array(WC_ShipStation_Integration::$status_mapping[$awaiting_shipment])) {
      foreach (rumble_shipstation_export_statuses() as $status) {
        if (!in_array($status, WC_ShipStation_Integration::$status_mapping[$awaiting_shipment], true)) {
          WC_ShipStation_Integration::$status_mapping[$awaiting_shipment][] = $status;
        }
      }
    }

    self::log_event('shipstation_poll_prepared', 'ShipStation order poll prepared by Rumble.', [
      'object_type' => 'shipstation',
      'details' => [
        'transport' => $transport,
        'request_params' => self::safe_request_params((array) $request_params),
        'export_statuses_before' => $before_export_statuses,
        'export_statuses_after' => (array) WC_ShipStation_Integration::$export_statuses,
        'awaiting_shipment_mapping' => WC_ShipStation_Integration::$status_mapping[$awaiting_shipment] ?? [],
      ],
    ]);
  }

  private static function exportable_order_statuses(): array {
    return ['processing', 'ready-ship'];
  }

  private static function exportable_wc_statuses(): array {
    $statuses = array_map(function($status){
      return 'wc-' . $status;
    }, self::exportable_order_statuses());
    return array_values(array_unique(array_merge(self::exportable_order_statuses(), $statuses)));
  }

  private static function shipstation_items(WC_Order $order): array {
    $items = [];
    foreach ($order->get_items('line_item') as $item) {
      if (!$item instanceof WC_Order_Item_Product) continue;
      $shipstation_item = self::shipstation_item_from_order_item($order, $item);
      if ($shipstation_item) $items[] = $shipstation_item;
    }
    return $items;
  }

  private static function shipstation_item_from_order_item(WC_Order $order, WC_Order_Item_Product $item): array {
    $quantity = max(1, (int) $item->get_quantity() - abs((int) $order->get_qty_refunded_for_item($item->get_id())));
    if ($quantity <= 0) return [];

    $sku = self::first_item_meta($item, ['Vendor Item', 'Vendor Code', 'Item Code', 'vendor_code']);
    $name = trim((string) $item->get_name());
    if ($name === '') $name = $sku ?: 'Rumble order item';

    $unit_price = (float) $order->get_item_subtotal($item, false, true);
    if ($unit_price <= 0 && $quantity > 0) {
      $unit_price = (float) $item->get_total() / $quantity;
    }

    $details = [];
    foreach (['Vendor', 'Vendor Code', 'Item Code', 'Color', 'Sizes', 'Decor Method', 'Art Links'] as $key) {
      $value = trim((string) $item->get_meta($key, true));
      if ($value !== '') $details[] = ['name' => $key, 'value' => $value];
    }

    return [
      'line_item_id' => $item->get_id(),
      'sku' => $sku,
      'name' => $name,
      'quantity' => $quantity,
      'unit_price' => (float) $unit_price,
      'details' => $details,
    ];
  }

  private static function first_item_meta(WC_Order_Item_Product $item, array $keys): string {
    foreach ($keys as $key) {
      $value = trim((string) $item->get_meta($key, true));
      if ($value !== '') return $value;
    }
    return '';
  }

  private static function xml_text(DOMDocument $doc, DOMElement $parent, string $name, string $value): void {
    $node = $doc->createElement($name);
    $node->appendChild($doc->createTextNode($value));
    $parent->appendChild($node);
  }

  private static function popup_customer_master(WC_Order $order) {
    if (!function_exists('rumble_wc_bridge_resolve_popup_source_master')) return false;
    $master = rumble_wc_bridge_resolve_popup_source_master($order);
    return $master instanceof WC_Order && in_array($order->get_id(), rumble_wc_bridge_popup_master_source_order_ids($master), true) ? $master : false;
  }

  private static function is_rumble_order(WC_Order $order): bool {
    if (self::popup_customer_master($order)) return true;
    if (strpos(strtolower((string) $order->get_created_via()), 'rumble') !== false) return true;
    foreach (['_rumble_new_order_payload', '_rumble_intake_state', '_rumble_entered_by', '_rumble_customer_intake'] as $key) {
      if ((string) $order->get_meta($key, true) !== '') return true;
    }
    return false;
  }

  private static function is_ship_order(WC_Order $order): bool {
    if ($order->get_meta(self::META_REQUESTED_AT, true) && self::popup_customer_master($order)) return true;
    $payload = self::payload($order);
    $pickup = self::truthy($payload['pickup'] ?? '');
    $deliver = self::truthy($payload['deliver'] ?? '');
    $ship = self::truthy($payload['ship'] ?? '');
    if ($pickup || $deliver) return false;
    if ($ship) return true;

    foreach ($order->get_shipping_methods() as $method) {
      $method_id = strtolower((string) $method->get_method_id());
      $method_title = strtolower((string) $method->get_method_title());
      $combined = $method_id . ' ' . $method_title;
      if (preg_match('/pickup|delivery|deliver/', $combined)) return false;
      if (preg_match('/ship|shipping|rumble_shipping/', $combined)) return true;
    }

    return trim($order->get_shipping_address_1() . $order->get_shipping_postcode()) !== '';
  }

  private static function payload(WC_Order $order): array {
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    return is_array($payload) ? $payload : [];
  }

  private static function truthy($value): bool {
    if (is_bool($value)) return $value;
    return in_array(strtolower(trim((string) $value)), ['1', 'yes', 'true', 'on', 'ship'], true);
  }

  private static function order_key(WC_Order $order): string {
    return 'rumble-wc-' . $order->get_id();
  }

  private static function log_event(string $action, string $summary, array $context = []): void {
    if (!function_exists('rumble_log_event')) return;
    $context['allow_system'] = true;
    rumble_log_event($action, $summary, $context);
  }

  private static function safe_request_params(array $params): array {
    foreach (['consumer_secret', 'oauth_signature', 'auth_key'] as $key) {
      if (isset($params[$key])) $params[$key] = '***';
    }
    return $params;
  }

  private static function redirect_with_notice(int $order_id, string $type, string $message): void {
    $redirect = isset($_POST['redirect_to']) ? esc_url_raw(wp_unslash($_POST['redirect_to'])) : '';
    if (!$redirect && $order_id > 0) $redirect = get_edit_post_link($order_id, 'raw');
    if (!$redirect) $redirect = admin_url('edit.php?post_type=shop_order');
    wp_safe_redirect(add_query_arg([
      'rumble_shipstation_notice' => $message,
      'rumble_shipstation_notice_type' => $type,
    ], $redirect));
    exit;
  }

  public static function render_notice(): void {
    if (empty($_GET['rumble_shipstation_notice'])) return;
    $message = sanitize_text_field(wp_unslash($_GET['rumble_shipstation_notice']));
    $type = isset($_GET['rumble_shipstation_notice_type']) && $_GET['rumble_shipstation_notice_type'] === 'success' ? 'success' : 'error';
    printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($type), esc_html($message));
  }

  public static function render_front_notice(): void {
    if (empty($_GET['rumble_shipstation_notice'])) return;
    $message = sanitize_text_field(wp_unslash($_GET['rumble_shipstation_notice']));
    $type = isset($_GET['rumble_shipstation_notice_type']) && $_GET['rumble_shipstation_notice_type'] === 'success' ? 'success' : 'error';
    $style = $type === 'success'
      ? 'border-color:#1f8f4d;background:#e7f6ef;color:#12633f;'
      : 'border-color:#c2410c;background:#fee2e2;color:#991b1b;';
    printf(
      '<div class="rumble-shipstation-notice" style="margin:0 0 16px;padding:12px 14px;border:1px solid;border-radius:6px;font-weight:700;%s">%s</div>',
      esc_attr($style),
      esc_html($message)
    );
  }
}

function rumble_shipstation_can_export_order(WC_Order $order): bool {
  return Rumble_ShipStation::can_export_order($order);
}

function rumble_shipstation_render_export_button(WC_Order $order, string $context = 'rumble'): void {
  Rumble_ShipStation::render_export_button($order, $context);
}

function rumble_shipstation_render_notice(): void {
  Rumble_ShipStation::render_front_notice();
}

Rumble_ShipStation::init();
