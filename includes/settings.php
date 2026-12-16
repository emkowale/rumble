<?php
if (!defined('ABSPATH')) exit;

define('RUMBLE_ADMIN_SETTINGS_OPTION', 'rumble_admin_settings');
define('RUMBLE_PRICING_SOURCE_OPTION', 'rumble_pricing_source');

function rumble_store_address(): array {
  $country_state = explode(':', (string) get_option('woocommerce_default_country', 'US:MI'), 2);
  return [
    'street1' => sanitize_text_field((string) get_option('woocommerce_store_address', '')),
    'street2' => sanitize_text_field((string) get_option('woocommerce_store_address_2', '')),
    'city' => sanitize_text_field((string) get_option('woocommerce_store_city', '')),
    'state' => sanitize_text_field((string) ($country_state[1] ?? '')),
    'zip' => sanitize_text_field((string) get_option('woocommerce_store_postcode', '')),
    'country' => sanitize_text_field((string) ($country_state[0] ?? 'US')),
  ];
}

/** Business contact details are WordPress options, with WooCommerce as fallback. */
function rumble_store_phone(): string {
  return sanitize_text_field((string) get_option(
    'rumble_business_phone',
    get_option('woocommerce_store_phone', '989-625-4588')
  ));
}

function rumble_store_address_lines(): array {
  $address = rumble_store_address();
  return array_values(array_filter([
    trim($address['street1'] . ($address['street2'] !== '' ? ', ' . $address['street2'] : '')),
    trim($address['city'] . ($address['state'] !== '' ? ', ' . $address['state'] : '') . ($address['zip'] !== '' ? ' ' . $address['zip'] : '')),
  ]));
}

function rumble_admin_settings_defaults(){
  return [
    'purchasing_users' => [],
    'invoice_users' => [],
    'invoice_reporting_users' => [],
    'vendor_ordering_users' => [],
    'log_users' => [],
    'invoice_assignee' => 0,
    'quote_sender_fallback' => 0,
    'design_outside_sales' => 0,
    'design_assignee' => 0,
    'intake_notification_email' => 'eric@thebeartraxs.com',
    'freshbooks_enabled' => 1,
    'shipstation_enabled' => 1,
    'shipping_provider' => '',
    'ravage_enabled' => 0,
    'pricing_source_url' => '',
    'pricing_source_name' => '',
    'pricing_source_version' => '',
    'pricing_source_imported_at' => '',
    'pricing_source_status' => 'Not imported',
  ];
}

function rumble_admin_settings(){
  $saved = get_option(RUMBLE_ADMIN_SETTINGS_OPTION, []);
  $settings = wp_parse_args(is_array($saved) ? $saved : [], rumble_admin_settings_defaults());
  $pricing_source = get_option(RUMBLE_PRICING_SOURCE_OPTION, []);
  if (is_array($pricing_source)) $settings = array_merge($settings, $pricing_source);
  if (get_option(RUMBLE_ADMIN_SETTINGS_OPTION, null) === null) {
    $settings['invoice_assignee'] = rumble_find_user_id_by_alias('eric');
    $settings['quote_sender_fallback'] = rumble_find_user_id_by_alias('jay');
    $settings['design_outside_sales'] = rumble_find_user_id_by_alias('jay');
    $settings['design_assignee'] = rumble_find_user_id_by_alias('jay');
  }
  return $settings;
}

function rumble_find_user_id_by_alias($alias){
  foreach (get_users(['fields' => 'all']) as $user) {
    if (rumble_user_matches_name_aliases($user, [$alias])) return (int) $user->ID;
  }
  return 0;
}

function rumble_admin_setting($key, $default = null){
  $settings = rumble_admin_settings();
  return array_key_exists($key, $settings) ? $settings[$key] : $default;
}

function rumble_shipstation_enabled(): bool {
  return rumble_shipping_provider() === 'shipstation';
}

function rumble_shipping_provider(): string {
  $settings = rumble_admin_settings();
  $provider = sanitize_key((string) ($settings['shipping_provider'] ?? ''));
  if (in_array($provider, ['easypost', 'shipstation', 'none'], true)) return $provider;
  return !empty($settings['shipstation_enabled']) ? 'shipstation' : 'easypost';
}

function rumble_shipping_is_available(): bool {
  return rumble_shipping_provider() !== 'none';
}

function rumble_setting_user_ids($key, array $legacy_aliases = []){
  $settings = rumble_admin_settings();
  $ids = array_values(array_filter(array_map('absint', (array) ($settings[$key] ?? []))));
  if ($ids) return $ids;
  if ($key === 'vendor_ordering_users') {
    $saved = get_option(RUMBLE_ADMIN_SETTINGS_OPTION, []);
    if (is_array($saved) && array_key_exists($key, $saved)) return [];
    $eric = rumble_find_user_id_by_alias('eric');
    return $eric ? [$eric] : [];
  }

  // Purchasing access is still intentionally restricted to the legacy
  // purchasing user. This field is no longer exposed in Settings, so an
  // unrelated settings save must not silently revoke that access.
  if ($key === 'purchasing_users' && $legacy_aliases) {
    foreach (get_users(['fields' => 'all']) as $user) {
      if (rumble_user_matches_name_aliases($user, $legacy_aliases)) $ids[] = (int) $user->ID;
    }
    if ($ids) return array_values(array_unique($ids));
  }

  if (get_option(RUMBLE_ADMIN_SETTINGS_OPTION, null) !== null) return [];

  foreach (get_users(['fields' => 'all']) as $user) {
    if (rumble_user_matches_name_aliases($user, $legacy_aliases)) $ids[] = (int) $user->ID;
  }
  return array_values(array_unique($ids));
}

function rumble_current_user_has_setting($key, array $legacy_aliases = []){
  return is_user_logged_in() && in_array(get_current_user_id(), rumble_setting_user_ids($key, $legacy_aliases), true);
}

function rumble_setting_employee_name($key, $legacy_name = ''){
  $user_id = absint(rumble_admin_setting($key, 0));
  if ($user_id) {
    $user = get_user_by('id', $user_id);
    if ($user) return rumble_clean($user->display_name ?: $user->user_login);
  }
  return rumble_employee_canonical_name($legacy_name);
}

function rumble_admin_sanitize_settings($input){
  $clean = rumble_admin_settings_defaults();
  $input = is_array($input) ? $input : [];
  // Consolidate Sizes still uses the legacy purchasing permission internally.
  // Preserve it now that the obsolete Purchasing access field is no longer shown.
  $clean['purchasing_users'] = rumble_setting_user_ids('purchasing_users', ['eric']);
  foreach (['invoice_users', 'invoice_reporting_users', 'vendor_ordering_users', 'log_users'] as $key) {
    $clean[$key] = array_values(array_unique(array_filter(array_map('absint', (array) ($input[$key] ?? [])))));
  }
  foreach (['quote_sender_fallback', 'design_outside_sales', 'design_assignee'] as $key) {
    $clean[$key] = absint($input[$key] ?? 0);
  }
  $clean['invoice_assignee'] = absint(rumble_admin_setting('invoice_assignee', 0));
  $clean['intake_notification_email'] = sanitize_email($input['intake_notification_email'] ?? '');
  $clean['freshbooks_enabled'] = empty($input['freshbooks_enabled']) ? 0 : 1;
  $provider = sanitize_key((string) ($input['shipping_provider'] ?? 'none'));
  $clean['shipping_provider'] = in_array($provider, ['easypost', 'shipstation', 'none'], true) ? $provider : 'none';
  $clean['shipstation_enabled'] = $clean['shipping_provider'] === 'shipstation' ? 1 : 0;
  $clean['ravage_enabled'] = empty($input['ravage_enabled']) ? 0 : 1;
  $clean['pricing_source_url'] = esc_url_raw($input['pricing_source_url'] ?? '');
  $old = rumble_admin_settings();
  foreach (['pricing_source_name','pricing_source_version','pricing_source_imported_at','pricing_source_status'] as $key) {
    $clean[$key] = sanitize_text_field($old[$key] ?? '');
  }
  return $clean;
}

function rumble_admin_user_options(){
  return get_users(['orderby' => 'display_name', 'order' => 'ASC', 'fields' => ['ID', 'display_name', 'user_login', 'user_email']]);
}

function rumble_render_admin_user_select($name, $value, $multiple = false){
  $selected = array_map('absint', (array) $value);
  printf('<select name="%s%s"%s>', esc_attr(RUMBLE_ADMIN_SETTINGS_OPTION.'['.$name.']'), $multiple ? '[]' : '', $multiple ? ' multiple size="6"' : '');
  if (!$multiple) echo '<option value="0">— Select an employee —</option>';
  foreach (rumble_admin_user_options() as $user) {
    $label = ($user->display_name ?: $user->user_login).' ('.$user->user_email.')';
    printf('<option value="%d"%s>%s</option>', $user->ID, selected(in_array((int) $user->ID, $selected, true), true, false), esc_html($label));
  }
  echo '</select>';
}

function rumble_render_admin_settings_section(){
  rumble_render_twilio_settings();
  $settings = rumble_admin_settings();
  $pricing_import_url = wp_nonce_url(admin_url('admin-post.php?action=rumble_pricing_import'), 'rumble_pricing_import');
  ?>
  <section class="rumble-integration-card rumble-integration-card--administration">
    <div class="rumble-integration-card__header"><div><p class="rumble-integration-kicker">Users and workflow</p><h2>Rumble Administration</h2></div></div>
    <p class="rumble-integration-copy">Control access to restricted Rumble features and choose who receives automated tasks and intake notifications.</p>
    <table class="form-table" role="presentation">
      <tr><th scope="row">Pricing source</th><td><input class="regular-text" type="url" name="<?php echo esc_attr(RUMBLE_ADMIN_SETTINGS_OPTION); ?>[pricing_source_url]" value="<?php echo esc_attr($settings['pricing_source_url']); ?>" placeholder="https://drive.google.com/file/d/.../view"><p class="description">URL of the approved pricing flyer PDF in Google Drive. Rumble will keep the source reference and import record here; pricing is not published until reviewed.</p><?php if ($settings['pricing_source_url'] !== ''): ?><p><a class="button button-secondary" href="<?php echo esc_url($pricing_import_url); ?>">Import pricing source</a></p><?php endif; ?><p><strong>Status:</strong> <?php echo esc_html($settings['pricing_source_status']); ?><?php if ($settings['pricing_source_imported_at'] !== ''): ?> · <?php echo esc_html($settings['pricing_source_imported_at']); ?><?php endif; ?></p></td></tr>
      <tr><th scope="row">Ravage mockups</th><td><label><input type="checkbox" name="<?php echo esc_attr(RUMBLE_ADMIN_SETTINGS_OPTION); ?>[ravage_enabled]" value="1" <?php checked(!empty($settings['ravage_enabled'])); ?>> Enable Create Mockup in the Design dialog for administrators</label><p class="description">Optional. Turn off to hide the editor; existing design links and saved proof images remain available.</p></td></tr>
      <tr><th scope="row">Use FreshBooks</th><td><label><input type="checkbox" name="<?php echo esc_attr(RUMBLE_ADMIN_SETTINGS_OPTION); ?>[freshbooks_enabled]" value="1" <?php checked(!empty($settings['freshbooks_enabled'])); ?>> FreshBooks manages invoices and payments</label><p class="description">When unchecked, Invoice users see and send Rumble-native invoices only.</p></td></tr>
      <tr><th scope="row"><label for="rumble_shipping_provider">Shipping software</label></th><td><select id="rumble_shipping_provider" name="<?php echo esc_attr(RUMBLE_ADMIN_SETTINGS_OPTION); ?>[shipping_provider]"><option value="easypost" <?php selected(rumble_shipping_provider(), 'easypost'); ?>>EasyPost</option><option value="shipstation" <?php selected(rumble_shipping_provider(), 'shipstation'); ?>>ShipStation</option><option value="none" <?php selected(rumble_shipping_provider(), 'none'); ?>>None</option></select><p class="description">Rumble shows and uses only the selected shipping workflow. None removes Shipping as a fulfillment choice while keeping Delivery and Pickup.</p></td></tr>
      <tr><th scope="row">Operations log access</th><td><?php rumble_render_admin_user_select('log_users', rumble_setting_user_ids('log_users', ['eric', 'juan']), true); ?><p class="description">Use Ctrl/Cmd-click to select multiple users.</p></td></tr>
      <tr><th scope="row">Invoice access</th><td><?php rumble_render_admin_user_select('invoice_users', rumble_setting_user_ids('invoice_users', ['eric', 'juan']), true); ?><p class="description">Use Ctrl/Cmd-click to select multiple users.</p></td></tr>
      <tr><th scope="row">Invoice reporting access</th><td><?php rumble_render_admin_user_select('invoice_reporting_users', rumble_setting_user_ids('invoice_reporting_users'), true); ?><p class="description">Use Ctrl/Cmd-click to select multiple users. These users must also have Rumble employee access.</p></td></tr>
      <tr><th scope="row">Vendor Ordering</th><td><?php rumble_render_admin_user_select('vendor_ordering_users', rumble_setting_user_ids('vendor_ordering_users'), true); ?><p class="description">Use Ctrl/Cmd-click to select multiple users. These Rumble employees can create vendor PO numbers, confirm purchases, and record receipts. All Rumble employees can prepare purchasing carts.</p></td></tr>
      <tr><th scope="row">Quote review fallback</th><td><?php rumble_render_admin_user_select('quote_sender_fallback', $settings['quote_sender_fallback']); ?><p class="description">Used only when Rumble cannot identify who sent or entered the quote.</p></td></tr>
      <tr><th scope="row">Design-task outside salesperson</th><td><?php rumble_render_admin_user_select('design_outside_sales', $settings['design_outside_sales']); ?><p class="description">Creates the Google Drive design task when this person is the outside salesperson.</p></td></tr>
      <tr><th scope="row">Design task assigned to</th><td><?php rumble_render_admin_user_select('design_assignee', $settings['design_assignee']); ?></td></tr>
      <tr><th scope="row"><label for="rumble_intake_notification_email">Intake notification email</label></th><td><input class="regular-text" type="email" id="rumble_intake_notification_email" name="<?php echo esc_attr(RUMBLE_ADMIN_SETTINGS_OPTION); ?>[intake_notification_email]" value="<?php echo esc_attr($settings['intake_notification_email']); ?>"></td></tr>
    </table>
  </section>
  <?php
}

add_action('admin_post_rumble_pricing_import', function(){
  if (!current_user_can('manage_options') || !rumble_freshbooks_current_user_is_eric()) wp_die('Permission denied.', '', ['response' => 403]);
  check_admin_referer('rumble_pricing_import');
  $settings = rumble_admin_settings();
  $url = esc_url_raw($settings['pricing_source_url'] ?? '');
  if ($url === '') wp_die('Save a Google Drive pricing PDF URL first.');
  $download_url = $url;
  if (preg_match('~/file/d/([^/]+)~', $url, $match)) {
    $download_url = 'https://drive.usercontent.google.com/download?id='.rawurlencode($match[1]).'&export=download&confirm=t';
  }
  $response = wp_remote_head($download_url, ['timeout' => 20, 'redirection' => 3]);
  if (is_wp_error($response)) {
    $settings['pricing_source_status'] = 'Import failed: '.$response->get_error_message();
  } else {
    $code = (int) wp_remote_retrieve_response_code($response);
    $type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
    $settings['pricing_source_name'] = basename((string) wp_parse_url($url, PHP_URL_PATH)) ?: 'Google Drive pricing source';
    $settings['pricing_source_version'] = gmdate('Y-m-d');
    $settings['pricing_source_imported_at'] = current_time('mysql');
    $settings['pricing_source_status'] = ($code >= 200 && $code < 400) ? 'Source reachable; review and publish manually' : 'Import failed: HTTP '.$code;
    if ($code >= 200 && $code < 400 && $type !== '' && strpos($type, 'pdf') === false) $settings['pricing_source_status'] .= ' (Drive returned '.$type.')';
  }
  $source_record = [];
  foreach (['pricing_source_url','pricing_source_name','pricing_source_version','pricing_source_imported_at','pricing_source_status'] as $key) {
    $source_record[$key] = $settings[$key] ?? '';
  }
  update_option(RUMBLE_PRICING_SOURCE_OPTION, $source_record, false);
  wp_safe_redirect(add_query_arg(['page' => 'rumble-freshbooks-auth', 'rumble_pricing_imported' => '1'], admin_url('admin.php')));
  exit;
});
