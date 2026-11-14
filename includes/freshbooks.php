<?php
if (!defined('ABSPATH')) exit;

const RUMBLE_FB_CLIENT_ID = 'rumble_freshbooks_client_id';
const RUMBLE_FB_CLIENT_SECRET = 'rumble_freshbooks_client_secret';
const RUMBLE_FB_ACCESS_TOKEN = 'rumble_freshbooks_access_token';
const RUMBLE_FB_REFRESH_TOKEN = 'rumble_freshbooks_refresh_token';
const RUMBLE_FB_EXPIRES_AT = 'rumble_freshbooks_expires_at';
const RUMBLE_FB_ACCOUNT_ID = 'rumble_freshbooks_account_id';
const RUMBLE_FB_BUSINESS_ID = 'rumble_freshbooks_business_id';
const RUMBLE_FB_INVOICE_META = '_rumble_freshbooks_invoice_id';
const RUMBLE_FB_CLIENT_META = '_rumble_freshbooks_client_id';
const RUMBLE_FB_ATTACH_PDF_META = '_rumble_freshbooks_attach_pdf';
const RUMBLE_OPENAI_API_KEY = 'rumble_openai_api_key';
const RUMBLE_OPENAI_MODEL = 'rumble_openai_model';

add_action('admin_menu', 'rumble_register_admin_menu');
add_action('admin_init', 'rumble_register_freshbooks_settings');
add_action('admin_init', 'rumble_handle_freshbooks_oauth_callback');
add_action('wp_ajax_rumble_create_freshbooks_invoice', 'rumble_ajax_create_freshbooks_invoice');
add_action('wp_ajax_rumble_update_freshbooks_invoice', 'rumble_ajax_update_freshbooks_invoice');

function rumble_freshbooks_current_user_is_eric(){
  return current_user_can('manage_options');
}

function rumble_freshbooks_current_user_can_invoice(){
  return function_exists('rumble_current_user_has_setting')
    ? rumble_current_user_has_setting('invoice_users', ['eric', 'juan'])
    : false;
}

function rumble_register_admin_menu(){
  if (!rumble_freshbooks_current_user_is_eric()) return;

  add_menu_page(
    'Rumble Integrations',
    'Rumble',
    'manage_options',
    'rumble',
    'rumble_render_freshbooks_settings_page',
    'dashicons-clipboard',
    56
  );

  add_submenu_page(
    'rumble',
    'Rumble Integrations',
    'Integrations',
    'manage_options',
    'rumble',
    'rumble_render_freshbooks_settings_page'
  );

  add_submenu_page(
    null,
    'FreshBooks Authorization',
    'FreshBooks Authorization',
    'manage_options',
    'rumble-freshbooks-auth',
    'rumble_render_freshbooks_settings_page'
  );
}

function rumble_register_freshbooks_settings(){
  register_setting('rumble_integrations', RUMBLE_ADMIN_SETTINGS_OPTION, ['sanitize_callback' => 'rumble_admin_sanitize_settings']);
  register_setting('rumble_integrations', RUMBLE_FB_CLIENT_ID, ['sanitize_callback' => 'sanitize_text_field']);
  register_setting('rumble_integrations', RUMBLE_FB_CLIENT_SECRET, ['sanitize_callback' => 'sanitize_text_field']);
  register_setting('rumble_integrations', RUMBLE_OPENAI_API_KEY, ['sanitize_callback' => 'sanitize_text_field']);
  register_setting('rumble_integrations', RUMBLE_OPENAI_MODEL, ['sanitize_callback' => 'sanitize_text_field']);
}

function rumble_freshbooks_redirect_uri(){
  return set_url_scheme(admin_url('admin.php?page=rumble-freshbooks-auth'), 'https');
}

function rumble_freshbooks_is_connected(){
  return (bool) (get_option(RUMBLE_FB_REFRESH_TOKEN) && get_option(RUMBLE_FB_ACCOUNT_ID));
}

function rumble_openai_model_options($api_key = ''){
  $fallback = [
    'gpt-4.1-mini',
    'gpt-4.1',
    'gpt-4.1-nano',
    'gpt-4o-mini',
    'gpt-4o',
    'o4-mini',
    'o3-mini',
    'o3',
  ];
  $api_key = trim((string) $api_key);
  if ($api_key === '') return $fallback;

  $cache_key = 'rumble_openai_models_' . md5($api_key);
  $cached = get_transient($cache_key);
  if (is_array($cached) && $cached) return $cached;

  $response = wp_remote_get('https://api.openai.com/v1/models', [
    'timeout' => 10,
    'headers' => ['Authorization' => 'Bearer ' . $api_key],
  ]);
  if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) return $fallback;

  $body = json_decode((string) wp_remote_retrieve_body($response), true);
  $models = [];
  foreach ((array) ($body['data'] ?? []) as $model) {
    $id = sanitize_text_field((string) ($model['id'] ?? ''));
    if ($id === '' || (strpos($id, 'gpt-') !== 0 && !preg_match('/^o\d/', $id))) continue;
    if (preg_match('/(audio|image|realtime|transcri|tts|instruct|search)/i', $id)) continue;
    $models[] = $id;
  }
  $models = array_values(array_unique($models));
  natcasesort($models);
  $models = array_values($models);
  if (!$models) return $fallback;

  set_transient($cache_key, $models, HOUR_IN_SECONDS);
  return $models;
}

function rumble_render_freshbooks_settings_page(){
  if (!current_user_can('manage_options') || !rumble_freshbooks_current_user_is_eric()) wp_die('Permission denied.');

  $client_id = (string) get_option(RUMBLE_FB_CLIENT_ID, '');
  $client_secret = (string) get_option(RUMBLE_FB_CLIENT_SECRET, '');
  $account_id = (string) get_option(RUMBLE_FB_ACCOUNT_ID, '');
  $openai_api_key = (string) get_option(RUMBLE_OPENAI_API_KEY, '');
  $openai_model = trim((string) get_option(RUMBLE_OPENAI_MODEL, 'gpt-4.1-mini'));
  if ($openai_model === '') $openai_model = 'gpt-4.1-mini';
  $openai_models = rumble_openai_model_options($openai_api_key);
  if (!in_array($openai_model, $openai_models, true)) array_unshift($openai_models, $openai_model);
  $connected = rumble_freshbooks_is_connected();
  $redirect_uri = rumble_freshbooks_redirect_uri();
  $connect_url = '';
  $shipstation_site_url = home_url();
  $shipstation_status = function_exists('rumble_shipstation_connection_status')
    ? rumble_shipstation_connection_status()
    : [
      'connected' => false,
      'plugin_loaded' => false,
      'has_auth_key' => false,
      'auth_key' => '',
      'label' => 'Unavailable',
      'class' => 'is-missing',
      'message' => 'Rumble ShipStation helpers are not loaded.',
      'last_success' => 0,
    ];
  $shipstation_auth_key = (string) ($shipstation_status['auth_key'] ?? '');
  $shipping_provider = function_exists('rumble_shipping_provider') ? rumble_shipping_provider() : 'shipstation';

  if ($client_id && $client_secret) {
    $state = wp_create_nonce('rumble_freshbooks_oauth');
    $connect_url = add_query_arg([
      'response_type' => 'code',
      'redirect_uri' => $redirect_uri,
      'client_id' => $client_id,
      'state' => $state,
    ], 'https://auth.freshbooks.com/oauth/authorize/');
  }
  ?>
  <div class="wrap rumble-integrations-wrap">
    <h1>Rumble Integrations</h1>
    <p class="rumble-integrations-lede">Manage the outside services Rumble uses for invoicing and shipping exports.</p>

    <?php if (!empty($_GET['rumble_fb_connected'])): ?>
      <div class="notice notice-success"><p>FreshBooks connected.</p></div>
    <?php elseif (!empty($_GET['rumble_fb_error'])): ?>
      <div class="notice notice-error"><p><?php echo esc_html(wp_unslash($_GET['rumble_fb_error'])); ?></p></div>
    <?php endif; ?>

    <form method="post" action="options.php">
      <?php settings_fields('rumble_integrations'); ?>

      <?php if ($shipping_provider === 'shipstation'): ?><section class="rumble-integration-card rumble-integration-card--shipstation">
        <div class="rumble-integration-card__header">
          <div>
            <p class="rumble-integration-kicker">Shipping export</p>
            <h2>ShipStation</h2>
          </div>
          <span class="rumble-integration-status <?php echo esc_attr((string) ($shipstation_status['class'] ?? 'is-missing')); ?>">
            <?php echo esc_html((string) ($shipstation_status['label'] ?? 'Unavailable')); ?>
          </span>
        </div>
        <p class="rumble-integration-copy">Rumble uses ShipStation's WooCommerce REST connection. Pressing <strong>Export to ShipStation</strong> marks an eligible Rumble order for the next ShipStation store sync.</p>
        <p class="rumble-integration-copy"><strong>Status:</strong> <?php echo esc_html((string) ($shipstation_status['message'] ?? '')); ?>
          <?php if (!empty($shipstation_status['last_success'])): ?>
            Last successful ShipStation sync: <?php echo esc_html(date_i18n(get_option('date_format').' '.get_option('time_format'), (int) $shipstation_status['last_success'])); ?>.
          <?php endif; ?>
        </p>
        <p class="rumble-integration-note"><strong>What ShipStation needs:</strong> In ShipStation, connect or edit the WooCommerce selling channel and enter the Site URL, ShipStation Authentication Key, REST Consumer Key, and REST Consumer Secret. Generate REST keys from WooCommerce > Settings > Advanced > REST API, or use the connection details dialog shown on the ShipStation settings screen.</p>
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row">Site URL</th>
            <td>
              <input class="regular-text" value="<?php echo esc_attr($shipstation_site_url); ?>" readonly>
              <p class="description">Enter this as the store URL in ShipStation.</p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="rumble_shipstation_auth_key">ShipStation Authentication Key</label></th>
            <td>
              <input class="regular-text" id="rumble_shipstation_auth_key" name="<?php echo esc_attr(RUMBLE_SS_AUTH_KEY); ?>" value="<?php echo esc_attr($shipstation_auth_key); ?>" autocomplete="off">
              <p class="description">Use the existing key from the ShipStation connection details screen, or enter a new shared key and use the same value in ShipStation.</p>
            </td>
          </tr>
          <tr>
            <th scope="row">REST Consumer Key / Secret</th>
            <td>
              <p>Generate or view these from the ShipStation connection details dialog, or create a WooCommerce REST API key with read/write permissions.</p>
              <p class="description">For security, WooCommerce only shows the REST Consumer Secret when the key is first generated.</p>
            </td>
          </tr>
        </table>
      </section><?php endif; ?>

      <section class="rumble-integration-card rumble-integration-card--freshbooks" <?php echo rumble_admin_setting('freshbooks_enabled', 1) ? '' : 'hidden'; ?>>
        <div class="rumble-integration-card__header">
          <div>
            <p class="rumble-integration-kicker">Invoice workflow</p>
            <h2>FreshBooks</h2>
          </div>
          <span class="rumble-integration-status <?php echo $connected ? 'is-connected' : 'is-missing'; ?>">
            <?php echo $connected ? 'Connected' : 'Not connected'; ?>
          </span>
        </div>
        <p class="rumble-integration-copy">FreshBooks creates and updates invoices from Rumble orders. This section is separate from ShipStation shipping exports.</p>
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label for="rumble_freshbooks_client_id">Client ID</label></th>
            <td><input class="regular-text" id="rumble_freshbooks_client_id" name="<?php echo esc_attr(RUMBLE_FB_CLIENT_ID); ?>" value="<?php echo esc_attr($client_id); ?>" autocomplete="off"></td>
          </tr>
          <tr>
            <th scope="row"><label for="rumble_freshbooks_client_secret">Client Secret</label></th>
            <td><input class="regular-text" type="password" id="rumble_freshbooks_client_secret" name="<?php echo esc_attr(RUMBLE_FB_CLIENT_SECRET); ?>" value="<?php echo esc_attr($client_secret); ?>" autocomplete="new-password"></td>
          </tr>
          <tr>
            <th scope="row">Redirect URI</th>
            <td>
              <code><?php echo esc_html($redirect_uri); ?></code>
              <p class="description">This must exactly match one Redirect URI in the FreshBooks app.</p>
              <p class="description">Required FreshBooks app scopes: user:profile:read, user:clients:read, user:clients:write, user:invoices:read, user:invoices:write, user:uploads:read, user:uploads:write, user:online_payments:read, user:online_payments:write.</p>
            </td>
          </tr>
          <tr>
            <th scope="row">Connection</th>
            <td>
              <?php if ($connected): ?>
                <p><strong>Connected</strong><?php echo $account_id ? ' to account '.esc_html($account_id) : ''; ?>.</p>
              <?php else: ?>
                <p><strong>Not connected.</strong></p>
              <?php endif; ?>
              <?php if ($connect_url): ?>
                <p><a class="button button-secondary" href="<?php echo esc_url($connect_url); ?>">Connect FreshBooks</a></p>
              <?php else: ?>
                <p class="description">Save the Client ID and Client Secret first, then connect FreshBooks.</p>
              <?php endif; ?>
            </td>
          </tr>
        </table>
      </section>

      <section class="rumble-integration-card rumble-integration-card--openai">
        <div class="rumble-integration-card__header">
          <div>
            <p class="rumble-integration-kicker">Reporting analysis</p>
            <h2>OpenAI Data Analysis</h2>
          </div>
          <span class="rumble-integration-status <?php echo $openai_api_key !== '' ? 'is-connected' : 'is-missing'; ?>">
            <?php echo $openai_api_key !== '' ? 'Configured' : 'Not configured'; ?>
          </span>
        </div>
        <p class="rumble-integration-copy">Rumble can send reporting totals and trend data for the selected date range to OpenAI and return one human-style paragraph at the bottom of the Reporting page.</p>
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label for="rumble_openai_api_key">API Key</label></th>
            <td>
              <input class="regular-text" type="password" id="rumble_openai_api_key" name="<?php echo esc_attr(RUMBLE_OPENAI_API_KEY); ?>" value="<?php echo esc_attr($openai_api_key); ?>" autocomplete="new-password">
              <p class="description">Used only for the Reporting page AI Analysis section.</p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="rumble_openai_model">Model</label></th>
            <td>
              <select class="regular-text" id="rumble_openai_model" name="<?php echo esc_attr(RUMBLE_OPENAI_MODEL); ?>">
                <?php foreach ($openai_models as $model): ?>
                  <option value="<?php echo esc_attr($model); ?>" <?php selected($openai_model, $model); ?>><?php echo esc_html($model); ?></option>
                <?php endforeach; ?>
              </select>
              <p class="description">Choose an OpenAI model available to this API key. The list is refreshed hourly; if it cannot be loaded, common compatible models are shown.</p>
            </td>
          </tr>
        </table>
      </section>

      <?php rumble_render_admin_settings_section(); ?>

      <?php submit_button('Save Rumble Settings'); ?>
    </form>
    <?php if ($shipping_provider === 'easypost') rumble_shipping_render_settings(); ?>
  </div>
  <?php
}

function rumble_handle_freshbooks_oauth_callback(){
  if (!is_admin() || ($_GET['page'] ?? '') !== 'rumble-freshbooks-auth') return;
  if (!current_user_can('manage_options') || !rumble_freshbooks_current_user_is_eric()) return;
  if (empty($_GET['code'])) return;

  $state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
  if (!$state || !wp_verify_nonce($state, 'rumble_freshbooks_oauth')) {
    rumble_freshbooks_redirect_with_error('FreshBooks authorization state was invalid.');
  }

  $code = sanitize_text_field(wp_unslash($_GET['code']));
  $token = rumble_freshbooks_token_request([
    'grant_type' => 'authorization_code',
    'code' => $code,
  ]);
  if (is_wp_error($token)) rumble_freshbooks_redirect_with_error($token->get_error_message());

  rumble_freshbooks_store_token_response($token);
  $identity = rumble_freshbooks_api_request('GET', 'https://api.freshbooks.com/auth/api/v1/users/me', null, ['Api-Version' => 'alpha']);
  if (is_wp_error($identity)) rumble_freshbooks_redirect_with_error($identity->get_error_message());

  $account = rumble_freshbooks_account_from_identity($identity);
  if (empty($account['account_id'])) rumble_freshbooks_redirect_with_error('FreshBooks did not return an account ID for this user.');

  update_option(RUMBLE_FB_ACCOUNT_ID, $account['account_id'], false);
  update_option(RUMBLE_FB_BUSINESS_ID, $account['business_id'] ?? '', false);
  wp_safe_redirect(add_query_arg('rumble_fb_connected', '1', admin_url('admin.php?page=rumble')));
  exit;
}

function rumble_freshbooks_redirect_with_error($message){
  wp_safe_redirect(add_query_arg('rumble_fb_error', rawurlencode($message), admin_url('admin.php?page=rumble')));
  exit;
}

function rumble_freshbooks_token_request(array $body){
  $client_id = (string) get_option(RUMBLE_FB_CLIENT_ID, '');
  $client_secret = (string) get_option(RUMBLE_FB_CLIENT_SECRET, '');
  if (!$client_id || !$client_secret) return new WP_Error('rumble_fb_missing_credentials', 'FreshBooks Client ID and Client Secret are required.');

  $body = array_merge([
    'client_id' => $client_id,
    'client_secret' => $client_secret,
    'redirect_uri' => rumble_freshbooks_redirect_uri(),
  ], $body);

  $response = wp_remote_post('https://api.freshbooks.com/auth/oauth/token', [
    'timeout' => 30,
    'headers' => ['Content-Type' => 'application/json'],
    'body' => wp_json_encode($body),
  ]);
  return rumble_freshbooks_decode_response($response, 'FreshBooks token request failed.');
}

function rumble_freshbooks_store_token_response(array $token){
  if (!empty($token['access_token'])) update_option(RUMBLE_FB_ACCESS_TOKEN, (string) $token['access_token'], false);
  if (!empty($token['refresh_token'])) update_option(RUMBLE_FB_REFRESH_TOKEN, (string) $token['refresh_token'], false);
  $expires_in = isset($token['expires_in']) ? absint($token['expires_in']) : HOUR_IN_SECONDS;
  update_option(RUMBLE_FB_EXPIRES_AT, time() + max(60, $expires_in), false);
}

function rumble_freshbooks_access_token(){
  $access_token = (string) get_option(RUMBLE_FB_ACCESS_TOKEN, '');
  $expires_at = absint(get_option(RUMBLE_FB_EXPIRES_AT, 0));
  if ($access_token && $expires_at > time() + 300) return $access_token;

  $refresh_token = (string) get_option(RUMBLE_FB_REFRESH_TOKEN, '');
  if (!$refresh_token) return new WP_Error('rumble_fb_not_connected', 'FreshBooks is not connected.');

  $token = rumble_freshbooks_token_request([
    'grant_type' => 'refresh_token',
    'refresh_token' => $refresh_token,
  ]);
  if (is_wp_error($token)) return $token;

  rumble_freshbooks_store_token_response($token);
  return (string) get_option(RUMBLE_FB_ACCESS_TOKEN, '');
}

function rumble_freshbooks_api_request($method, $url, $body = null, array $extra_headers = []){
  $token = rumble_freshbooks_access_token();
  if (is_wp_error($token)) return $token;

  $args = [
    'method' => $method,
    'timeout' => 30,
    'headers' => array_merge([
      'Authorization' => 'Bearer '.$token,
      'Content-Type' => 'application/json',
    ], $extra_headers),
  ];
  if ($body !== null) $args['body'] = wp_json_encode($body);

  $response = wp_remote_request($url, $args);
  return rumble_freshbooks_decode_response($response, 'FreshBooks API request failed.');
}

function rumble_freshbooks_upload_attachment($account_id, $path, $filename = '', $mime_type = ''){
  $token = rumble_freshbooks_access_token();
  if (is_wp_error($token)) return $token;

  $path = (string) $path;
  if ($path === '' || !is_readable($path) || !is_file($path)) {
    return new WP_Error('rumble_fb_attachment_unreadable', 'FreshBooks attachment file could not be read.');
  }

  $filename = sanitize_file_name($filename !== '' ? $filename : wp_basename($path));
  if ($filename === '') $filename = 'rumble-mockup';
  $filetype = wp_check_filetype($filename);
  $mime_type = (string) ($mime_type ?: ($filetype['type'] ?? ''));
  if ($mime_type === '' && function_exists('mime_content_type')) $mime_type = (string) @mime_content_type($path);
  if ($mime_type === '') $mime_type = 'application/octet-stream';

  if (!preg_match('~^(image/(?:png|jpe?g|gif|webp|svg\+xml)|application/pdf)$~i', $mime_type)) {
    return new WP_Error('rumble_fb_attachment_type', 'FreshBooks supports invoice attachments as images or PDFs.');
  }

  $contents = @file_get_contents($path);
  if ($contents === false) return new WP_Error('rumble_fb_attachment_read_failed', 'FreshBooks attachment file could not be loaded.');

  $boundary = 'rumble-fb-'.wp_generate_password(24, false, false);
  $body = "--{$boundary}\r\n";
  $body .= 'Content-Disposition: form-data; name="content"; filename="'.$filename."\"\r\n";
  $body .= 'Content-Type: '.$mime_type."\r\n\r\n";
  $body .= $contents."\r\n";
  $body .= "--{$boundary}--\r\n";

  $response = wp_remote_post('https://api.freshbooks.com/uploads/account/'.rawurlencode($account_id).'/attachments', [
    'timeout' => 60,
    'headers' => [
      'Authorization' => 'Bearer '.$token,
      'Content-Type' => 'multipart/form-data; boundary='.$boundary,
    ],
    'body' => $body,
  ]);
  $decoded = rumble_freshbooks_decode_response($response, 'FreshBooks attachment upload failed.');
  if (is_wp_error($decoded)) return $decoded;

  $attachment = $decoded['attachment'] ?? [];
  $jwt = (string) ($attachment['jwt'] ?? $attachment['public_id'] ?? '');
  $media_type = (string) ($attachment['media_type'] ?? $mime_type);
  if ($jwt === '') return new WP_Error('rumble_fb_attachment_missing_jwt', 'FreshBooks uploaded an attachment but did not return an attachment token.');

  return [
    'expenseid' => null,
    'jwt' => $jwt,
    'media_type' => $media_type,
  ];
}

function rumble_freshbooks_decode_response($response, $fallback){
  if (is_wp_error($response)) return $response;
  $code = (int) wp_remote_retrieve_response_code($response);
  $raw = (string) wp_remote_retrieve_body($response);
  $data = json_decode($raw, true);
  if ($code < 200 || $code >= 300) {
    $message = $fallback;
    if (is_array($data)) {
      $message = $data['message'] ?? $data['error_description'] ?? $data['error'] ?? $message;
      if (!empty($data['response']['errors'][0]['message'])) $message = $data['response']['errors'][0]['message'];
    }
    return new WP_Error('rumble_fb_api_error', $message, ['status' => $code, 'body' => $data ?: $raw]);
  }
  return is_array($data) ? $data : [];
}

function rumble_freshbooks_account_from_identity(array $identity){
  $response = $identity['response'] ?? $identity;
  foreach (($response['business_memberships'] ?? []) as $membership) {
    $business = $membership['business'] ?? [];
    if (!empty($business['account_id'])) {
      return [
        'account_id' => (string) $business['account_id'],
        'business_id' => isset($business['id']) ? (string) $business['id'] : '',
      ];
    }
  }
  foreach (($response['roles'] ?? []) as $role) {
    if (!empty($role['accountid'])) return ['account_id' => (string) $role['accountid'], 'business_id' => ''];
  }
  return [];
}

function rumble_ajax_create_freshbooks_invoice(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access() || !rumble_freshbooks_current_user_can_invoice()) wp_send_json_error(['message' => 'Unauthorized'], 403);
  if (function_exists('rumble_invoices_use_freshbooks') && !rumble_invoices_use_freshbooks()) wp_send_json_error(['message' => 'FreshBooks invoicing is disabled. Create a Rumble invoice instead.'], 409);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message' => 'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message' => 'Order not found.'], 404);
  if ($order->get_status() !== 'pending') wp_send_json_error(['message' => 'Only Needs Invoicing orders can create FreshBooks invoices.'], 400);

  $existing_invoice_id = (string) $order->get_meta(RUMBLE_FB_INVOICE_META);
  $order->add_order_note(
    $existing_invoice_id ? 'Finish FreshBooks Setup button pressed.' : 'Create FreshBooks Invoice button pressed.',
    false,
    true
  );

  if ($existing_invoice_id) {
    $result = rumble_finish_freshbooks_invoice_setup_for_order($order, $existing_invoice_id);
    if (is_wp_error($result)) {
      $error_data = $result->get_error_data();
      $order->add_order_note('FreshBooks invoice setup failed: '.$result->get_error_message(), false, true);
      wp_send_json_error([
        'message' => $result->get_error_message(),
        'details' => is_array($error_data) ? ($error_data['details'] ?? []) : [],
        'status' => is_array($error_data) ? ($error_data['status'] ?? null) : null,
      ], 500);
    }

    if (function_exists('rumble_log_event')) {
      rumble_log_event('freshbooks_finish_setup', 'Finished FreshBooks setup for order #'.$order->get_order_number().' invoice '.$existing_invoice_id.'.', ['object_type' => 'order', 'object_id' => $order->get_id()]);
    }
    wp_send_json_success([
      'message' => 'FreshBooks invoice setup finished. Attached '.(int) ($result['attachment_count'] ?? 0).' mockup/image file(s).',
      'invoice_id' => $existing_invoice_id,
      'attachment_count' => $result['attachment_count'] ?? 0,
      'status' => $order->get_status(),
      'status_label' => function_exists('rumble_order_status_label') ? rumble_order_status_label($order->get_status()) : wc_get_order_status_name($order->get_status()),
    ]);
  }

  $result = rumble_create_freshbooks_invoice_for_order($order);
  if (is_wp_error($result)) {
    $error_data = $result->get_error_data();
    $order->add_order_note('FreshBooks invoice failed: '.$result->get_error_message(), false, true);
    wp_send_json_error([
      'message' => $result->get_error_message(),
      'details' => is_array($error_data) ? ($error_data['details'] ?? []) : [],
      'status' => is_array($error_data) ? ($error_data['status'] ?? null) : null,
    ], 500);
  }

  if (function_exists('rumble_log_event')) {
    rumble_log_event('freshbooks_create_invoice', 'Created FreshBooks draft invoice for order #'.$order->get_order_number().' invoice '.$result['invoice_id'].'.', ['object_type' => 'order', 'object_id' => $order->get_id()]);
  }
  wp_send_json_success([
    'message' => 'FreshBooks draft invoice created. Attached '.(int) ($result['attachment_count'] ?? 0).' mockup/image file(s).',
    'invoice_id' => $result['invoice_id'],
    'attachment_count' => $result['attachment_count'] ?? 0,
    'status' => $order->get_status(),
    'status_label' => function_exists('rumble_order_status_label') ? rumble_order_status_label($order->get_status()) : wc_get_order_status_name($order->get_status()),
  ]);
}

function rumble_ajax_update_freshbooks_invoice(){
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access() || !rumble_freshbooks_current_user_can_invoice()) wp_send_json_error(['message' => 'Unauthorized'], 403);
  if (function_exists('rumble_invoices_use_freshbooks') && !rumble_invoices_use_freshbooks()) wp_send_json_error(['message' => 'FreshBooks invoicing is disabled. Update the linked order, then use Rumble invoices.'], 409);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message' => 'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order) wp_send_json_error(['message' => 'Order not found.'], 404);

  $invoice_id = (string) $order->get_meta(RUMBLE_FB_INVOICE_META);
  if (!$invoice_id) wp_send_json_error(['message' => 'This order does not have a FreshBooks invoice to update.'], 400);

  $order->add_order_note('Update FreshBooks Invoice button pressed.', false, true);
  $result = rumble_update_freshbooks_invoice_for_order($order, $invoice_id);
  if (is_wp_error($result)) {
    $error_data = $result->get_error_data();
    $order->add_order_note('FreshBooks invoice update failed: '.$result->get_error_message(), false, true);
    wp_send_json_error([
      'message' => $result->get_error_message(),
      'details' => is_array($error_data) ? ($error_data['details'] ?? []) : [],
      'status' => is_array($error_data) ? ($error_data['status'] ?? null) : null,
    ], 500);
  }

  if (function_exists('rumble_log_event')) {
    rumble_log_event('freshbooks_update_invoice', 'Updated FreshBooks invoice for order #'.$order->get_order_number().' invoice '.$invoice_id.'.', ['object_type' => 'order', 'object_id' => $order->get_id()]);
  }
  wp_send_json_success([
    'message' => 'FreshBooks invoice line items updated. Attached '.(int) ($result['attachment_count'] ?? 0).' mockup/image file(s).',
    'invoice_id' => $invoice_id,
    'line_count' => $result['line_count'],
    'attachment_count' => $result['attachment_count'] ?? 0,
  ]);
}

function rumble_create_freshbooks_invoice_for_order(WC_Order $order){
  $account_id = (string) get_option(RUMBLE_FB_ACCOUNT_ID, '');
  if (!$account_id) return new WP_Error('rumble_fb_not_connected', 'FreshBooks is not connected. Open Rumble > FreshBooks and connect the account.');

  $client = rumble_freshbooks_find_or_create_client($order, $account_id);
  if (is_wp_error($client)) return $client;

  $invoice = rumble_freshbooks_invoice_payload($order, $client);
  $attachments = rumble_freshbooks_invoice_attachments($order, $account_id);
  if (is_wp_error($attachments)) return $attachments;
  if ($attachments) $invoice['attachments'] = $attachments;
  rumble_freshbooks_note_attachment_count($order, $attachments, 'create');

  $response = rumble_freshbooks_api_request(
    'POST',
    'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/invoices/invoices',
    ['invoice' => $invoice]
  );
  if (is_wp_error($response)) return $response;

  $freshbooks_invoice = $response['response']['result']['invoice'] ?? [];
  $invoice_id = $freshbooks_invoice['invoiceid'] ?? $freshbooks_invoice['id'] ?? '';
  if (!$invoice_id) return new WP_Error('rumble_fb_invoice_missing_id', 'FreshBooks created an invoice but did not return an invoice ID.');

  $order->update_meta_data(RUMBLE_FB_INVOICE_META, (string) $invoice_id);
  if (!empty($client['id'])) $order->update_meta_data(RUMBLE_FB_CLIENT_META, (string) $client['id']);
  $order->update_meta_data(RUMBLE_FB_ATTACH_PDF_META, '1');
  $order->update_meta_data('_rumble_invoiced_at', current_time('mysql'));
  $order->update_meta_data('_rumble_invoiced_by', get_current_user_id());
  $order->save();

  $payment_options = rumble_freshbooks_enable_online_payments($account_id, $invoice_id);
  if (is_wp_error($payment_options)) return $payment_options;

  $late_fee = rumble_freshbooks_enable_late_fee($account_id, $invoice_id, $freshbooks_invoice);
  if (is_wp_error($late_fee)) return $late_fee;

  $followup = rumble_freshbooks_configure_payment_followup($order, $account_id, $invoice_id, $freshbooks_invoice);
  if (is_wp_error($followup)) return $followup;

  $order->set_status('waiting-payment');
  $attachment_note = $attachments ? ' Attached '.count($attachments).' line item mockup/image file'.(count($attachments) === 1 ? '' : 's').'.' : '';
  $order->add_order_note('FreshBooks draft invoice '.$invoice_id.' created with online payments and late fees enabled.'.$attachment_note.' Attach PDF copy when sending. Status changed to Waiting for payment.', false, true);
  $order->save();

  return ['invoice_id' => (string) $invoice_id, 'client_id' => (string) ($client['id'] ?? ''), 'attachment_count' => count($attachments)];
}

function rumble_update_freshbooks_invoice_for_order(WC_Order $order, $invoice_id){
  $account_id = (string) get_option(RUMBLE_FB_ACCOUNT_ID, '');
  if (!$account_id) return new WP_Error('rumble_fb_not_connected', 'FreshBooks is not connected. Open Rumble > FreshBooks and connect the account.');

  $attachments = rumble_freshbooks_invoice_attachments($order, $account_id);
  if (is_wp_error($attachments)) return $attachments;
  rumble_freshbooks_note_attachment_count($order, $attachments, 'update');

  $invoice = array_merge(
    rumble_freshbooks_invoice_reference_payload($order),
    [
      'terms' => rumble_freshbooks_invoice_terms($order),
      'lines' => rumble_freshbooks_invoice_lines_for_update($order),
    ]
  );
  if ($attachments) $invoice['attachments'] = $attachments;

  $response = rumble_freshbooks_api_request(
    'PUT',
    'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/invoices/invoices/'.rawurlencode($invoice_id),
    ['invoice' => $invoice]
  );
  if (is_wp_error($response)) return rumble_freshbooks_contextual_error($response, 'FreshBooks refused the invoice line item update.', [
    'Confirm the invoice is editable in FreshBooks and that the app still has user:invoices:write.',
  ]);

  $freshbooks_invoice = $response['response']['result']['invoice'] ?? [];
  $followup = rumble_freshbooks_configure_payment_followup($order, $account_id, $invoice_id, $freshbooks_invoice);
  if (is_wp_error($followup)) return $followup;

  $attachment_note = $attachments ? ' and '.count($attachments).' line item mockup/image attachment'.(count($attachments) === 1 ? '' : 's') : '';
  $order->add_order_note('FreshBooks invoice '.$invoice_id.' reference, notes, line items'.$attachment_note.' updated from current Rumble order.', false, true);
  return ['invoice_id' => (string) $invoice_id, 'line_count' => count($invoice['lines']), 'attachment_count' => count($attachments)];
}

function rumble_finish_freshbooks_invoice_setup_for_order(WC_Order $order, $invoice_id){
  $account_id = (string) get_option(RUMBLE_FB_ACCOUNT_ID, '');
  if (!$account_id) return new WP_Error('rumble_fb_not_connected', 'FreshBooks is not connected. Open Rumble > FreshBooks and connect the account.');

  $attachments = rumble_freshbooks_invoice_attachments($order, $account_id);
  if (is_wp_error($attachments)) return $attachments;
  rumble_freshbooks_note_attachment_count($order, $attachments, 'finish setup');
  if ($attachments) {
    $attachment_response = rumble_freshbooks_api_request(
      'PUT',
      'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/invoices/invoices/'.rawurlencode($invoice_id),
      ['invoice' => ['attachments' => $attachments]]
    );
    if (is_wp_error($attachment_response)) return rumble_freshbooks_contextual_error($attachment_response, 'FreshBooks refused the invoice mockup/image attachments.', [
      'Confirm the invoice is editable in FreshBooks and that the app still has user:invoices:write, user:uploads:read, and user:uploads:write.',
    ]);
  }

  $payment_options = rumble_freshbooks_enable_online_payments($account_id, $invoice_id);
  if (is_wp_error($payment_options)) return $payment_options;

  $late_fee = rumble_freshbooks_enable_late_fee($account_id, $invoice_id, []);
  if (is_wp_error($late_fee)) return $late_fee;

  $followup = rumble_freshbooks_configure_payment_followup($order, $account_id, $invoice_id);
  if (is_wp_error($followup)) return $followup;

  $order->update_meta_data(RUMBLE_FB_ATTACH_PDF_META, '1');
  $order->update_meta_data('_rumble_invoiced_at', current_time('mysql'));
  $order->update_meta_data('_rumble_invoiced_by', get_current_user_id());
  $order->set_status('waiting-payment');
  $attachment_note = $attachments ? ' Attached '.count($attachments).' line item mockup/image file'.(count($attachments) === 1 ? '' : 's').'.' : '';
  $order->add_order_note('FreshBooks draft invoice '.$invoice_id.' setup finished with online payments and late fees enabled.'.$attachment_note.' Attach PDF copy when sending. Status changed to Waiting for payment.', false, true);
  $order->save();

  return ['invoice_id' => (string) $invoice_id, 'attachment_count' => count($attachments)];
}

function rumble_freshbooks_enable_online_payments($account_id, $invoice_id){
  $defaults = rumble_freshbooks_api_request(
    'GET',
    'https://api.freshbooks.com/payments/account/'.rawurlencode($account_id).'/payment_options?entity_type=invoice'
  );
  if (is_wp_error($defaults)) return rumble_freshbooks_contextual_error($defaults, 'FreshBooks refused the online payment lookup.', [
    'If the status is 403 Forbidden, add user:online_payments:read and user:online_payments:write to the FreshBooks app, then reconnect FreshBooks from WP Admin > Rumble.',
  ]);

  $payment_options = $defaults['payment_options'] ?? [];
  $gateway = (string) ($payment_options['gateway_name'] ?? '');
  if (!$gateway) return new WP_Error('rumble_fb_no_payment_gateway', 'FreshBooks has no default online payment gateway configured for invoices.');

  $payload = [
    'gateway_name' => $gateway,
    'entity_id' => (int) $invoice_id,
    'entity_type' => 'invoice',
    'has_credit_card' => true,
    'has_ach_transfer' => true,
    'has_bacs_debit' => true,
    'has_sepa_debit' => true,
    'has_paypal_smart_checkout' => true,
    'allow_partial_payments' => true,
  ];

  $response = rumble_freshbooks_api_request(
    'POST',
    'https://api.freshbooks.com/payments/account/'.rawurlencode($account_id).'/invoice/'.rawurlencode($invoice_id).'/payment_options',
    $payload
  );
  if (is_wp_error($response)) return rumble_freshbooks_contextual_error($response, 'FreshBooks refused the online payment setup.', [
    'If the status is 403 Forbidden, add user:online_payments:read and user:online_payments:write to the FreshBooks app, then reconnect FreshBooks from WP Admin > Rumble.',
    'Also confirm online payments are enabled inside FreshBooks for this account.',
  ]);
  return $response;
}

function rumble_freshbooks_enable_late_fee($account_id, $invoice_id, array $freshbooks_invoice){
  $late_fee = isset($freshbooks_invoice['late_fee']) && is_array($freshbooks_invoice['late_fee'])
    ? $freshbooks_invoice['late_fee']
    : [];

  $late_fee = array_merge(rumble_freshbooks_default_late_fee(), $late_fee);
  $late_fee['enabled'] = true;

  $response = rumble_freshbooks_api_request(
    'PUT',
    'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/invoices/invoices/'.rawurlencode($invoice_id),
    ['invoice' => ['late_fee' => $late_fee]]
  );
  if (is_wp_error($response)) return rumble_freshbooks_contextual_error($response, 'FreshBooks refused the late fee setup.', [
    'Confirm the FreshBooks app still has user:invoices:write and reconnect FreshBooks if scopes changed.',
  ]);
  return $response;
}

function rumble_freshbooks_payment_reminders(){
  return [
    [
      'position' => 1,
      'delay' => -5,
      'enabled' => true,
      'body' => 'A friendly heads-up that this invoice is due in five days. You can view and pay it using the invoice link. If you have any questions or need anything from us for approval, please reply and let us know.',
    ],
    [
      'position' => 2,
      'delay' => 3,
      'enabled' => true,
      'body' => 'This invoice is now three days overdue. Please use the invoice link to make payment. If payment is already on the way, thank you and please disregard this reminder. If anything is blocking payment, please reply so we can help.',
    ],
    [
      'position' => 3,
      'delay' => 10,
      'enabled' => true,
      'body' => 'This invoice is now ten days overdue. Please arrange payment or reply with the date payment will be made. If there is a question, missing purchase order, or other approval issue, please let us know so it can be resolved.',
    ],
  ];
}

function rumble_freshbooks_configure_payment_followup(WC_Order $order, $account_id, $invoice_id, array $freshbooks_invoice = []){
  $response = rumble_freshbooks_api_request(
    'PUT',
    'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/invoices/invoices/'.rawurlencode($invoice_id),
    ['invoice' => ['late_reminders' => rumble_freshbooks_payment_reminders()]]
  );
  if (is_wp_error($response)) return rumble_freshbooks_contextual_error($response, 'FreshBooks refused the payment reminder schedule.', [
    'Confirm the FreshBooks app still has user:invoices:write.',
  ]);

  $updated_invoice = $response['response']['result']['invoice'] ?? [];
  $invoice = array_merge($freshbooks_invoice, is_array($updated_invoice) ? $updated_invoice : []);
  $due_date = rumble_clean($invoice['due_date'] ?? '');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due_date)) {
    $lookup = rumble_freshbooks_api_request(
      'GET',
      'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/invoices/invoices/'.rawurlencode($invoice_id)
    );
    if (is_wp_error($lookup)) return rumble_freshbooks_contextual_error($lookup, 'FreshBooks reminders were saved, but the invoice due date could not be loaded.');
    $loaded_invoice = $lookup['response']['result']['invoice'] ?? [];
    $due_date = rumble_clean($loaded_invoice['due_date'] ?? '');
  }
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due_date)) {
    return new WP_Error('rumble_fb_missing_due_date', 'FreshBooks reminders were saved, but FreshBooks did not return an invoice due date.');
  }

  $order->update_meta_data('_rumble_freshbooks_due_date', $due_date);
  rumble_freshbooks_schedule_payment_tasks($order, $due_date, $invoice_id);
  $order->add_order_note('FreshBooks payment reminders set for 5 days before due, 3 days overdue, and 10 days overdue. Rumble follow-up tasks scheduled for 14 and 30 days overdue.', false, true);
  $order->save();

  return ['due_date' => $due_date, 'reminder_count' => 3, 'task_count' => 2];
}

function rumble_freshbooks_schedule_payment_tasks(WC_Order $order, $due_date, $invoice_id){
  $timezone = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone(wp_timezone_string() ?: 'UTC');
  $due = DateTimeImmutable::createFromFormat('!Y-m-d', $due_date, $timezone);
  if (!$due instanceof DateTimeImmutable) return;

  $employee = function_exists('rumble_setting_employee_name') ? rumble_setting_employee_name('invoice_assignee', 'Eric') : 'Eric';
  $definitions = [
    'freshbooks_payment_call' => [
      'days' => 14,
      'task' => 'Call client about overdue FreshBooks invoice',
      'notes' => 'Invoice '.$invoice_id.' is 14 days overdue. Check FreshBooks first. If unpaid, call the client, confirm they received the invoice, ask whether anything is blocking approval, and record the promised payment date.',
    ],
    'freshbooks_payment_final' => [
      'days' => 30,
      'task' => 'Review final notice for overdue FreshBooks invoice',
      'notes' => 'Invoice '.$invoice_id.' is 30 days overdue. Check FreshBooks first. If unpaid, decide whether to send a final notice with a 7–10 day deadline, offer a payment plan, pause work, or escalate.',
    ],
  ];

  $tasks = function_exists('rumble_order_todo_tasks') ? rumble_order_todo_tasks($order) : [];
  foreach ($definitions as $automation_key => $definition) {
    $available_at = $due->modify('+'.(int) $definition['days'].' days')->setTime(8, 0)->format('Y-m-d H:i:s');
    $found = false;
    foreach ($tasks as &$task) {
      if (($task['automation_key'] ?? '') !== $automation_key) continue;
      $found = true;
      if (!empty($task['completed_at'])) break;
      $task['employee'] = rumble_clean($employee);
      $task['task'] = $definition['task'];
      $task['notes'] = $definition['notes'];
      $task['available_at'] = $available_at;
      break;
    }
    unset($task);
    if ($found) continue;

    $tasks[] = [
      'id' => function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('todo_', true),
      'employee' => rumble_clean($employee),
      'task' => $definition['task'],
      'notes' => $definition['notes'],
      'created_at' => current_time('mysql'),
      'created_by' => 'FreshBooks Automation',
      'available_at' => $available_at,
      'automation_key' => $automation_key,
      'completed_at' => '',
      'completed_by' => '',
    ];
  }

  $order->update_meta_data('_rumble_todo_tasks', wp_json_encode($tasks));
}

function rumble_freshbooks_contextual_error(WP_Error $error, $message, array $details = []){
  $data = $error->get_error_data();
  $status = is_array($data) ? ($data['status'] ?? null) : null;
  $freshbooks_message = $error->get_error_message();
  $combined_details = [];

  if ($status) $combined_details[] = 'FreshBooks HTTP status: '.$status;
  if ($freshbooks_message && $freshbooks_message !== $message) $combined_details[] = 'FreshBooks response: '.$freshbooks_message;
  foreach ($details as $detail) $combined_details[] = $detail;

  return new WP_Error('rumble_fb_contextual_error', $message, [
    'status' => $status,
    'details' => $combined_details,
    'freshbooks' => is_array($data) ? ($data['body'] ?? null) : null,
  ]);
}

function rumble_freshbooks_find_or_create_client(WC_Order $order, $account_id){
  $email = sanitize_email($order->get_billing_email());
  if ($email) {
    $url = add_query_arg('search[email]', $email, 'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/users/clients');
    $response = rumble_freshbooks_api_request('GET', $url);
    if (is_wp_error($response)) return $response;
    $clients = $response['response']['result']['clients'] ?? [];
    foreach ($clients as $client) {
      if (strcasecmp((string) ($client['email'] ?? ''), $email) === 0) return $client;
    }
  }

  $payload = rumble_freshbooks_client_payload($order);
  $response = rumble_freshbooks_api_request(
    'POST',
    'https://api.freshbooks.com/accounting/account/'.rawurlencode($account_id).'/users/clients',
    ['client' => $payload]
  );
  if (is_wp_error($response)) return $response;

  $client = $response['response']['result']['client'] ?? [];
  if (empty($client['id'])) return new WP_Error('rumble_fb_client_missing_id', 'FreshBooks created a client but did not return a client ID.');
  return $client;
}

function rumble_freshbooks_client_payload(WC_Order $order){
  $company = rumble_clean($order->get_billing_company());
  $first = rumble_clean($order->get_billing_first_name());
  $last = rumble_clean($order->get_billing_last_name());
  if (!$company && (!$first || !$last)) {
    $company = 'Rumble Order '.$order->get_order_number();
  }
  return [
    'fname' => $first,
    'lname' => $last,
    'email' => sanitize_email($order->get_billing_email()),
    'organization' => $company,
    'bus_phone' => rumble_clean($order->get_billing_phone()),
    'p_street' => rumble_clean($order->get_billing_address_1()),
    'p_street2' => rumble_clean($order->get_billing_address_2()),
    'p_city' => rumble_clean($order->get_billing_city()),
    'p_province' => rumble_clean($order->get_billing_state()),
    'p_code' => rumble_clean($order->get_billing_postcode()),
    'p_country' => rumble_freshbooks_country_name($order->get_billing_country()),
    's_street' => rumble_clean($order->get_shipping_address_1()),
    's_street2' => rumble_clean($order->get_shipping_address_2()),
    's_city' => rumble_clean($order->get_shipping_city()),
    's_province' => rumble_clean($order->get_shipping_state()),
    's_code' => rumble_clean($order->get_shipping_postcode()),
    's_country' => rumble_freshbooks_country_name($order->get_shipping_country()),
    'currency_code' => $order->get_currency() ?: 'USD',
    'language' => 'en',
  ];
}

function rumble_freshbooks_invoice_attachments(WC_Order $order, $account_id){
  $sources = rumble_freshbooks_order_art_sources($order);
  $attachments = [];
  $temporary_files = [];

  foreach ($sources as $source) {
    $file = rumble_freshbooks_attachment_file_from_source($source);
    if (is_wp_error($file)) {
      if (in_array($file->get_error_code(), ['rumble_fb_attachment_remote_unavailable', 'rumble_fb_attachment_remote_type'], true)) continue;
      return $file;
    }
    if (empty($file['path'])) continue;
    if (!empty($file['temporary'])) $temporary_files[] = (string) $file['path'];

    $attachment = rumble_freshbooks_upload_attachment(
      $account_id,
      (string) $file['path'],
      (string) ($file['filename'] ?? ''),
      (string) ($file['mime_type'] ?? '')
    );
    if (is_wp_error($attachment)) {
      foreach ($temporary_files as $temporary_file) @unlink($temporary_file);
      if ($attachment->get_error_code() === 'rumble_fb_attachment_type') continue;
      return rumble_freshbooks_contextual_error($attachment, 'FreshBooks refused a line item mockup/image attachment.', [
        'Confirm the FreshBooks app has user:uploads:read and user:uploads:write, then reconnect FreshBooks from WP Admin > Rumble if scopes changed.',
      ]);
    }
    $attachments[] = $attachment;
  }

  foreach ($temporary_files as $temporary_file) @unlink($temporary_file);
  return $attachments;
}

function rumble_freshbooks_note_attachment_count(WC_Order $order, array $attachments, $action){
  $count = count($attachments);
  $order->add_order_note(
    'FreshBooks invoice '.$action.' prepared '.$count.' mockup/image attachment'.($count === 1 ? '' : 's').'.',
    false,
    true
  );
}

function rumble_freshbooks_order_art_sources(WC_Order $order){
  $sources = [];

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (!empty($payload['items']) && is_array($payload['items'])) {
    foreach ($payload['items'] as $raw_item) {
      if (!is_array($raw_item)) continue;
      $sources = array_merge($sources, rumble_freshbooks_normalize_art_sources($raw_item['art_links'] ?? ''));
    }
  }

  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    $sources = array_merge($sources, rumble_freshbooks_item_art_sources($item));
  }

  $unique = [];
  foreach ($sources as $source) {
    $url = esc_url_raw(trim((string) ($source['url'] ?? '')));
    $attachment_id = absint($source['attachment_id'] ?? 0);
    $drive_id = sanitize_text_field((string) ($source['drive_id'] ?? ''));
    if ($url === '' && !$attachment_id && $drive_id === '') continue;
    $key = $attachment_id ? 'attachment:'.$attachment_id : ($drive_id ? 'drive:'.$drive_id : $url);
    $unique[$key] = [
      'url' => $url,
      'attachment_id' => $attachment_id,
      'drive_id' => $drive_id,
      'type' => sanitize_key((string) ($source['type'] ?? 'file')),
    ];
  }

  return array_values($unique);
}

function rumble_freshbooks_item_art_sources(WC_Order_Item_Product $item){
  $sources = [];
  foreach (['_rumble_art_links', 'Art Links', 'art_links'] as $key) {
    $raw = $item->get_meta($key, true);
    if ($raw === '') continue;
    $sources = array_merge($sources, rumble_freshbooks_normalize_art_sources($raw));
  }

  if (function_exists('rumble_wc_bridge_art_links')) {
    $bridge_links = rumble_wc_bridge_art_links($item);
    if (is_array($bridge_links)) $sources = array_merge($sources, rumble_freshbooks_normalize_art_sources($bridge_links));
  }

  foreach (['_sunstreaker_mockup_svg_url', '_sunstreaker_mockup_png_url', 'mockup_url', 'Mockup', '_mockup_image_url', '_frenzy_rendered_image_url', '_sunstreaker_preview_image_url', 'Variation Image URL', 'Product Image', 'product_image_full'] as $key) {
    $sources = array_merge($sources, rumble_freshbooks_urls_from_text((string) $item->get_meta($key, true)));
  }

  $unique = [];
  foreach ($sources as $source) {
    $url = esc_url_raw(trim((string) ($source['url'] ?? '')));
    $attachment_id = absint($source['attachment_id'] ?? 0);
    $drive_id = sanitize_text_field((string) ($source['drive_id'] ?? ''));
    if ($url === '' && !$attachment_id && $drive_id === '') continue;
    $unique[$attachment_id ? 'attachment:'.$attachment_id : ($drive_id ? 'drive:'.$drive_id : $url)] = [
      'url' => $url,
      'attachment_id' => $attachment_id,
      'drive_id' => $drive_id,
      'type' => sanitize_key((string) ($source['type'] ?? 'file')),
    ];
  }

  return array_values($unique);
}

function rumble_freshbooks_normalize_art_sources($raw){
  if (is_string($raw)) {
    $decoded = json_decode(stripslashes($raw), true);
    $raw = is_array($decoded) ? $decoded : preg_split('/[\r\n,]+/', $raw);
  }
  if (!is_array($raw)) return [];

  $sources = [];
  foreach ($raw as $item) {
    if (is_array($item)) {
      $url = esc_url_raw(trim((string) ($item['url'] ?? '')));
      $attachment_id = absint($item['attachment_id'] ?? 0);
      $drive_id = sanitize_text_field((string) ($item['drive_id'] ?? ''));
      $type = sanitize_key((string) ($item['type'] ?? 'file'));
      if ($url === '' && !empty($item['href'])) $url = esc_url_raw(trim((string) $item['href']));
    } else {
      $url = trim((string) $item);
      $attachment_id = 0;
      $drive_id = '';
      $type = 'file';
    }
    if ($attachment_id || $drive_id !== '') {
      $sources[] = ['url' => esc_url_raw($url), 'attachment_id' => $attachment_id, 'drive_id' => $drive_id, 'type' => $type];
    }
    foreach (rumble_freshbooks_urls_from_text($url) as $source) {
      if ($drive_id !== '') $source['drive_id'] = $drive_id;
      if ($type !== '') $source['type'] = $type;
      $sources[] = $source;
    }
  }

  return $sources;
}

function rumble_freshbooks_urls_from_text($value){
  $value = trim(wp_strip_all_tags(html_entity_decode((string) $value, ENT_QUOTES)));
  if ($value === '') return [];

  $urls = [];
  if (preg_match_all('~https?://[^\s"\'<>]+~i', $value, $matches)) {
    foreach ($matches[0] as $url) {
      $url = esc_url_raw(rtrim($url, ".,);]"));
      if ($url !== '') $urls[$url] = ['url' => $url, 'attachment_id' => 0];
    }
  } else {
    $url = esc_url_raw($value);
    if ($url !== '') $urls[$url] = ['url' => $url, 'attachment_id' => 0];
  }

  return array_values($urls);
}

function rumble_freshbooks_attachment_file_from_source(array $source){
  $attachment_id = absint($source['attachment_id'] ?? 0);
  if ($attachment_id) {
    $path = (string) get_attached_file($attachment_id);
    if ($path !== '' && is_readable($path) && is_file($path)) {
      return [
        'path' => $path,
        'filename' => wp_basename($path),
        'mime_type' => get_post_mime_type($attachment_id) ?: '',
        'temporary' => false,
      ];
    }
  }

  $url = esc_url_raw(trim((string) ($source['url'] ?? '')));
  $local_path = rumble_freshbooks_local_path_from_url($url);
  if ($local_path !== '' && is_readable($local_path) && is_file($local_path)) {
    return [
      'path' => $local_path,
      'filename' => wp_basename($local_path),
      'mime_type' => '',
      'temporary' => false,
    ];
  }

  return rumble_freshbooks_download_remote_attachment($source);
}

function rumble_freshbooks_download_remote_attachment(array $source){
  $url = esc_url_raw(trim((string) ($source['url'] ?? '')));
  $drive_id = sanitize_text_field((string) ($source['drive_id'] ?? ''));
  if ($drive_id !== '' && (string) ($source['type'] ?? 'file') !== 'folder') {
    $url = 'https://drive.google.com/uc?export=download&id='.rawurlencode($drive_id);
  }
  if ($url === '') return new WP_Error('rumble_fb_attachment_remote_unavailable', 'No remote DESIGN image URL was available.');

  $response = wp_remote_get($url, [
    'timeout' => 30,
    'redirection' => 5,
    'headers' => ['Accept' => 'image/*,application/pdf;q=0.9,*/*;q=0.1'],
  ]);
  if (is_wp_error($response)) return new WP_Error('rumble_fb_attachment_remote_unavailable', $response->get_error_message());

  $code = (int) wp_remote_retrieve_response_code($response);
  if ($code < 200 || $code >= 300) return new WP_Error('rumble_fb_attachment_remote_unavailable', 'Remote DESIGN image could not be downloaded.');

  $body = wp_remote_retrieve_body($response);
  if ($body === '') return new WP_Error('rumble_fb_attachment_remote_unavailable', 'Remote DESIGN image was empty.');

  $content_type = (string) wp_remote_retrieve_header($response, 'content-type');
  $content_type = trim((string) strtok($content_type, ';'));
  if (!preg_match('~^(image/(?:png|jpe?g|gif|webp|svg\+xml)|application/pdf)$~i', $content_type)) {
    return new WP_Error('rumble_fb_attachment_remote_type', 'Remote DESIGN URL did not return an image or PDF.');
  }

  $path = (string) wp_parse_url($url, PHP_URL_PATH);
  $filename = sanitize_file_name(wp_basename($path));
  if ($filename === '' || strpos($filename, '.') === false) {
    $extensions = [
      'image/png' => 'png',
      'image/jpeg' => 'jpg',
      'image/jpg' => 'jpg',
      'image/gif' => 'gif',
      'image/webp' => 'webp',
      'image/svg+xml' => 'svg',
      'application/pdf' => 'pdf',
    ];
    $filename = 'rumble-art-'.wp_generate_password(8, false, false).'.'.($extensions[strtolower($content_type)] ?? 'png');
  }

  $temporary = wp_tempnam($filename);
  if (!$temporary) return new WP_Error('rumble_fb_attachment_remote_unavailable', 'Could not create a temporary DESIGN image file.');
  if (@file_put_contents($temporary, $body) === false) {
    @unlink($temporary);
    return new WP_Error('rumble_fb_attachment_remote_unavailable', 'Could not save a temporary DESIGN image file.');
  }

  return [
    'path' => $temporary,
    'filename' => $filename,
    'mime_type' => $content_type,
    'temporary' => true,
  ];
}

function rumble_freshbooks_local_path_from_url($url){
  $url = esc_url_raw(trim((string) $url));
  if ($url === '') return '';

  $attachment_id = attachment_url_to_postid($url);
  if ($attachment_id) {
    $path = (string) get_attached_file($attachment_id);
    if ($path !== '') return $path;
  }

  $uploads = wp_upload_dir();
  if (empty($uploads['baseurl']) || empty($uploads['basedir'])) return '';

  $url_parts = wp_parse_url($url);
  $base_parts = wp_parse_url((string) $uploads['baseurl']);
  if (empty($url_parts['host']) || empty($base_parts['host'])) return '';
  if (strcasecmp((string) $url_parts['host'], (string) $base_parts['host']) !== 0) return '';

  $url_path = rawurldecode((string) ($url_parts['path'] ?? ''));
  $base_path = rawurldecode(rtrim((string) ($base_parts['path'] ?? ''), '/'));
  if ($url_path === '' || $base_path === '' || strpos($url_path, $base_path.'/') !== 0) return '';

  $relative = ltrim(substr($url_path, strlen($base_path)), '/');
  if ($relative === '' || strpos($relative, '..') !== false) return '';

  $candidate = trailingslashit((string) $uploads['basedir']).$relative;
  $base_real = realpath((string) $uploads['basedir']);
  $candidate_real = realpath($candidate);
  if (!$base_real || !$candidate_real || strpos($candidate_real, $base_real.DIRECTORY_SEPARATOR) !== 0) return '';

  return $candidate_real;
}

function rumble_freshbooks_invoice_payload(WC_Order $order, array $client){
  $created = $order->get_date_created();
  $billing_country = rumble_freshbooks_country_name($order->get_billing_country());
  return array_merge([
    'customerid' => (string) $client['id'],
    'create_date' => $created ? $created->date_i18n('Y-m-d') : current_time('Y-m-d'),
    'currency_code' => $order->get_currency() ?: 'USD',
    'language' => 'en',
    'fname' => rumble_clean($order->get_billing_first_name()),
    'lname' => rumble_clean($order->get_billing_last_name()),
    'organization' => rumble_clean($order->get_billing_company()),
    'street' => rumble_clean($order->get_billing_address_1()),
    'street2' => rumble_clean($order->get_billing_address_2()),
    'city' => rumble_clean($order->get_billing_city()),
    'province' => rumble_clean($order->get_billing_state()),
    'code' => rumble_clean($order->get_billing_postcode()),
    'country' => $billing_country ?: 'United States',
    'terms' => rumble_freshbooks_invoice_terms($order),
    'due_offset_days' => 30,
    'late_fee' => rumble_freshbooks_default_late_fee(),
    'lines' => rumble_freshbooks_invoice_lines($order),
  ], rumble_freshbooks_invoice_reference_payload($order));
}

function rumble_freshbooks_invoice_terms(WC_Order $order){
  $balance = (float) $order->get_total();
  if ($balance <= 200) return 'Balance is due upon receipt.';
  $deposit = rumble_freshbooks_money($balance / 2);
  $remainder = rumble_freshbooks_money($balance - $deposit);
  return sprintf(
    '50%% of the invoice amount (%s) is required immediately. The remainder of the balance (%s) is required when goods or services are received.',
    rumble_freshbooks_plain_price($deposit, $order->get_currency() ?: 'USD'),
    rumble_freshbooks_plain_price($remainder, $order->get_currency() ?: 'USD')
  );
}

function rumble_freshbooks_invoice_reference_payload(WC_Order $order){
  return [
    'po_number' => rumble_freshbooks_job_name($order),
    'notes' => 'Created from Rumble order #'.$order->get_order_number(),
  ];
}

function rumble_freshbooks_default_late_fee(){
  return [
    'compounded_taxes' => false,
    'days' => 0,
    'enabled' => true,
    'first_tax_name' => null,
    'first_tax_percent' => 0,
    'repeat' => false,
    'second_tax_name' => null,
    'second_tax_percent' => 0,
    'type' => 'percent',
    'calculation_type' => 'total',
    'value' => 10,
  ];
}

function rumble_freshbooks_invoice_lines(WC_Order $order){
  $currency = $order->get_currency() ?: 'USD';
  $job_name = rumble_freshbooks_job_name($order);
  $lines = [];

  foreach ($order->get_items('line_item') as $item) {
    if (rumble_is_separator($item)) continue;
    $qty = max(1, (float) $item->get_quantity());
    $subtotal = (float) $item->get_total();
    $line = [
      'name' => rumble_freshbooks_line_name($item),
      'description' => rumble_freshbooks_line_description($item, $job_name),
      'qty' => $qty,
      'unit_cost' => ['amount' => rumble_freshbooks_money($subtotal / $qty), 'code' => $currency],
      'amount' => ['amount' => rumble_freshbooks_money($subtotal), 'code' => $currency],
      'type' => null,
    ];
    $line = rumble_freshbooks_apply_tax($line, $subtotal, (float) $item->get_total_tax());
    $lines[] = $line;
  }

  foreach ($order->get_items('fee') as $item) {
    $subtotal = (float) $item->get_total();
    $line = [
      'name' => $item->get_name(),
      'description' => rumble_freshbooks_line_description_with_job('', $job_name),
      'qty' => 1,
      'unit_cost' => ['amount' => rumble_freshbooks_money($subtotal), 'code' => $currency],
      'amount' => ['amount' => rumble_freshbooks_money($subtotal), 'code' => $currency],
      'type' => null,
    ];
    $line = rumble_freshbooks_apply_tax($line, $subtotal, (float) $item->get_total_tax());
    $lines[] = $line;
  }

  foreach ($order->get_items('shipping') as $item) {
    $subtotal = (float) $item->get_total();
    $line = [
      'name' => $item->get_name() ?: 'Shipping',
      'description' => rumble_freshbooks_line_description_with_job('', $job_name),
      'qty' => 1,
      'unit_cost' => ['amount' => rumble_freshbooks_money($subtotal), 'code' => $currency],
      'amount' => ['amount' => rumble_freshbooks_money($subtotal), 'code' => $currency],
      'type' => null,
    ];
    $line = rumble_freshbooks_apply_tax($line, $subtotal, (float) $item->get_total_tax());
    $lines[] = $line;
  }

  return $lines ?: [[
    'name' => 'Rumble Order #'.$order->get_order_number(),
    'description' => rumble_freshbooks_line_description_with_job('', $job_name),
    'qty' => 1,
    'unit_cost' => ['amount' => rumble_freshbooks_money((float) $order->get_total()), 'code' => $currency],
    'amount' => ['amount' => rumble_freshbooks_money((float) $order->get_total()), 'code' => $currency],
    'type' => null,
  ]];
}

function rumble_freshbooks_invoice_lines_for_update(WC_Order $order){
  return array_map(function($line){
    unset($line['amount']);
    return $line;
  }, rumble_freshbooks_invoice_lines($order));
}

function rumble_freshbooks_line_name($item){
  $name = trim((string) $item->get_name());
  $decor_method = trim((string) $item->get_meta('Decor Method', true));
  if ($decor_method === '') return $name;
  if ($name === '') return $decor_method;
  if (stripos($name, $decor_method) !== false) return $name;
  return $name.' - '.$decor_method;
}

function rumble_freshbooks_job_name(WC_Order $order){
  return rumble_clean($order->get_meta('_rumble_job_name'));
}

function rumble_freshbooks_line_description($item, $job_name = ''){
  $parts = [];
  foreach (['Color', 'Sizes', 'Decor Method'] as $key) {
    $value = trim((string) $item->get_meta($key, true));
    if ($value !== '') $parts[] = $key.': '.$value;
  }
  return rumble_freshbooks_line_description_with_job(implode("\n", $parts), $job_name);
}

function rumble_freshbooks_line_description_with_job($description, $job_name){
  $description = trim((string) $description);
  $job_name = trim((string) $job_name);
  if ($job_name === '') return $description;
  return $description === '' ? $job_name : $description."\n".$job_name;
}

function rumble_freshbooks_apply_tax(array $line, $subtotal, $tax_total){
  if ($subtotal > 0 && $tax_total > 0) {
    $line['taxName1'] = 'Sales Tax';
    $line['taxAmount1'] = round(($tax_total / $subtotal) * 100, 4);
  }
  return $line;
}

function rumble_freshbooks_money($amount){
  return number_format((float) $amount, 2, '.', '');
}

function rumble_freshbooks_plain_price($amount, $currency = 'USD'){
  $price = wp_strip_all_tags(wc_price($amount, ['currency' => $currency ?: 'USD']));
  $price = html_entity_decode($price, ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $price = str_replace(["\xc2\xa0", '&nbsp;'], ' ', $price);
  return trim($price);
}

function rumble_freshbooks_country_name($country_code){
  $country_code = (string) $country_code;
  if ($country_code === '') return '';
  if (function_exists('WC') && WC()->countries) {
    $countries = WC()->countries->get_countries();
    if (isset($countries[$country_code])) return $countries[$country_code];
  }
  return $country_code === 'US' ? 'United States' : $country_code;
}

function rumble_freshbooks_invoice_url($invoice_id){
  $account_id = (string) get_option(RUMBLE_FB_ACCOUNT_ID, '');
  if (!$invoice_id || !$account_id) return '';
  return 'https://my.freshbooks.com/#/invoice/'.$invoice_id;
}
