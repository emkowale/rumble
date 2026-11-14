<?php
if (!defined('ABSPATH')) exit;

// Customer references live independently of orders, including guest customers.
// Company palettes are shared across buyers; individual palettes use email.
function rumble_customer_colors_identity(array $customer): array {
  $company = preg_replace('/\s+/u', ' ', trim(sanitize_text_field($customer['company'] ?? '')));
  $email = strtolower(sanitize_email($customer['email'] ?? ''));
  $normalized = function_exists('mb_strtolower') ? mb_strtolower($company, 'UTF-8') : strtolower($company);
  $identity = $company !== '' ? 'company:'.$normalized : ($email !== '' && is_email($email) ? 'email:'.$email : '');
  return ['key' => $identity === '' ? '' : 'rumble_customer_colors_'.hash('sha256', $identity), 'label' => $company ?: $email];
}

function rumble_customer_colors_read(array $identity): array {
  $saved = $identity['key'] !== '' ? get_option($identity['key'], []) : [];
  return array_merge(['revision' => '', 'thread' => [], 'ink' => []], is_array($saved) ? $saved : []);
}

function rumble_customer_colors_count(array $customer): int {
  $saved = rumble_customer_colors_read(rumble_customer_colors_identity($customer));
  return count($saved['thread']) + count($saved['ink']);
}

function rumble_render_customer_colors_link(array $customer, int $order_id = 0){
  $count = rumble_customer_colors_count($customer);
  $label = $count ? 'Thread & Ink Colors · '.$count.' saved' : 'Add Thread & Ink Colors';
  echo '<button type="button" class="rumble-customer-colors-link" data-rumble-customer-colors data-order-id="'.esc_attr((string) $order_id).'">'.esc_html($label).'</button>';
}

function rumble_customer_colors_validate($input){
  if (!is_array($input)) return new WP_Error('invalid_colors', 'Invalid color list.');
  $colors = [];
  foreach (['thread', 'ink'] as $type) {
    if (!isset($input[$type]) || !is_array($input[$type]) || count($input[$type]) > 100) {
      return new WP_Error('invalid_colors', 'Use up to 100 colors in each list.');
    }
    $colors[$type] = [];
    foreach ($input[$type] as $row) {
      if (!is_array($row)) return new WP_Error('invalid_colors', 'Invalid color entry.');
      $clean = [];
      foreach (['name', 'brand', 'code', 'note'] as $field) {
        if (isset($row[$field]) && !is_string($row[$field])) return new WP_Error('invalid_colors', 'Invalid color field.');
        $clean[$field] = sanitize_text_field($row[$field] ?? '');
        if (strlen($clean[$field]) > ($field === 'note' ? 1000 : 200)) return new WP_Error('invalid_colors', 'A color field is too long.');
      }
      if (implode('', $clean) === '') continue;
      if ($clean['name'] === '' && $clean['code'] === '') return new WP_Error('invalid_colors', 'Enter a color name or color code for each color.');
      $colors[$type][] = $clean;
    }
  }
  return $colors;
}

function rumble_handle_customer_colors(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message' => 'Unauthorized'], 403);
  $request = wp_unslash($_POST);
  foreach (['company', 'email', 'order_id', 'operation', 'revision', 'colors'] as $field) {
    if (isset($request[$field]) && !is_scalar($request[$field])) wp_send_json_error(['message' => 'Invalid request.'], 400);
  }
  $customer = ['company' => $request['company'] ?? '', 'email' => $request['email'] ?? ''];
  if (!empty($request['order_id'])) {
    $order = wc_get_order(absint($request['order_id']));
    if (!$order instanceof WC_Order) wp_send_json_error(['message' => 'Order not found.'], 404);
    $customer = ['company' => $order->get_billing_company(), 'email' => $order->get_billing_email()];
  }
  $identity = rumble_customer_colors_identity($customer);
  if ($identity['key'] === '') wp_send_json_error(['message' => 'Enter a company name or a valid customer email first.'], 400);
  $saved = rumble_customer_colors_read($identity);
  $operation = $request['operation'] ?? 'read';
  if (!in_array($operation, ['read', 'save'], true)) wp_send_json_error(['message' => 'Invalid operation.'], 400);
  if ($operation === 'save') {
    $colors = rumble_customer_colors_validate(json_decode($request['colors'] ?? '', true));
    if (is_wp_error($colors)) wp_send_json_error(['message' => $colors->get_error_message()], 400);
    if (($request['revision'] ?? '') !== $saved['revision']) wp_send_json_error(['message' => 'These colors were changed by someone else. Close and reopen the panel to load the latest colors.'], 409);
    $saved = array_merge($colors, ['revision' => wp_generate_uuid4(), 'updated_by' => get_current_user_id(), 'updated_at' => current_time('mysql', true)]);
    if (!update_option($identity['key'], $saved, false)) wp_send_json_error(['message' => 'Unable to save colors. Please try again.'], 500);
  }
  wp_send_json_success(['label' => $identity['label'], 'revision' => $saved['revision'], 'thread' => $saved['thread'], 'ink' => $saved['ink']]);
}
add_action('wp_ajax_rumble_customer_colors', 'rumble_handle_customer_colors');

add_action('wp_enqueue_scripts', function(){
  if (!rumble_is_kiosk_page()) return;
  rumble_enqueue_busy_assets();
  wp_enqueue_style('rumble-customer-colors', RUMBLE_URL.'assets/customer-colors.css', ['rumble-front'], filemtime(RUMBLE_PATH.'assets/customer-colors.css'));
  wp_enqueue_script('rumble-customer-colors', RUMBLE_URL.'assets/customer-colors.js', ['rumble-front', 'rumble-busy'], filemtime(RUMBLE_PATH.'assets/customer-colors.js'), true);
});
