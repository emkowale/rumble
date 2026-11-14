<?php
if (!defined('ABSPATH')) exit;

function rumble_sms_normalize_phone($phone): string {
  $phone = preg_replace('/\D+/', '', (string) $phone);
  if (strlen($phone) === 10) $phone = '1'.$phone;
  return preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $phone) ? '+'.$phone : '';
}

function rumble_sms_consent_checkout_field($checkout){
  if (!function_exists('woocommerce_form_field')) return;
  woocommerce_form_field('rumble_sms_consent', [
    'type' => 'checkbox',
    'class' => ['form-row-wide'],
    'label' => 'I agree to receive operational order and pickup text updates from The Bear Traxs at the mobile number above. Message frequency varies. Message and data rates may apply. Reply STOP to cancel and HELP for help.',
    'required' => false,
  ], $checkout->get_value('rumble_sms_consent'));
  woocommerce_form_field('rumble_email_consent', ['type'=>'checkbox', 'class'=>['form-row-wide'], 'label'=>'Email me order status updates from The Bear Traxs.', 'required'=>false], $checkout->get_value('rumble_email_consent'));
}
add_action('woocommerce_after_order_notes', 'rumble_sms_consent_checkout_field');

function rumble_sms_consent_save($order, $data){
  if (!empty($_POST['rumble_email_consent']) && is_email($data['billing_email'] ?? '')) {
    $order->update_meta_data('_rumble_email_consent', 'yes');
    $order->update_meta_data('_rumble_email_consent_address', strtolower(sanitize_email($data['billing_email'])));
    $order->update_meta_data('_rumble_email_consent_at', gmdate('c'));
  }
  if (empty($_POST['rumble_sms_consent'])) return;
  $phone = rumble_sms_normalize_phone($data['billing_phone'] ?? '');
  if ($phone === '') return;
  $order->update_meta_data('_rumble_sms_consent', 'yes');
  $order->update_meta_data('_rumble_sms_consent_phone', $phone);
  $order->update_meta_data('_rumble_sms_consent_at', gmdate('c'));
}
add_action('woocommerce_checkout_create_order', 'rumble_sms_consent_save', 10, 2);

function rumble_order_has_sms_consent($order){
  if (!$order instanceof WC_Order) return false;
  $consented = $order->get_meta('_rumble_sms_consent') === 'yes';
  $saved_phone = (string) $order->get_meta('_rumble_sms_consent_phone');
  $current_phone = rumble_sms_normalize_phone($order->get_billing_phone());
  return $consented && $current_phone !== '' && hash_equals($current_phone, $saved_phone);
}

function rumble_record_order_sms_consent(WC_Order $order, $phone) {
  $phone = rumble_sms_normalize_phone($phone);
  if ($phone === '') return new WP_Error('sms_phone', 'Enter a valid US or Canadian mobile number to opt in to text updates.');
  if ($order->get_meta('_rumble_sms_consent') === 'yes' && hash_equals((string) $order->get_meta('_rumble_sms_consent_phone'), $phone)) return true;

  $consented_at = current_time('mysql');
  $order->update_meta_data('_rumble_sms_consent', 'yes');
  $order->update_meta_data('_rumble_sms_consent_phone', $phone);
  $order->update_meta_data('_rumble_sms_consent_at', $consented_at);
  if (function_exists('rumble_accept_append_private_note')) {
    rumble_accept_append_private_note($order, '['.$consented_at.'] Client opted in to operational order and pickup text updates at '.$phone.'.');
  }
  $order->save();
  $order->add_order_note('Client opted in to operational order and pickup text updates through Rumble.', false, true);
  if (function_exists('rumble_log_event')) rumble_log_event('sms_opt_in', 'Client opted in to operational order and pickup text updates.', [
    'object_type' => 'order', 'object_id' => $order->get_id(), 'allow_system' => true,
    'details' => ['phone' => $phone, 'consented_at' => $consented_at],
  ]);
  return true;
}

function rumble_render_order_sms_consent_field(WC_Order $order): void {
  rumble_render_order_email_consent_field($order);
  if (rumble_order_has_sms_consent($order)) {
    echo '<p class="rumble-alert" style="border-color:#86efac;background:#f0fdf4;color:#166534">Text updates are enabled for this order.</p>';
    return;
  }
  $phone = (string) $order->get_billing_phone();
  ?>
  <div style="padding:14px 16px;border:1px solid #d9e0e8;border-radius:8px;background:#f8fafc">
    <label style="display:block;font-weight:900"><input type="checkbox" name="rumble_sms_consent" value="1"> Send me operational order and pickup text updates.</label>
    <label style="display:block;margin-top:10px;color:#334155;font-size:14px">Mobile number <input type="tel" name="rumble_sms_phone" inputmode="tel" autocomplete="tel" value="<?php echo esc_attr($phone); ?>" style="width:100%;margin-top:5px;padding:9px;border:1px solid #94a3b8;border-radius:6px;font:inherit"></label>
    <p style="margin:10px 0 0;color:#657386;font-size:12px;line-height:1.45">Optional. Message frequency varies. Message and data rates may apply. Reply STOP to cancel and HELP for help. See our <a href="<?php echo esc_url(home_url('/terms-and-conditions/')); ?>">Terms</a> and <a href="<?php echo esc_url(home_url('/privacy-policy/')); ?>">Privacy Policy</a>.</p>
  </div>
  <?php
}

function rumble_order_has_email_consent($order): bool {
  if (!$order instanceof WC_Order) return false;
  $email = strtolower((string) $order->get_billing_email());
  return $order->get_meta('_rumble_email_consent') === 'yes' && is_email($email)
    && hash_equals((string) $order->get_meta('_rumble_email_consent_address'), $email);
}

function rumble_record_order_email_consent(WC_Order $order, $email) {
  $email = strtolower(sanitize_email($email));
  if (!is_email($email)) return new WP_Error('email_address', 'Enter a valid email address for order updates.');
  if (strtolower((string) $order->get_billing_email()) !== $email) return new WP_Error('email_address', 'Use the email address on this order. Contact The Bear Traxs to change it.');
  if (rumble_order_has_email_consent($order)) return true;
  $order->update_meta_data('_rumble_email_consent', 'yes');
  $order->update_meta_data('_rumble_email_consent_address', $email);
  $order->update_meta_data('_rumble_email_consent_at', current_time('mysql'));
  rumble_accept_append_private_note($order, '['.current_time('mysql').'] Client opted in to order status email updates.');
  $order->save();
  $order->add_order_note('Client opted in to order status email updates through Rumble.', false, true);
  return true;
}

function rumble_render_order_email_consent_field(WC_Order $order): void {
  if (rumble_order_has_email_consent($order)) {
    echo '<p class="rumble-alert">Email updates are enabled for this order.</p>';
    return;
  }
  ?>
  <div style="margin-bottom:14px;padding:14px 16px;border:1px solid #d9e0e8;border-radius:8px;background:#f8fafc">
    <label style="display:block;font-weight:900"><input type="checkbox" name="rumble_email_consent" value="1"> Email me order status updates.</label>
    <label style="display:block;margin-top:10px">Order email <input type="email" name="rumble_updates_email" autocomplete="email" value="<?php echo esc_attr($order->get_billing_email()); ?>" style="width:100%;margin-top:5px;padding:9px;border:1px solid #94a3b8;border-radius:6px;font:inherit"></label>
    <p style="font-size:12px">Optional. Updates are sent when your order moves into production or is ready for shipping, delivery, or pickup. You can turn them off from your order link.</p>
  </div>
  <?php
}
