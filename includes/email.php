<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/email-recipients.php';
require_once __DIR__ . '/design-email.php';

add_action('wp_ajax_rumble_send_order_quote', 'rumble_handle_send_order_quote');
add_action('wp_ajax_rumble_send_art_approval', 'rumble_handle_send_art_approval');

function rumble_mail_send_result(callable $callback): array {
  $error_message = '';
  $wp_mail_failed = function($error) use (&$error_message) {
    if ($error instanceof WP_Error) {
      $error_message = $error->get_error_message();
    } elseif (is_string($error) && $error !== '') {
      $error_message = $error;
    }
  };
  $phpmailer_failed = function($exception) use (&$error_message) {
    if (is_object($exception) && method_exists($exception, 'getMessage')) {
      $error_message = (string) $exception->getMessage();
    } elseif (is_string($exception) && $exception !== '') {
      $error_message = $exception;
    }
  };

  add_action('wp_mail_failed', $wp_mail_failed, 10, 1);
  add_action('phpmailer_exception_thrown', $phpmailer_failed, 10, 1);
  try {
    $sent = (bool) $callback();
  } finally {
    remove_action('wp_mail_failed', $wp_mail_failed, 10);
    remove_action('phpmailer_exception_thrown', $phpmailer_failed, 10);
  }

  if (!$sent && $error_message === '') {
    $error_message = 'WordPress did not accept the message for sending.';
  }

  return [
    'sent' => $sent,
    'error' => $error_message,
  ];
}

function rumble_handle_send_art_approval(){
  check_ajax_referer('rumble', 'nonce');
  if (!function_exists('rumble_current_user_can_access') || !rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id && function_exists('wc_get_order') ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order) wp_send_json_error(['message'=>'Order not found.'], 404);
  if ($order->get_status() !== 'art-approval') wp_send_json_error(['message'=>'Move the order to Design Approval before sending art.'], 400);
  $email = rumble_order_email_recipients($order);
  if (!$email) wp_send_json_error(['message'=>'The client needs a valid billing email before designs can be sent.'], 400);
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $items = function_exists('rumble_job_detail_items') ? rumble_job_detail_items($order, is_array($payload) ? $payload : []) : [];
  $art_count = 0;
  foreach ($items as $item) $art_count += count((array)($item['art_links'] ?? []));
  if ($art_count < 1) wp_send_json_error(['message'=>'Add design to at least one line item before sending it to the client.'], 400);

  $sent_by = function_exists('rumble_current_user_first_name') ? rumble_current_user_first_name() : '';
  $token = (string) $order->get_meta('_rumble_art_approval_token');
  if ($token === '') $token = wp_generate_password(32, false, false);

  $url = add_query_arg('rumble_art_approval', rawurlencode($token), home_url('/'));
  $result = rumble_mail_send_result(function() use ($email, $order, $url) {
    return rumble_wp_mail($email, 'Your Bear Traxs designs are ready for approval', rumble_art_approval_email_html($order, $url), ['Content-Type: text/html; charset=UTF-8']);
  });
  if (!$result['sent']) {
    $failed_at = current_time('mysql');
    $order->update_meta_data('_rumble_art_approval_token', $token);
    $order->update_meta_data('_rumble_art_approval_send_failed_at', $failed_at);
    $order->update_meta_data('_rumble_art_approval_send_error', $result['error']);
    rumble_accept_append_private_note($order, '['.$failed_at.'] Design approval email failed to '.$email.'. '.($result['error'] !== '' ? $result['error'] : 'Unknown mailer error.'));
    $order->save();
    $order->add_order_note('Design approval email failed for '.$email.'. '.($result['error'] !== '' ? $result['error'] : 'Unknown mailer error.'), false, true);
    if (function_exists('rumble_log_event')) {
      rumble_log_event('send_art_approval_failed', 'Design approval email failed for order #'.$order->get_order_number().'.', [
        'object_type'=>'order',
        'object_id'=>$order->get_id(),
        'details'=>['email'=>$email, 'error'=>$result['error'], 'failed_at'=>$failed_at],
      ]);
    }
    wp_send_json_error(['message'=>'The design approval email could not be sent. '.($result['error'] !== '' ? $result['error'] : '')], 500);
  }

  $order->update_meta_data('_rumble_art_approval_token', $token);
  $sent_at = current_time('mysql');
  $order->update_meta_data('_rumble_art_approval_sent_at', $sent_at);
  $order->update_meta_data('_rumble_art_approval_sent_by', $sent_by);
  $order->delete_meta_data('_rumble_art_approval_send_failed_at');
  $order->delete_meta_data('_rumble_art_approval_send_error');
  $order->delete_meta_data('_rumble_art_approval_checked_at');
  $order->delete_meta_data('_rumble_art_approval_decision');
  $order->delete_meta_data('_rumble_art_approval_decided_at');
  rumble_accept_append_private_note($order, '['.$sent_at.'] Design approval email sent to '.$email.'.');
  $order->save();

  $note_meta = $sent_by === '' ? [] : ['rumble_entered_by' => $sent_by];
  $order->add_order_note('Design sent to '.$email.' for client approval through Rumble.', false, true, $note_meta);
  if (function_exists('rumble_log_event')) rumble_log_event('send_art_approval', 'Sent design approval request for order #'.$order->get_order_number().'.', [
    'object_type'=>'order', 'object_id'=>$order->get_id(), 'details'=>['email'=>$email, 'sent_by'=>$sent_by],
  ]);
  wp_send_json_success([
    'message'=>'Design approval request sent to '.$email.'.',
  ]);
}

function rumble_client_notification_email_html(string $first_name, string $heading, string $message, string $button_label, string $url, string $footer): string {
  ob_start(); ?>
  <div style="margin:0;padding:24px;background:#eef2f6;color:#18212f;font-family:Arial,Helvetica,sans-serif">
    <div style="max-width:680px;margin:auto;background:#fff;border:1px solid #d9e0e8;border-radius:10px;overflow:hidden">
      <div style="padding:22px 24px;background:#0e243c;color:#fff"><h1 style="margin:0;font-size:26px"><?php echo esc_html($heading); ?></h1></div>
      <div style="padding:24px">
        <p>Hello <?php echo esc_html(trim($first_name) ?: 'there'); ?>,</p>
        <p><?php echo esc_html($message); ?></p>
        <p style="margin:22px 0"><a href="<?php echo esc_url($url); ?>" style="display:block;padding:14px;background:#174ea6;color:#fff;text-align:center;text-decoration:none;border-radius:8px;font-weight:900"><?php echo esc_html($button_label); ?></a></p>
        <p style="color:#657386;font-size:13px"><?php echo esc_html($footer); ?></p>
      </div>
    </div>
  </div>
  <?php return (string) ob_get_clean();
}

function rumble_art_approval_email_html(WC_Order $order, string $approval_url): string {
  return rumble_client_notification_email_html(
    (string) $order->get_billing_first_name(),
    'Your Bear Traxs designs are ready for approval',
    'The designs for order #'.$order->get_order_number().' are ready for your review. Please click below to approve them or request changes in Rumble.',
    'Review Designs',
    $approval_url,
    'Please submit your approval or requested changes through Rumble rather than replying to this email.'
  );
}

function rumble_art_approval_filename(array $link, array $item, int $index): string {
  $path = (string) wp_parse_url((string)($link['url'] ?? ''), PHP_URL_PATH);
  $name = rawurldecode(basename(rtrim($path, '/')));
  if ($name === '' || in_array($name, ['view', 'edit'], true) || preg_match('/^[A-Za-z0-9_-]{20,}$/', $name)) {
    $name = trim((string)($item['name'] ?? '')) ?: 'Design';
    $name .= ' — Design '.($index + 1);
  }
  return $name;
}

function rumble_art_approval_preview_html(array $link, string $title): string {
  $url = esc_url((string)($link['url'] ?? ''));
  $drive_id = sanitize_text_field((string)($link['drive_id'] ?? ''));
  $image = $drive_id !== '' && ($link['type'] ?? 'file') !== 'folder' ? 'https://drive.google.com/thumbnail?id='.rawurlencode($drive_id).'&sz=w600' : $url;
  return '<a href="'.$url.'" target="_blank" rel="noopener"><img src="'.esc_url($image).'" alt="'.esc_attr($title).'" style="display:block;max-width:100%;max-height:440px;margin:auto;border-radius:6px"></a><p style="margin:10px 0 0;text-align:center"><a href="'.$url.'" target="_blank" rel="noopener">Open full-size design</a></p>';
}

/**
 * Rumble is a production system, not the customer storefront. Status changes
 * here must never send WooCommerce transactional mail to customers or staff.
 * Deliberate quote and design messages use the Rumble mail wrapper below.
 */
function rumble_register_customer_email_guards($emails){
  static $registered = [];

  foreach ((array) $emails as $email) {
    if (!$email instanceof WC_Email || !isset($email->id)) continue;
    $hook = 'woocommerce_email_enabled_' . $email->id;
    if (isset($registered[$hook])) continue;
    add_filter($hook, 'rumble_customer_email_allowed_for_order', 100, 3);
    $registered[$hook] = true;
  }

  return $emails;
}
add_filter('woocommerce_email_classes', 'rumble_register_customer_email_guards', 100);

function rumble_customer_email_allowed_for_order($enabled, $object = null, $email = null){
  return false;
}

foreach ([
  'new_order', 'cancelled_order', 'failed_order',
  'customer_on_hold_order', 'customer_processing_order',
  'customer_completed_order', 'customer_refunded_order',
  'customer_invoice', 'customer_note', 'customer_reset_password',
  'customer_new_account',
] as $rumble_email_id) {
  add_filter('woocommerce_email_enabled_' . $rumble_email_id, 'rumble_customer_email_allowed_for_order', 100, 3);
}

function rumble_send_ready_for_pickup_customer_email($order_id, $order = null){
  // Intentionally empty. WooCommerce status transitions in Rumble do not
  // notify customers; affiliate storefronts own customer communication.
}
add_action('woocommerce_order_status_ready-pickup', 'rumble_send_ready_for_pickup_customer_email', 20, 2);

function rumble_ready_for_pickup_email_subject($subject, $order){
  if ($order instanceof WC_Order && $order->get_status() === 'ready-pickup') {
    return sprintf('Your Bear Traxs order #%s is ready for pickup', $order->get_order_number());
  }
  return $subject;
}
add_filter('woocommerce_email_subject_customer_completed_order', 'rumble_ready_for_pickup_email_subject', 20, 2);

function rumble_ready_for_pickup_email_heading($heading, $order){
  return $order instanceof WC_Order && $order->get_status() === 'ready-pickup' ? 'Your order is ready for pickup' : $heading;
}
add_filter('woocommerce_email_heading_customer_completed_order', 'rumble_ready_for_pickup_email_heading', 20, 2);

function rumble_send_quote_email($post_id, $data){
  $accept_url = add_query_arg('rumble_accept', $data['token'], home_url('/'));
  $body = rumble_client_notification_email_html(
    (string) ($data['customer']['first_name'] ?? ''),
    'Your Bear Traxs quote is ready',
    'Your quote #'.$post_id.' is ready. Please click below to review the details and accept or request changes in Rumble.',
    'View Quote',
    $accept_url,
    'Please use Rumble for questions, changes, and approval rather than replying to this email.'
  );
  $emails = rumble_email_addresses($data['customer']['emails'] ?? $data['customer']['email'] ?? '');
  return $emails && rumble_wp_mail(implode(', ', $emails), 'Your Bear Traxs quote is ready', $body, ['Content-Type: text/html; charset=UTF-8']);
}

function rumble_handle_send_order_quote(){
  check_ajax_referer('rumble', 'nonce');
  if (!function_exists('rumble_current_user_can_access') || !rumble_current_user_can_access()) wp_send_json_error(['message'=>'Unauthorized'], 403);
  if (!function_exists('wc_get_order')) wp_send_json_error(['message'=>'WooCommerce required.'], 500);

  $order_id = absint($_POST['order_id'] ?? 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if (!$order instanceof WC_Order) wp_send_json_error(['message'=>'Order not found.'], 404);

  $email = rumble_order_email_recipients($order);
  if (!$email) wp_send_json_error(['message'=>'The client needs a valid billing email before this quote can be sent.'], 400);

  if ($order->get_status() !== 'quote') {
    $order->set_status('quote');
    $order->update_meta_data('_rumble_is_quote', '1');
    $order->update_meta_data('_rumble_intake_state', 'quote');
  }

  $token = (string) $order->get_meta('_rumble_quote_accept_token');
  if ($token === '') {
    $token = wp_generate_password(32, false, false);
    $order->update_meta_data('_rumble_quote_accept_token', $token);
  }
  $entered_by = function_exists('rumble_current_user_first_name') ? rumble_current_user_first_name() : '';
  $quote_sent_by = function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name($entered_by) : rumble_clean($entered_by);
  $result = rumble_mail_send_result(function() use ($order, $token) {
    return rumble_send_order_quote_email($order, $token);
  });
  if (!$result['sent']) {
    $failed_at = current_time('mysql');
    $order->update_meta_data('_rumble_quote_accept_token', $token);
    $order->update_meta_data('_rumble_quote_send_failed_at', $failed_at);
    $order->update_meta_data('_rumble_quote_send_error', $result['error']);
    rumble_accept_append_private_note($order, '['.$failed_at.'] Quote email failed to '.$email.'. '.($result['error'] !== '' ? $result['error'] : 'Unknown mailer error.'));
    $order->save();
    $order->add_order_note('Quote email failed for '.$email.'. '.($result['error'] !== '' ? $result['error'] : 'Unknown mailer error.'), false, true);
    if (function_exists('rumble_log_event')) {
      rumble_log_event('send_quote_failed', 'Quote email failed for order #'.$order->get_order_number().'.', [
        'object_type' => 'order',
        'object_id' => $order_id,
        'details' => ['email' => $email, 'error' => $result['error'], 'failed_at' => $failed_at],
      ]);
    }
    wp_send_json_error(['message'=>'Quote email could not be sent. '.($result['error'] !== '' ? $result['error'] : '')], 500);
  }

  $sent_at = current_time('mysql');
  $order->update_meta_data('_rumble_quote_sent_at', $sent_at);
  if ($quote_sent_by !== '') {
    $order->update_meta_data('_rumble_quote_sent_by', $quote_sent_by);
  }
  $order->delete_meta_data('_rumble_quote_send_failed_at');
  $order->delete_meta_data('_rumble_quote_send_error');
  $order->delete_meta_data('_rumble_quote_checked_at');
  rumble_accept_append_private_note($order, '['.$sent_at.'] Quote email sent to '.$email.'.');
  $order->save();

  $note_meta = $entered_by === '' ? [] : ['rumble_entered_by' => $entered_by];
  $order->add_order_note('Quote sent to client at '.$email.'.', false, true, $note_meta);

  if (function_exists('rumble_log_event')) {
    rumble_log_event('send_quote', 'Sent quote email for order #'.$order->get_order_number().'.', ['object_type' => 'order', 'object_id' => $order_id, 'details' => ['email' => $email]]);
  }

  wp_send_json_success([
    'message' => 'Quote sent to '.$email.'.',
    'status' => $order->get_status(),
    'status_label' => function_exists('rumble_order_status_label') ? rumble_order_status_label($order->get_status()) : wc_get_order_status_name($order->get_status()),
  ]);
}

function rumble_send_order_quote_email(WC_Order $order, string $token): bool {
  $first_name = trim((string) $order->get_billing_first_name());
  $first_name = $first_name !== '' ? $first_name : 'there';
  $accept_url = add_query_arg('rumble_accept_order_quote', rawurlencode($token), home_url('/'));
  $subject = 'Your Bear Traxs quote is ready';
  $body = rumble_order_quote_email_html($order, $first_name, $accept_url);
  $headers = ['Content-Type: text/html; charset=UTF-8'];
  $recipients = rumble_order_email_recipients($order);
  return $recipients !== '' && rumble_wp_mail($recipients, $subject, $body, $headers);
}

function rumble_order_quote_email_html(WC_Order $order, string $first_name, string $accept_url): string {
  return rumble_client_notification_email_html(
    $first_name,
    'Your Bear Traxs quote is ready',
    'Your quote #'.$order->get_order_number().' is ready. Please click below to review the details and accept or request changes in Rumble.',
    'View Quote',
    $accept_url,
    'Please use Rumble for questions, changes, and approval rather than replying to this email.'
  );
}

function rumble_order_quote_email_items_table(array $items, float $subtotal, float $tax, float $total, string $currency): string {
  ob_start();
  ?>
  <h2 style="margin:0 0 12px;color:#18212f;font-size:20px;line-height:1.2;">Quote details</h2>
  <?php if (!$items): ?>
    <p style="margin:0 0 16px;padding:14px;border:1px solid #d9e0e8;border-radius:8px;background:#f8fafc;color:#657386;font-size:14px;font-weight:800;text-align:center;">No items entered yet.</p>
  <?php endif; ?>
  <?php foreach ($items as $item): ?>
    <?php if (rumble_is_separator($item)): ?><h3 style="padding:10px 0;border-bottom:1px solid #d9e0e8"><?php echo esc_html($item['name']); ?></h3><?php continue; endif; ?>
    <?php
      $size_parts = rumble_order_quote_email_size_parts($item);
      $detail_parts = [];
      if (!empty($item['color'])) $detail_parts[] = ['Color', $item['color']];
      if ($size_parts) $detail_parts[] = ['Sizes', implode(', ', $size_parts)];
      if (!empty($item['method'])) $detail_parts[] = ['Decor', preg_replace('/\s*,\s*/', "\n", $item['method'])];
      if (!empty($item['price_each'])) $detail_parts[] = ['Price each', $item['price_each']];
      if (!empty($item['sales_tax'])) $detail_parts[] = ['Sales tax', $item['sales_tax']];
    ?>
    <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:0 0 14px;border-collapse:separate;border-spacing:0;border:1px solid #d9e0e8;border-radius:8px;background:#ffffff;">
      <tr>
        <td style="padding:16px;">
          <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;">
            <tr>
              <td style="vertical-align:top;padding:0 0 12px;">
                <h3 style="margin:0;color:#18212f;font-size:17px;line-height:1.3;"><?php echo nl2br(esc_html($item['name'] ?: 'Quoted item')); ?></h3>
              </td>
              <td style="vertical-align:top;padding:0 0 12px 12px;text-align:right;white-space:nowrap;">
                <strong style="display:block;color:#18212f;font-size:18px;line-height:1.2;"><?php echo wp_kses_post($item['total'] ?: wc_price(0, ['currency' => $currency])); ?></strong>
              </td>
            </tr>
          </table>
          <?php if (!empty($item['art_links'])): ?>
            <div style="margin:0 0 12px;"><?php echo rumble_order_quote_email_art_links($item['art_links']); ?></div>
          <?php endif; ?>
          <?php if ($detail_parts): ?>
            <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;">
              <?php foreach ($detail_parts as $part): ?>
                <tr>
                  <td style="width:96px;padding:6px 8px 6px 0;border-top:1px solid #edf2f7;color:#657386;font-size:12px;font-weight:900;text-transform:uppercase;vertical-align:top;"><?php echo esc_html($part[0]); ?></td>
                  <td style="padding:6px 0;border-top:1px solid #edf2f7;color:#334155;font-size:14px;font-weight:800;line-height:1.35;vertical-align:top;"><?php echo nl2br(esc_html((string) $part[1])); ?></td>
                </tr>
              <?php endforeach; ?>
            </table>
          <?php endif; ?>
        </td>
      </tr>
    </table>
  <?php endforeach; ?>
  <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:18px 0 0;border-collapse:collapse;border:1px solid #d9e0e8;border-radius:8px;background:#f8fafc;">
    <tr>
      <td style="padding:10px 14px;color:#657386;font-size:13px;font-weight:900;text-transform:uppercase;">Sub Total</td>
      <td style="padding:10px 14px;color:#18212f;font-size:14px;font-weight:900;text-align:right;"><?php echo wp_kses_post(wc_price($subtotal, ['currency' => $currency])); ?></td>
    </tr>
    <tr>
      <td style="padding:10px 14px;border-top:1px solid #d9e0e8;color:#657386;font-size:13px;font-weight:900;text-transform:uppercase;">Tax</td>
      <td style="padding:10px 14px;border-top:1px solid #d9e0e8;color:#18212f;font-size:14px;font-weight:900;text-align:right;"><?php echo wp_kses_post(wc_price($tax, ['currency' => $currency])); ?></td>
    </tr>
    <tr>
      <td style="padding:12px 14px;border-top:1px solid #d9e0e8;color:#18212f;font-size:15px;font-weight:900;text-transform:uppercase;">Total</td>
      <td style="padding:12px 14px;border-top:1px solid #d9e0e8;color:#18212f;font-size:18px;font-weight:900;text-align:right;"><?php echo wp_kses_post(wc_price($total, ['currency' => $currency])); ?></td>
    </tr>
  </table>
  <?php
  return (string) ob_get_clean();
}

function rumble_order_quote_email_size_parts(array $item): array {
  $parts = [];
  foreach (['s' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', 'other' => 'Other'] as $key => $label) {
    $qty = absint($item[$key] ?? 0);
    if ($qty > 0) $parts[] = $label . ': ' . $qty;
  }
  return $parts;
}

function rumble_order_quote_email_art_links($links): string {
  if (!is_array($links) || !$links) return esc_html('-');
  $html = [];
  $index = 1;
  foreach ($links as $link) {
    if (!is_array($link) || empty($link['url'])) continue;
    $url = esc_url((string) $link['url']);
    $drive_id = sanitize_text_field((string) ($link['drive_id'] ?? ''));
    $thumbnail = $drive_id !== '' && ($link['type'] ?? 'file') !== 'folder'
      ? 'https://drive.google.com/thumbnail?id=' . rawurlencode($drive_id) . '&sz=w160'
      : (function_exists('rumble_art_link_thumbnail_url') ? rumble_art_link_thumbnail_url((string) $link['url']) : '');
    $content = $thumbnail !== ''
      ? '<img src="' . esc_url($thumbnail) . '" alt="Design ' . esc_attr((string) $index) . '" style="display:block;width:58px;height:58px;object-fit:cover;border:1px solid #cbd5e1;border-radius:4px;margin:0 auto;">'
      : '<span style="display:inline-block;padding:6px 8px;border:1px solid #cbd5e1;border-radius:4px;color:#174ea6;">Design ' . esc_html((string) $index) . '</span>';
    $html[] = '<a href="' . $url . '" target="_blank" rel="noopener" style="display:inline-block;text-decoration:none;">' . $content . '</a>';
    $index++;
  }
  return $html ? implode(' ', $html) : esc_html('-');
}
