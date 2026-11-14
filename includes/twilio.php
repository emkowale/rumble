<?php
if (!defined('ABSPATH')) exit;

function rumble_twilio_settings(): array {
  $saved = get_option('rumble_twilio', []);
  $config = array_merge(['enabled'=>0, 'account_sid'=>'', 'auth_token'=>'', 'from'=>'', 'messaging_service_sid'=>''], is_array($saved) ? $saved : []);
  foreach (['account_sid','auth_token','from','messaging_service_sid'] as $key) {
    $constant = 'RUMBLE_TWILIO_'.strtoupper($key);
    if (defined($constant)) $config[$key] = constant($constant);
  }
  return $config;
}

function rumble_twilio_configured(array $config): bool {
  return preg_match('/^AC[a-f0-9]{32}$/i', $config['account_sid'])
    && preg_match('/^[a-f0-9]{32}$/i', $config['auth_token'])
    && (preg_match('/^MG[a-f0-9]{32}$/i', $config['messaging_service_sid']) || preg_match('/^\+[1-9]\d{7,14}$/', $config['from']));
}

function rumble_twilio_sanitize($input): array {
  $old = get_option('rumble_twilio', []);
  $old = is_array($old) ? $old : [];
  if (!is_array($input)) return $old;
  $clean = ['enabled'=>empty($input['enabled']) ? 0 : 1];
  foreach (['account_sid','from','messaging_service_sid'] as $key) $clean[$key] = trim(sanitize_text_field($input[$key] ?? ''));
  // Never send the saved secret back to the browser. Blank keeps it unchanged.
  $clean['auth_token'] = trim((string) ($input['auth_token'] ?? '')) ?: ($old['auth_token'] ?? '');
  foreach (['account_sid'=>'/^AC[a-f0-9]{32}$/i', 'auth_token'=>'/^[a-f0-9]{32}$/i', 'messaging_service_sid'=>'/^MG[a-f0-9]{32}$/i', 'from'=>'/^\+[1-9]\d{7,14}$/'] as $key=>$pattern) {
    if ($clean[$key] !== '' && !preg_match($pattern, $clean[$key])) {
      add_settings_error('rumble_twilio', 'invalid_'.$key, 'Twilio: invalid '.str_replace('_', ' ', $key).'. Previous value preserved.');
      $clean[$key] = $old[$key] ?? '';
      $clean['enabled'] = 0;
    }
  }
  $effective = $clean;
  foreach (['account_sid','auth_token','from','messaging_service_sid'] as $key) {
    $constant = 'RUMBLE_TWILIO_'.strtoupper($key);
    if (defined($constant)) $effective[$key] = constant($constant);
  }
  if ($clean['enabled'] && !rumble_twilio_configured($effective)) {
    $clean['enabled'] = 0;
    add_settings_error('rumble_twilio', 'incomplete', 'Twilio needs an Account SID, Auth Token, and sender number or Messaging Service SID before text updates can be enabled.');
  }
  return $clean;
}
add_action('admin_init', function() {
  register_setting('rumble_integrations', 'rumble_twilio', ['sanitize_callback'=>'rumble_twilio_sanitize', 'show_in_rest'=>false]);
});

function rumble_twilio_send_order_update(WC_Order $order, string $body): array {
  if (!rumble_order_has_sms_consent($order)) return ['sent'=>false, 'error'=>'No current text consent.'];
  $config = rumble_twilio_settings();
  if (empty($config['enabled']) || !rumble_twilio_configured($config)) return ['sent'=>false, 'error'=>'Twilio text updates are not configured and enabled.'];
  $data = ['To'=>rumble_sms_normalize_phone($order->get_billing_phone()), 'Body'=>$body];
  if ($config['messaging_service_sid'] !== '') $data['MessagingServiceSid'] = $config['messaging_service_sid'];
  else $data['From'] = $config['from'];
  $response = wp_remote_post('https://api.twilio.com/2010-04-01/Accounts/'.$config['account_sid'].'/Messages.json', [
    'timeout'=>20, 'redirection'=>0,
    'headers'=>['Authorization'=>'Basic '.base64_encode($config['account_sid'].':'.$config['auth_token'])],
    'body'=>$data,
  ]);
  // Do not log request headers, message bodies, or raw provider error responses.
  if (is_wp_error($response)) return ['sent'=>false, 'error'=>'Could not reach Twilio; delivery is unconfirmed.'];
  $status = wp_remote_retrieve_response_code($response);
  $result = json_decode(wp_remote_retrieve_body($response), true);
  if ($status === 201 && !empty($result['sid']) && preg_match('/^SM[a-f0-9]{32}$/i', $result['sid'])) {
    return ['sent'=>true, 'sid'=>$result['sid'], 'error'=>''];
  }
  $code = absint($result['code'] ?? 0);
  if ($code === 21610) {
    $order->update_meta_data('_rumble_sms_consent', 'no');
    $order->save();
    return ['sent'=>false, 'error'=>'Recipient opted out of texts in Twilio; text consent disabled for this order.'];
  }
  return ['sent'=>false, 'error'=>'Twilio rejected the message (HTTP '.absint($status).($code ? ', code '.$code : '').').'];
}

function rumble_render_twilio_settings(): void {
  if (!current_user_can('manage_options')) return;
  rumble_enqueue_busy_assets();
  $config = rumble_twilio_settings();
  ?>
  <section class="rumble-integration-card">
    <div class="rumble-integration-card__header"><div><p class="rumble-integration-kicker">Customer updates</p><h2>Twilio Text Messages</h2></div><span class="rumble-integration-status <?php echo !empty($config['enabled']) && rumble_twilio_configured($config) ? 'is-connected' : 'is-missing'; ?>"><?php echo !empty($config['enabled']) && rumble_twilio_configured($config) ? 'Enabled' : 'Not enabled'; ?></span></div>
    <p class="rumble-integration-copy">Send brief order status updates to customers who opted into texts. Messages include the private order link. Twilio acceptance is logged on the order; it does not confirm delivery.</p>
    <table class="form-table" role="presentation">
      <tr><th scope="row">Text updates</th><td><label><input type="checkbox" name="rumble_twilio[enabled]" value="1" <?php checked(!empty($config['enabled'])); ?>> Enable Twilio order updates</label></td></tr>
      <?php foreach (['account_sid'=>'Account SID', 'auth_token'=>'Auth Token', 'from'=>'Twilio sender number', 'messaging_service_sid'=>'Messaging Service SID (optional)'] as $key=>$label): ?>
        <tr><th scope="row"><label for="rumble_twilio_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td>
          <input class="regular-text" id="rumble_twilio_<?php echo esc_attr($key); ?>" name="rumble_twilio[<?php echo esc_attr($key); ?>]" type="<?php echo $key === 'auth_token' ? 'password' : 'text'; ?>" value="<?php echo esc_attr($key === 'auth_token' ? '' : $config[$key]); ?>" autocomplete="<?php echo $key === 'auth_token' ? 'new-password' : 'off'; ?>" <?php disabled(defined('RUMBLE_TWILIO_'.strtoupper($key))); ?>>
          <?php if ($key === 'auth_token'): ?><p class="description"><?php echo $config[$key] !== '' ? 'Token saved. Leave blank to keep it.' : 'Enter the Auth Token from Twilio.'; ?></p><?php endif; ?>
          <?php if ($key === 'from'): ?><p class="description">SMS-capable Twilio number in +1XXXXXXXXXX format. A Messaging Service SID can be used instead.</p><?php endif; ?>
        </td></tr>
      <?php endforeach; ?>
    </table>
    <p class="description">Use a sender approved for your recipients. Configure STOP and HELP responses in Twilio; for a Messaging Service, enable Advanced Opt-Out. <a href="https://www.twilio.com/console" target="_blank" rel="noopener noreferrer">Open Twilio Console</a></p>
  </section>
  <?php
}
