<?php
if (!defined('ABSPATH')) exit;

function rumble_email_intake_secret(){
  $secret = defined('RUMBLE_EMAIL_INTAKE_SECRET') ? RUMBLE_EMAIL_INTAKE_SECRET : get_option('rumble_email_intake_secret', '');
  return is_string($secret) ? trim($secret) : '';
}

function rumble_email_intake_register_rest_route(){
  register_rest_route('rumble/v1', '/email-order', [
    'methods' => 'POST',
    'callback' => 'rumble_email_intake_rest_create_order',
    'permission_callback' => 'rumble_email_intake_rest_can_import',
  ]);

}
add_action('rest_api_init', 'rumble_email_intake_register_rest_route');

function rumble_email_intake_rest_can_import(WP_REST_Request $request){
  $configured = rumble_email_intake_secret();
  if ($configured === '') return new WP_Error('rumble_email_intake_missing_secret', 'Rumble email intake secret is not configured.', ['status' => 503]);

  $provided = (string) $request->get_header('x-rumble-email-secret');
  if ($provided === '') $provided = (string) $request->get_param('secret');

  return hash_equals($configured, trim($provided));
}

function rumble_email_intake_rest_create_order(WP_REST_Request $request){
  $data = $request->get_json_params();
  if (!is_array($data)) {
    return new WP_Error('rumble_email_intake_bad_json', 'Expected a JSON email payload.', ['status' => 400]);
  }

  $result = rumble_email_intake_create_from_message($data);
  if (is_wp_error($result)) return $result;

  return rest_ensure_response($result);
}

function rumble_email_intake_create_from_message(array $message){
  if (!function_exists('wc_create_order') || !function_exists('rumble_apply_new_order_payload')) {
    return new WP_Error('rumble_email_intake_missing_dependencies', 'WooCommerce and Rumble order creation are required.', ['status' => 500]);
  }

  if (rumble_email_intake_is_before_cutoff($message)) {
    return [
      'success' => true,
      'intent' => 'skipped',
      'reason' => 'Message is before the Rumble email intake cutoff date.',
      'cutoff_date' => rumble_email_intake_cutoff_date(),
    ];
  }

  $target_order_id = absint($message['orderId'] ?? ($message['order_id'] ?? 0));
  $target_order = null;
  if ($target_order_id > 0) {
    $target_order = wc_get_order($target_order_id);
    if (!$target_order instanceof WC_Order) {
      return new WP_Error('rumble_email_intake_order_not_found', 'Target Rumble order was not found.', ['status' => 404]);
    }
  }

  $message_id = rumble_email_intake_message_id($message);
  if ($message_id !== '' && !$target_order) {
    $existing = rumble_email_intake_find_order_by_message_id($message_id);
    if ($existing instanceof WC_Order) {
      // Older intake records may have the Gmail message ID but predate the
      // intake marker. Restore it before enforcing review-queue status.
      $existing->update_meta_data('_rumble_email_intake', '1');
      rumble_email_intake_protect_draft_order($existing);
      return rumble_email_intake_response($existing, 'duplicate', []);
    }
  }

  $thread_id = rumble_clean($message['threadId'] ?? ($message['thread_id'] ?? ''));
  $display_url = esc_url_raw($message['displayUrl'] ?? ($message['display_url'] ?? ''));
  $existing_thread_order = (!$target_order && $thread_id !== '') ? rumble_email_intake_find_open_order_by_thread_id($thread_id) : null;

  $payload = rumble_email_intake_payload_from_message($message);
  $missing = function_exists('rumble_new_order_missing_requirements') ? rumble_new_order_missing_requirements($payload) : [];
  // Email intake is a review queue. Even a message that contains enough data to
  // build a complete order must remain a draft until a person approves it.
  $intent = 'draft';

  $is_new_order = !$target_order && !$existing_thread_order;
  if ($target_order instanceof WC_Order) {
    $order = $target_order;
  } elseif ($existing_thread_order instanceof WC_Order) {
    $order = $existing_thread_order;
  } else {
    $order = wc_create_order(['created_via' => 'rumble_email_intake']);
    if (is_wp_error($order)) {
      return new WP_Error('rumble_email_intake_create_failed', 'Unable to create WooCommerce order.', ['status' => 500]);
    }
  }

  if ($message_id !== '') $order->update_meta_data('_rumble_email_message_id', $message_id);
  if ($thread_id !== '') $order->update_meta_data('_rumble_email_thread_id', $thread_id);
  if ($display_url !== '') $order->update_meta_data('_rumble_email_display_url', $display_url);
  $order->update_meta_data('_rumble_email_intake', '1');
  rumble_email_intake_remember_message_id($order, $message_id);

  rumble_apply_new_order_payload($order, $payload, $intent, $is_new_order, true);
  $order = wc_get_order($order->get_id());
  if (!$order instanceof WC_Order) {
    return new WP_Error('rumble_email_intake_reload_failed', 'Created order could not be loaded.', ['status' => 500]);
  }

  if ($message_id !== '') $order->update_meta_data('_rumble_email_message_id', $message_id);
  if ($thread_id !== '') $order->update_meta_data('_rumble_email_thread_id', $thread_id);
  if ($display_url !== '') $order->update_meta_data('_rumble_email_display_url', $display_url);
  $order->update_meta_data('_rumble_email_intake', '1');
  rumble_email_intake_remember_message_id($order, $message_id);
  if ($intent === 'draft') rumble_email_intake_protect_draft_order($order, false);
  $order->save();

  if (function_exists('rumble_log_event')) {
    $type = $intent === 'draft' ? 'draft' : 'order';
    $verb = $is_new_order ? 'Created' : 'Updated';
    rumble_log_event('email_intake', $verb.' email '.$type.' #'.$order->get_order_number().'.', [
      'object_type' => 'order',
      'object_id' => $order->get_id(),
      'allow_system' => true,
    ]);
  }

  return rumble_email_intake_response($order, $is_new_order ? $intent : 'updated', $missing);
}

function rumble_email_intake_cutoff_date(){
  return defined('RUMBLE_EMAIL_INTAKE_CUTOFF') ? RUMBLE_EMAIL_INTAKE_CUTOFF : '2026-07-17T17:50:00-04:00';
}

function rumble_email_intake_is_before_cutoff(array $message){
  $cutoff = rumble_email_intake_cutoff_date();
  $cutoff_timestamp = strtotime((string) $cutoff);
  if (!$cutoff_timestamp) return false;

  $raw = '';
  foreach (['date', 'email_ts', 'timestamp', 'internalDate'] as $key) {
    if (!empty($message[$key])) {
      $raw = (string) $message[$key];
      break;
    }
  }
  if ($raw === '') return true;

  $timestamp = is_numeric($raw) ? (int) $raw : strtotime($raw);
  if (!$timestamp) return true;
  if ($timestamp > 100000000000) $timestamp = (int) floor($timestamp / 1000);

  return $timestamp < $cutoff_timestamp;
}

function rumble_email_intake_protect_draft_order(WC_Order $order, $save = true){
  if ((string) $order->get_meta('_rumble_email_intake') !== '1') return;

  $draft_status = function_exists('rumble_draft_order_status') ? rumble_draft_order_status() : 'rumble-draft';
  $draft_statuses = array_values(array_unique([$draft_status, 'rumble-draft', 'draft', 'checkout-draft']));
  $order->update_meta_data('_rumble_intake_state', 'draft');
  if (!in_array($order->get_status(), $draft_statuses, true)) {
    $order->set_status($draft_status, 'Rumble email intake: email returned to Draft for human review.');
  }

  if ($save) $order->save();
}

function rumble_email_intake_order_is_incomplete(WC_Order $order){
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (!is_array($payload)) return true;
  return function_exists('rumble_new_order_missing_requirements') ? !empty(rumble_new_order_missing_requirements($payload)) : true;
}

function rumble_email_intake_response(WC_Order $order, $intent, array $missing){
  return [
    'success' => true,
    'intent' => $intent,
    'order_id' => $order->get_id(),
    'order_number' => $order->get_order_number(),
    'status' => $order->get_status(),
    'missing_requirements' => $missing,
    'edit_url' => method_exists($order, 'get_edit_order_url') ? $order->get_edit_order_url() : admin_url('post.php?post='.$order->get_id().'&action=edit'),
    'rumble_url' => function_exists('rumble_job_details_url') ? rumble_job_details_url($order->get_id()) : '',
  ];
}

function rumble_email_intake_message_id(array $message){
  foreach (['messageId', 'message_id', 'id', 'gmailMessageId'] as $key) {
    $value = rumble_clean($message[$key] ?? '');
    if ($value !== '') return $value;
  }
  return '';
}

function rumble_email_intake_find_order_by_message_id($message_id){
  if (!function_exists('wc_get_orders')) return null;

  // Use WooCommerce's portable meta_key/meta_value arguments. Some stores
  // silently ignore a top-level meta_query here and return an unrelated order.
  $orders = wc_get_orders([
    'limit' => 1,
    'status' => 'any',
    'meta_key' => '_rumble_email_message_id',
    'meta_value' => $message_id,
  ]);
  if ($orders && $orders[0] instanceof WC_Order) return $orders[0];

  $orders = wc_get_orders([
    'limit' => 1,
    'status' => 'any',
    'meta_key' => '_rumble_email_message_ids',
    'meta_value' => '"' . $message_id . '"',
    'meta_compare' => 'LIKE',
  ]);
  return $orders && $orders[0] instanceof WC_Order ? $orders[0] : null;
}

function rumble_email_intake_find_open_order_by_thread_id($thread_id){
  if (!function_exists('wc_get_orders')) return null;
  $thread_id = rumble_clean($thread_id);
  if ($thread_id === '') return null;

  $orders = wc_get_orders([
    'limit' => 10,
    'status' => 'any',
    'orderby' => 'date',
    'order' => 'DESC',
    'meta_key' => '_rumble_email_thread_id',
    'meta_value' => $thread_id,
  ]);

  foreach ($orders as $order) {
    if (!$order instanceof WC_Order) continue;
    if ((string) $order->get_meta('_rumble_email_intake') !== '1') continue;
    if (rumble_email_intake_order_can_receive_thread_update($order)) return $order;
  }

  return null;
}

function rumble_email_intake_order_can_receive_thread_update(WC_Order $order){
  $draft_status = function_exists('rumble_draft_order_status') ? rumble_draft_order_status() : 'rumble-draft';
  $draft_statuses = array_values(array_unique([$draft_status, 'rumble-draft', 'draft', 'checkout-draft']));
  if (in_array($order->get_status(), $draft_statuses, true)) return true;
  return (string) $order->get_meta('_rumble_intake_state') === 'draft';
}

function rumble_email_intake_remember_message_id(WC_Order $order, $message_id){
  $message_id = rumble_clean($message_id);
  if ($message_id === '') return;

  $ids = json_decode((string) $order->get_meta('_rumble_email_message_ids'), true);
  if (!is_array($ids)) $ids = [];
  $ids[] = $message_id;
  $ids = array_values(array_unique(array_filter(array_map('rumble_clean', $ids))));
  $order->update_meta_data('_rumble_email_message_ids', wp_json_encode($ids));
}

function rumble_email_intake_payload_from_message(array $message){
  $subject = rumble_clean($message['subject'] ?? '');
  $from = rumble_clean($message['from'] ?? ($message['from_'] ?? ''));
  $reply_to = rumble_clean($message['replyTo'] ?? ($message['reply_to'] ?? ''));
  $to = rumble_email_intake_recipients($message['to'] ?? []);
  $body = rumble_email_intake_body($message);
  $text = trim($subject . "\n" . $body);
  $sender = rumble_email_intake_parse_sender($reply_to ?: $from);

  $email = sanitize_email(rumble_email_intake_labeled_value($text, ['email', 'e-mail', 'contact email']));
  if (!$email && !empty($sender['email']) && !rumble_email_intake_is_orders_address($sender['email'])) {
    $email = sanitize_email($sender['email']);
  }
  if (!$email) $email = rumble_email_intake_first_customer_email($text);

  $phone = rumble_email_intake_phone(rumble_email_intake_labeled_value($text, ['phone', 'cell', 'mobile', 'telephone']));
  if (!$phone) $phone = rumble_email_intake_phone($text);

  $billing_block = rumble_email_intake_contact_block($text, ['customer / billing', 'customer/billing', 'customer billing', 'billing address', 'bill to', 'billing', 'customer']);
  $shipping_block = rumble_email_intake_contact_block($text, ['shipping / delivery', 'shipping/delivery', 'shipping delivery', 'shipping address', 'delivery address', 'delivery to', 'deliver to', 'ship to', 'shipping']);
  $signature = rumble_email_intake_signature_contact($body, $sender['name'] ?? '');
  if (!$email && !empty($billing_block['email'])) $email = sanitize_email($billing_block['email']);
  if (!$email && !empty($signature['email'])) $email = sanitize_email($signature['email']);
  if (!$phone && !empty($billing_block['phone'])) $phone = $billing_block['phone'];
  if (!$phone && !empty($signature['phone'])) $phone = $signature['phone'];

  $name = rumble_email_intake_labeled_value($text, ['name', 'customer name', 'contact name', 'customer', 'contact', 'buyer']);
  if ($name === '' && !empty($billing_block['name'])) $name = $billing_block['name'];
  if ($name === '' && !empty($signature['name'])) $name = $signature['name'];
  if ($name === '') $name = $sender['name'] ?? '';
  $name_parts = rumble_email_intake_name_parts($name);

  $company = rumble_email_intake_labeled_value($text, ['company', 'organization', 'business']);
  if ($company === '' && !empty($billing_block['company'])) $company = $billing_block['company'];
  if ($company === '' && !empty($signature['company'])) $company = $signature['company'];
  $needed_by = rumble_email_intake_date(rumble_email_intake_labeled_value($text, ['in hands date', 'in-hand date', 'needed by', 'need by', 'due date', 'deadline']));
  if ($needed_by === '') $needed_by = rumble_email_intake_needed_by_from_text($text);
  $event_date = rumble_email_intake_date(rumble_email_intake_labeled_value($text, ['event date', 'event']));
  $shipping = rumble_email_intake_address($text, ['shipping / delivery', 'shipping/delivery', 'shipping delivery', 'ship to', 'shipping address', 'shipping', 'delivery address', 'delivery to', 'deliver to']);
  $billing = rumble_email_intake_address($text, ['customer / billing', 'customer/billing', 'customer billing', 'billing address', 'bill to', 'billing']);
  if (rumble_email_intake_address_empty($billing) && !rumble_email_intake_address_empty($shipping)) $billing = $shipping;
  if (rumble_email_intake_address_empty($shipping) && !rumble_email_intake_address_empty($billing)) $shipping = $billing;
  $fulfillment = rumble_email_intake_fulfillment($text);
  $items = rumble_email_intake_items($text);
  $ai_payload = rumble_email_intake_ai_payload_from_message($message, $text);

  $private_notes = rumble_email_intake_private_notes($message, $from, $to, $body);
  $notes = rumble_email_intake_full_email_note($message, $from, $to, $body);
  $job_name = rumble_email_intake_job_name($subject, $company, $name_parts);
  $ship_to = rumble_email_intake_ship_to($shipping_block, $company, $name_parts);

  $payload = array_merge([
    'order_date' => current_time('Y-m-d'),
    'company' => $company,
    'job_name' => $job_name,
    'buyer_first' => $name_parts['first'],
    'buyer_last' => $name_parts['last'],
    'billing_street' => $billing['street'],
    'billing_city' => $billing['city'],
    'billing_state' => $billing['state'],
    'billing_zip' => $billing['zip'],
    'phone' => $phone,
    'email' => $email,
    'ship_to' => $ship_to,
    'shipping_street' => $shipping['street'],
    'shipping_city' => $shipping['city'],
    'shipping_state' => $shipping['state'],
    'shipping_zip' => $shipping['zip'],
    'needed_by' => $needed_by,
    'event_date' => $event_date,
    'entered_by' => 'Email',
    'inside_sales' => function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name('Amelia') : 'Amelia',
    'outside_sales' => '',
    'designer' => '',
    'delivery_notes' => '',
    'hard_deadline_reason' => '',
    'notes' => $notes,
    'private_notes' => $private_notes,
    'items' => $items,
  ], $fulfillment);

  $payload = rumble_email_intake_apply_message_overrides($payload, $message);

  return rumble_email_intake_merge_ai_payload($payload, $ai_payload);
}

function rumble_email_intake_body(array $message){
  foreach (['bodyPlain', 'body_plain', 'textPlain', 'text', 'body', 'snippet'] as $key) {
    if (!empty($message[$key])) return rumble_email_intake_normalize_text((string) $message[$key]);
  }
  if (!empty($message['bodyHtml']) || !empty($message['html'])) {
    return rumble_email_intake_normalize_text(wp_strip_all_tags((string) ($message['bodyHtml'] ?? $message['html'])));
  }
  return '';
}

function rumble_email_intake_normalize_text($text){
  $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $text = str_replace(["\r\n", "\r"], "\n", $text);
  $text = preg_replace('/[ \t]+/', ' ', $text);
  $text = preg_replace("/\n{3,}/", "\n\n", $text);
  return trim($text);
}

function rumble_email_intake_recipients($value){
  if (is_array($value)) return implode(', ', array_map('rumble_clean', $value));
  return rumble_clean($value);
}

function rumble_email_intake_parse_sender($from){
  $from = trim((string) $from);
  if (preg_match('/^(.*?)<([^>]+)>$/', $from, $match)) {
    return [
      'name' => trim(trim($match[1]), "\"' "),
      'email' => sanitize_email($match[2]),
    ];
  }
  if (is_email($from)) return ['name' => '', 'email' => sanitize_email($from)];
  if (preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $from, $match)) {
    return ['name' => trim(str_replace($match[1], '', $from), "\"' via"), 'email' => sanitize_email($match[1])];
  }
  return ['name' => $from, 'email' => ''];
}

function rumble_email_intake_is_orders_address($email){
  return strtolower(sanitize_email($email)) === 'orders@thebeartraxs.com';
}

function rumble_email_intake_labeled_value($text, array $labels){
  foreach ($labels as $label) {
    $pattern = '/^\s*' . preg_quote($label, '/') . '\s*[:\-]\s*(.+)$/im';
    if (preg_match($pattern, $text, $match)) return rumble_clean($match[1]);
  }
  return '';
}

function rumble_email_intake_phone($text){
  if (preg_match('/(?:\+?1[\s.\-]?)?\(?([2-9]\d{2})\)?[\s.\-]?(\d{3})[\s.\-]?(\d{4})\b/', (string) $text, $match)) {
    return $match[1] . '-' . $match[2] . '-' . $match[3];
  }
  return '';
}

function rumble_email_intake_name_parts($name){
  $name = trim(preg_replace('/\s+/', ' ', rumble_clean($name)));
  if ($name === '') return ['first' => '', 'last' => ''];
  $parts = explode(' ', $name);
  if (count($parts) === 1) return ['first' => $parts[0], 'last' => ''];
  $first = array_shift($parts);
  return ['first' => $first, 'last' => implode(' ', $parts)];
}

function rumble_email_intake_date($value){
  $value = rumble_clean($value);
  if ($value === '') return '';
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return $value;
  if (preg_match('/\b(\d{1,2})[\/\-](\d{1,2})(?:[\/\-](\d{2,4}))?\b/', $value, $match)) {
    $year = isset($match[3]) && $match[3] !== '' ? (int) $match[3] : (int) current_time('Y');
    if ($year < 100) $year += 2000;
    return checkdate((int) $match[1], (int) $match[2], $year) ? sprintf('%04d-%02d-%02d', $year, $match[1], $match[2]) : '';
  }
  $timestamp = strtotime($value);
  return $timestamp ? date('Y-m-d', $timestamp) : '';
}

function rumble_email_intake_needed_by_from_text($text){
  if (!preg_match('/\b(?:need|needed|needs|due|in\s*hands?|have)\b.{0,40}?\bby\s+([A-Z][a-z]+\.?\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s+\d{2,4})?|\d{1,2}[\/\-]\d{1,2}(?:[\/\-]\d{2,4})?)/i', (string) $text, $match)) {
    return '';
  }

  $value = preg_replace('/\b(\d{1,2})(st|nd|rd|th)\b/i', '$1', $match[1]);
  return rumble_email_intake_date($value);
}

function rumble_email_intake_address($text, array $labels){
  $empty = ['street' => '', 'city' => '', 'state' => '', 'zip' => ''];
  $value = rumble_email_intake_labeled_block($text, $labels);
  if ($value === '') $value = rumble_email_intake_labeled_value($text, $labels);
  if ($value === '') return $empty;

  $parts = array_values(array_filter(array_map('trim', preg_split('/\s*,\s*/', $value))));
  if (count($parts) >= 3 && preg_match('/^([A-Z]{2})\s+(\d{5}(?:-\d{4})?)$/i', end($parts), $match)) {
    return [
      'street' => $parts[0],
      'city' => $parts[count($parts) - 2],
      'state' => strtoupper($match[1]),
      'zip' => $match[2],
    ];
  }

  $lines = rumble_email_intake_block_lines($value);
  if (!$lines) return $empty;

  $city_index = null;
  $city = '';
  $state = '';
  $zip = '';
  foreach ($lines as $index => $line) {
    if (preg_match('/^(.+?)\s*,?\s+([A-Z]{2})\s+(\d{5}(?:-\d{4})?)\b/i', $line, $match)) {
      $city_index = $index;
      $city = trim($match[1], " \t\n\r\0\x0B,");
      $state = strtoupper($match[2]);
      $zip = $match[3];
      break;
    }
  }

  if ($city_index !== null) {
    $before_city = array_slice($lines, 0, $city_index);
    $address_lines = [];
    foreach ($before_city as $line) {
      if (rumble_email_intake_line_has_contact($line)) continue;
      $address_lines[] = $line;
    }
    $street_lines = $address_lines;
    foreach ($address_lines as $line_index => $line) {
      if (preg_match('/^(?:\d{1,6}\b|p\.?\s*o\.?\s*box\b|po box\b)/i', $line)) {
        $street_lines = array_slice($address_lines, $line_index);
        break;
      }
    }
    if ($street_lines === $address_lines && count($street_lines) > 2) $street_lines = array_slice($street_lines, -1);
    $street = trim(implode(', ', $street_lines));
    return ['street' => $street, 'city' => $city, 'state' => $state, 'zip' => $zip];
  }

  foreach ($lines as $line) {
    if (rumble_email_intake_line_has_contact($line)) continue;
    return ['street' => $line, 'city' => '', 'state' => '', 'zip' => ''];
  }

  return $empty;
}

function rumble_email_intake_labeled_block($text, array $labels){
  $lines = preg_split('/\n+/', (string) $text);
  if (!$lines) return '';

  $capture = false;
  $captured = [];
  foreach ($lines as $line) {
    $line = rumble_clean($line);
    if ($line === '') {
      if ($capture && $captured) break;
      continue;
    }

    if ($capture && rumble_email_intake_line_is_section_label($line)) break;

    if (!$capture) {
      foreach ($labels as $label) {
        if (preg_match('/^' . preg_quote($label, '/') . '\s*[:\-]?\s*(.*)$/i', $line, $match)) {
          $capture = true;
          $first = trim($match[1] ?? '');
          if ($first !== '') $captured[] = $first;
          break;
        }
      }
      continue;
    }

    $captured[] = $line;
  }

  return trim(implode("\n", $captured));
}

function rumble_email_intake_line_is_section_label($line){
  return preg_match('/^(customer|billing|bill to|shipping|ship to|delivery|deliver to|items?|order|art|notes?|contact|phone|email|due|deadline|event)\b(?:\s*[\/&+-]\s*\w+)*\s*:?$/i', (string) $line) === 1
    || preg_match('/^(customer|billing|bill to|shipping|ship to|delivery|deliver to|items?|order|art|notes?|contact|phone|email|due|deadline|event)\b.*:\s*$/i', (string) $line) === 1;
}

function rumble_email_intake_block_lines($block){
  $lines = preg_split('/\n+/', (string) $block);
  $clean = [];
  foreach ($lines as $line) {
    $line = rumble_clean(preg_replace('/^\s*(?:name|company|organization|business|address|street|city|state|zip|postal code|phone|email|e-mail|contact)\s*[:\-]\s*/i', '', (string) $line));
    if ($line !== '') $clean[] = $line;
  }
  return $clean;
}

function rumble_email_intake_line_has_contact($line){
  return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $line) === 1
    || rumble_email_intake_phone($line) !== '';
}

function rumble_email_intake_first_customer_email($text){
  if (!preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $text, $matches)) return '';
  foreach ($matches[0] as $email) {
    $email = sanitize_email($email);
    if ($email !== '' && !rumble_email_intake_is_orders_address($email)) return $email;
  }
  return '';
}

function rumble_email_intake_address_empty(array $address){
  return rumble_clean($address['street'] ?? '') === ''
    && rumble_clean($address['city'] ?? '') === ''
    && rumble_clean($address['state'] ?? '') === ''
    && rumble_clean($address['zip'] ?? '') === '';
}

function rumble_email_intake_contact_block($text, array $labels){
  $block = rumble_email_intake_labeled_block($text, $labels);
  $result = ['name' => '', 'company' => '', 'phone' => '', 'email' => ''];
  if ($block === '') return $result;

  $lines = rumble_email_intake_block_lines($block);
  $pre_address = [];
  foreach ($lines as $line) {
    if ($result['email'] === '' && preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $line, $match)) {
      $result['email'] = sanitize_email($match[1]);
    }
    if ($result['phone'] === '') $result['phone'] = rumble_email_intake_phone($line);
    if (preg_match('/^(.+?)\s*,?\s+[A-Z]{2}\s+\d{5}(?:-\d{4})?\b/i', $line)) break;
    if (preg_match('/\b\d{2,6}\s+\S+/', $line)) break;
    if (rumble_email_intake_line_has_contact($line)) continue;
    $pre_address[] = $line;
  }

  if (count($pre_address) === 1) {
    $result['name'] = $pre_address[0];
  } elseif (count($pre_address) > 1) {
    $result['name'] = $pre_address[0];
    $result['company'] = $pre_address[1];
  }

  return $result;
}

function rumble_email_intake_signature_contact($body, $sender_name = ''){
  $result = ['name' => '', 'company' => '', 'phone' => '', 'email' => ''];
  $body = rumble_email_intake_customer_note($body);
  if ($body === '') return $result;

  $result['email'] = rumble_email_intake_first_customer_email($body);
  $result['phone'] = rumble_email_intake_phone($body);

  $lines = rumble_email_intake_block_lines($body);
  $sender_name = rumble_clean($sender_name);
  $sender_parts = rumble_email_intake_name_parts($sender_name);
  $sender_name = trim(($sender_parts['first'] ?? '') . ' ' . ($sender_parts['last'] ?? ''));
  $name_index = null;

  foreach ($lines as $index => $line) {
    if ($sender_name !== '' && strcasecmp($line, $sender_name) === 0) {
      $result['name'] = $line;
      $name_index = $index;
      break;
    }
  }

  if ($name_index === null) {
    foreach ($lines as $index => $line) {
      if (rumble_email_intake_line_has_contact($line)) continue;
      if (preg_match('/^[A-Z][a-zA-Z.\'-]+(?:\s+[A-Z][a-zA-Z.\'-]+){1,3}$/', $line)) {
        $result['name'] = $line;
        $name_index = $index;
        break;
      }
    }
  }

  if ($name_index !== null) {
    for ($i = $name_index + 1; $i < min(count($lines), $name_index + 6); $i++) {
      $line = $lines[$i];
      if (rumble_email_intake_line_has_contact($line)) continue;
      if (preg_match('/\b(director|manager|coordinator|assistant|principal|president|owner|sales|services?)\b/i', $line)) continue;
      if (preg_match('/\b(school|district|church|company|inc|llc|corp|corporation|association|club|team|department|dept)\b/i', $line)) {
        $result['company'] = $line;
        break;
      }
    }
  }

  return $result;
}

function rumble_email_intake_ship_to(array $shipping_block, $company, array $name_parts){
  if (!empty($shipping_block['company'])) return $shipping_block['company'];
  if (!empty($shipping_block['name'])) return $shipping_block['name'];
  $company = rumble_clean($company);
  if ($company !== '') return $company;
  return trim(($name_parts['first'] ?? '') . ' ' . ($name_parts['last'] ?? ''));
}

function rumble_email_intake_fulfillment($text){
  $lower = strtolower($text);
  if (preg_match('/\b(ship|shipping|mail|ups|fedex)\b/', $lower)) return ['ship' => '1', 'pickup' => '', 'deliver' => ''];
  if (preg_match('/\b(deliver|delivered|delivering|delivery)\b/', $lower)) return ['ship' => '', 'pickup' => '', 'deliver' => '1'];
  if (preg_match('/\b(pickup|pick up|will pick)\b/', $lower)) return ['ship' => '', 'pickup' => '1', 'deliver' => ''];
  return ['ship' => '', 'pickup' => '', 'deliver' => ''];
}

function rumble_email_intake_apply_message_overrides(array $payload, array $message){
  foreach (['pickup', 'ship', 'deliver'] as $key) {
    if (!array_key_exists($key, $message)) continue;
    $enabled = !empty($message[$key]) && !in_array(strtolower((string) $message[$key]), ['0', 'false', 'no', 'off'], true);
    $payload[$key] = $enabled ? '1' : '';
  }

  if (!empty($payload['pickup']) || !empty($payload['ship']) || !empty($payload['deliver'])) {
    if (!empty($payload['pickup'])) {
      $payload['ship'] = '';
      $payload['deliver'] = '';
    } elseif (!empty($payload['ship'])) {
      $payload['pickup'] = '';
      $payload['deliver'] = '';
    } elseif (!empty($payload['deliver'])) {
      $payload['pickup'] = '';
      $payload['ship'] = '';
    }
  }

  foreach (['ship_to', 'shipping_street', 'shipping_city', 'shipping_state', 'shipping_zip', 'delivery_notes'] as $key) {
    if (array_key_exists($key, $message)) $payload[$key] = rumble_clean($message[$key]);
  }

  return $payload;
}

function rumble_email_intake_items($text){
  $items = [];
  $lines = preg_split('/\n+/', (string) $text);
  foreach ($lines as $line) {
    $line = rumble_clean($line);
    if ($line === '') continue;
    $item = rumble_email_intake_item_from_line($line);
    if ($item) $items[] = $item;
  }

  $size_item = rumble_email_intake_item_from_size_order($text);
  if ($size_item) return [$size_item];

  if ($items) return $items;

  return [[
    'qty' => 1,
    'description' => rumble_email_intake_customer_note($text),
    'color' => rumble_email_intake_detect_color($text),
    'decor_method' => rumble_email_intake_detect_decor_method($text),
    'price_each' => '',
    'sales_tax' => '',
    'art_links' => '[]',
  ]];
}

function rumble_email_intake_item_from_line($line){
  $line = rumble_clean($line);
  if ($line === '') return null;

  $has_product_word = preg_match('/\b(shirt|shirts|t-?shirt|t-?shirts|tee|tees|polo|polos|hoodie|hoodies|sweatshirt|sweatshirts|hat|hats|cap|caps|beanie|beanies|jacket|jackets|sign|signs|banner|banners|sticker|stickers|decal|decals|patch|patches)\b/i', $line);
  $has_decor_word = rumble_email_intake_detect_decor_method($line) !== '';
  $has_price_word = preg_match('/(?:\$|price|each|unit|ea\b|\/ea|per)/i', $line);
  if (!$has_product_word && !$has_decor_word && !$has_price_word) return null;

  $qty = 0;
  if (preg_match('/\b(?:qty|quantity|order|need|needs|needed|want|wants)?\s*(\d{1,5})\b/i', $line, $qty_match)) {
    $qty = absint($qty_match[1]);
  }
  if (!$qty) return null;

  $price = '';
  if (preg_match('/(?:\$|price\s*[:\-]?\s*)(\d+(?:\.\d{1,2})?)\s*(?:ea|each|\/ea|per)?/i', $line, $price_match)) {
    $price = $price_match[1];
  }

  $sizes = rumble_email_intake_detect_sizes($line);

  return array_merge([
    'qty' => $qty,
    'description' => rumble_email_intake_item_description($line),
    'color' => rumble_email_intake_detect_color($line),
    'decor_method' => rumble_email_intake_detect_decor_method($line),
    'price_each' => $price,
    'sales_tax' => '',
    'art_links' => '[]',
  ], $sizes);
}

function rumble_email_intake_item_from_size_order($text){
  $sizes = rumble_email_intake_detect_sizes($text);
  $qty = array_sum(array_map('absint', $sizes));
  if ($qty <= 0) return null;

  $description = '';
  $price = '';
  foreach (preg_split('/\n+/', (string) $text) as $line) {
    $line = rumble_clean($line);
    if ($line === '') continue;
    if (!preg_match('/\$\s*(\d+(?:\.\d{1,2})?)/', $line, $price_match)) continue;
    if (!preg_match('/\b(shirt|shirts|t-?shirt|t-?shirts|tee|tees|polo|polos|hoodie|hoodies|sweatshirt|sweatshirts|hat|hats|cap|caps|beanie|beanies|jacket|jackets|brand|style|item|order)\b/i', $line)) continue;

    $price = $price_match[1];
    $description = preg_replace('/^\s*(?:we\s+will\s+order|order|need|want|wants|needs)\s+/i', '', $line);
    $description = preg_replace('/\s+/', ' ', (string) $description);
    $description = trim($description, " \t\n\r\0\x0B-:,.");
    break;
  }

  if ($description === '') return null;

  return array_merge([
    'qty' => $qty,
    'description' => $description,
    'color' => rumble_email_intake_detect_color($text),
    'decor_method' => rumble_email_intake_detect_decor_method($text),
    'price_each' => $price,
    'sales_tax' => '',
    'art_links' => '[]',
  ], $sizes);
}

function rumble_email_intake_item_description($line){
  $description = preg_replace('/\b(?:qty|quantity|order|need|needs|needed|want|wants)?\s*\d{1,5}\b/i', '', $line, 1);
  $description = preg_replace('/(?:\$|price\s*[:\-]?\s*)\d+(?:\.\d{1,2})?\s*(?:ea|each|\/ea|per)?/i', '', $description);
  $description = preg_replace('/\s+/', ' ', (string) $description);
  $description = trim($description, " \t\n\r\0\x0B-:,.");
  return $description !== '' ? $description : $line;
}

function rumble_email_intake_detect_decor_method($text){
  $text = strtolower((string) $text);
  if (preg_match('/\b(embroider|embroidered|embroidery|stitch|stitched)\b/', $text)) return 'Embroidery';
  if (preg_match('/\b(screen\s*print|screenprint|silk\s*screen|printed?|print)\b/', $text)) return 'Screen Print';
  if (preg_match('/\b(dtf|direct\s*to\s*film)\b/', $text)) return 'DTF';
  if (preg_match('/\b(dtg|direct\s*to\s*garment)\b/', $text)) return 'DTG';
  return '';
}

function rumble_email_intake_detect_color($text){
  $colors = [
    'black', 'white', 'navy', 'royal', 'blue', 'red', 'maroon', 'burgundy', 'green', 'forest',
    'gray', 'grey', 'charcoal', 'ash', 'silver', 'orange', 'yellow', 'gold', 'purple', 'pink',
    'brown', 'khaki', 'tan', 'cream', 'natural', 'heather', 'teal', 'turquoise', 'lime',
  ];
  foreach ($colors as $color) {
    if (preg_match('/\b' . preg_quote($color, '/') . '\b/i', (string) $text)) {
      return ucwords($color === 'grey' ? 'gray' : $color);
    }
  }
  return '';
}

function rumble_email_intake_detect_sizes($text){
  $sizes = ['s' => 0, 'm' => 0, 'l' => 0, 'xl' => 0, 'other' => 0];
  if (preg_match_all('/\b(S|M|L|XL|XXL|2XL|3XL|4XL|small|medium|large|x-large|extra large)\s*[:xX-]?\s*(\d{1,4})\b/i', (string) $text, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $match) {
      $label = strtolower($match[1]);
      $qty = absint($match[2]);
      if (in_array($label, ['s', 'small'], true)) $sizes['s'] += $qty;
      elseif (in_array($label, ['m', 'medium'], true)) $sizes['m'] += $qty;
      elseif (in_array($label, ['l', 'large'], true)) $sizes['l'] += $qty;
      elseif (in_array($label, ['xl', 'x-large', 'extra large'], true)) $sizes['xl'] += $qty;
      else $sizes['other'] += $qty;
    }
  }
  if (preg_match_all('/\b(XS|S|M|L|LG|XL|XXL|2XL|3XL|4XL|5XL|6XL|small|medium|large|x-large|extra large)(?:\s*\([^)]*\))?\s*(?:=|:)\s*(\d{1,4})\b/i', (string) $text, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $match) {
      $label = strtolower($match[1]);
      $qty = absint($match[2]);
      if (in_array($label, ['s', 'small'], true)) $sizes['s'] += $qty;
      elseif (in_array($label, ['m', 'medium'], true)) $sizes['m'] += $qty;
      elseif (in_array($label, ['l', 'lg', 'large'], true)) $sizes['l'] += $qty;
      elseif (in_array($label, ['xl', 'x-large', 'extra large'], true)) $sizes['xl'] += $qty;
      else $sizes['other'] += $qty;
    }
  }
  return array_filter($sizes);
}

function rumble_email_intake_ai_payload_from_message(array $message, $text){
  if (!empty($message['skip_ai']) || !empty($message['skipAi'])) return [];

  $settings = rumble_email_intake_openai_settings();
  if ($settings['key'] === '') return [];

  $body = [
    'model' => $settings['model'],
    'input' => [
      [
        'role' => 'system',
        'content' => [[
          'type' => 'input_text',
          'text' => 'Extract structured Rumble draft order fields from customer emails. Return only valid JSON. Do not invent missing prices, dates, addresses, item codes, vendors, or names. Use empty strings for unknown fields. Choose decor_method only from Screen Print, DTG, Embroidery, DTF, or empty. Keep incomplete orders incomplete.',
        ]],
      ],
      [
        'role' => 'user',
        'content' => [[
          'type' => 'input_text',
          'text' => wp_json_encode([
            'subject' => $message['subject'] ?? '',
            'from' => $message['from'] ?? ($message['from_'] ?? ''),
            'reply_to' => $message['replyTo'] ?? ($message['reply_to'] ?? ''),
            'body' => mb_substr((string) $text, 0, 12000),
          ]),
        ]],
      ],
    ],
    'text' => [
      'format' => [
        'type' => 'json_schema',
        'name' => 'rumble_email_order',
        'strict' => true,
        'schema' => [
          'type' => 'object',
          'additionalProperties' => false,
          'properties' => [
            'company' => ['type' => 'string'],
            'buyer_first' => ['type' => 'string'],
            'buyer_last' => ['type' => 'string'],
            'phone' => ['type' => 'string'],
            'email' => ['type' => 'string'],
            'billing_street' => ['type' => 'string'],
            'billing_city' => ['type' => 'string'],
            'billing_state' => ['type' => 'string'],
            'billing_zip' => ['type' => 'string'],
            'ship_to' => ['type' => 'string'],
            'shipping_street' => ['type' => 'string'],
            'shipping_city' => ['type' => 'string'],
            'shipping_state' => ['type' => 'string'],
            'shipping_zip' => ['type' => 'string'],
            'needed_by' => ['type' => 'string'],
            'event_date' => ['type' => 'string'],
            'pickup' => ['type' => 'string'],
            'ship' => ['type' => 'string'],
            'deliver' => ['type' => 'string'],
            'items' => [
              'type' => 'array',
              'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                  'qty' => ['type' => 'integer'],
                  'description' => ['type' => 'string'],
                  'color' => ['type' => 'string'],
                  's' => ['type' => 'integer'],
                  'm' => ['type' => 'integer'],
                  'l' => ['type' => 'integer'],
                  'xl' => ['type' => 'integer'],
                  'other' => ['type' => 'integer'],
                  'decor_method' => ['type' => 'string'],
                  'price_each' => ['type' => 'string'],
                ],
                'required' => ['qty', 'description', 'color', 's', 'm', 'l', 'xl', 'other', 'decor_method', 'price_each'],
              ],
            ],
          ],
          'required' => ['company', 'buyer_first', 'buyer_last', 'phone', 'email', 'billing_street', 'billing_city', 'billing_state', 'billing_zip', 'ship_to', 'shipping_street', 'shipping_city', 'shipping_state', 'shipping_zip', 'needed_by', 'event_date', 'pickup', 'ship', 'deliver', 'items'],
        ],
      ],
    ],
  ];

  $response = wp_remote_post('https://api.openai.com/v1/responses', [
    'timeout' => 25,
    'headers' => [
      'Authorization' => 'Bearer ' . $settings['key'],
      'Content-Type' => 'application/json',
    ],
    'body' => wp_json_encode($body),
  ]);

  if (is_wp_error($response)) return [];
  $status = (int) wp_remote_retrieve_response_code($response);
  if ($status < 200 || $status >= 300) return [];

  $data = json_decode((string) wp_remote_retrieve_body($response), true);
  $json = '';
  if (isset($data['output_text'])) {
    $json = (string) $data['output_text'];
  } elseif (!empty($data['output']) && is_array($data['output'])) {
    foreach ($data['output'] as $output) {
      foreach (($output['content'] ?? []) as $content) {
        if (($content['type'] ?? '') === 'output_text' && isset($content['text'])) {
          $json .= (string) $content['text'];
        }
      }
    }
  }

  $decoded = json_decode($json, true);
  return is_array($decoded) ? $decoded : [];
}

function rumble_email_intake_openai_settings(){
  $key = defined('RUMBLE_OPENAI_API_KEY') ? (string) get_option(RUMBLE_OPENAI_API_KEY, '') : '';
  $model = defined('RUMBLE_OPENAI_MODEL') ? trim((string) get_option(RUMBLE_OPENAI_MODEL, 'gpt-4.1-mini')) : 'gpt-4.1-mini';
  return ['key' => trim($key), 'model' => $model ?: 'gpt-4.1-mini'];
}

function rumble_email_intake_merge_ai_payload(array $payload, array $ai_payload){
  if (!$ai_payload) return $payload;

  foreach (['company', 'buyer_first', 'buyer_last', 'phone', 'email', 'billing_street', 'billing_city', 'billing_state', 'billing_zip', 'ship_to', 'shipping_street', 'shipping_city', 'shipping_state', 'shipping_zip', 'needed_by', 'event_date', 'pickup', 'ship', 'deliver'] as $key) {
    $value = rumble_clean($ai_payload[$key] ?? '');
    if ($value !== '' && rumble_clean($payload[$key] ?? '') === '') $payload[$key] = $value;
  }

  if (!empty($ai_payload['items']) && is_array($ai_payload['items'])) {
    $items = [];
    foreach ($ai_payload['items'] as $item) {
      if (!is_array($item)) continue;
      $clean = [
        'qty' => absint($item['qty'] ?? 0),
        'description' => rumble_clean($item['description'] ?? ''),
        'color' => rumble_clean($item['color'] ?? ''),
        's' => absint($item['s'] ?? 0),
        'm' => absint($item['m'] ?? 0),
        'l' => absint($item['l'] ?? 0),
        'xl' => absint($item['xl'] ?? 0),
        'other' => absint($item['other'] ?? 0),
        'decor_method' => rumble_email_intake_valid_decor_method($item['decor_method'] ?? ''),
        'price_each' => rumble_clean($item['price_each'] ?? ''),
        'sales_tax' => '',
        'art_links' => '[]',
      ];
      if ($clean['qty'] > 0 || $clean['description'] !== '') $items[] = $clean;
    }
    if ($items) {
      $ai_has_complete_item = rumble_email_intake_items_have_complete_item($items);
      $payload_has_complete_item = rumble_email_intake_items_have_complete_item($payload['items'] ?? []);
      if ($ai_has_complete_item || !$payload_has_complete_item) $payload['items'] = $items;
    }
  }

  return $payload;
}

function rumble_email_intake_items_have_complete_item($items){
  if (!is_array($items)) return false;
  foreach ($items as $item) {
    if (!is_array($item)) continue;
    $name = rumble_clean(($item['description'] ?? '') ?: (($item['vendor_code'] ?? '') . ' ' . ($item['item_code'] ?? '')));
    $qty = absint($item['qty'] ?? 0);
    $price = (float) preg_replace('/[^0-9.]/', '', (string) ($item['price_each'] ?? ''));
    if ($name !== '' && $qty > 0 && $price > 0) return true;
  }
  return false;
}

function rumble_email_intake_valid_decor_method($value){
  $value = rumble_clean($value);
  foreach (['Screen Print', 'DTG', 'Embroidery', 'DTF'] as $allowed) {
    if (strcasecmp($value, $allowed) === 0) return $allowed;
  }
  return '';
}

function rumble_email_intake_customer_note($body){
  $body = rumble_email_intake_normalize_text($body);
  $body = preg_replace('/\nOn .+ wrote:\n.*$/is', '', $body);
  $body = preg_replace('/\n>.*$/ms', '', $body);
  return trim($body);
}

function rumble_email_intake_private_notes(array $message, $from, $to, $body){
  $lines = [
    'Imported from orders@thebeartraxs.com email.',
    'From: ' . $from,
    'To: ' . $to,
    'Subject: ' . rumble_clean($message['subject'] ?? ''),
  ];
  $message_id = rumble_email_intake_message_id($message);
  if ($message_id !== '') $lines[] = 'Gmail message ID: ' . $message_id;
  $display_url = esc_url_raw($message['displayUrl'] ?? ($message['display_url'] ?? ''));
  if ($display_url !== '') $lines[] = 'Gmail URL: ' . $display_url;
  if (!empty($message['attachments']) && is_array($message['attachments'])) {
    $names = [];
    foreach ($message['attachments'] as $attachment) {
      $name = is_array($attachment) ? rumble_clean($attachment['filename'] ?? '') : rumble_clean($attachment);
      if ($name !== '') $names[] = $name;
    }
    if ($names) $lines[] = 'Attachments: ' . implode(', ', $names);
  }
  $lines[] = '';
  $lines[] = 'Original message:';
  $lines[] = rumble_email_intake_customer_note($body);
  return implode("\n", array_filter($lines, function($line){ return $line !== null; }));
}

function rumble_email_intake_full_email_note(array $message, $from, $to, $body){
  $lines = [
    'Imported from orders@thebeartraxs.com email.',
    'From: ' . $from,
    'To: ' . $to,
    'Subject: ' . rumble_clean($message['subject'] ?? ''),
  ];
  $date = rumble_clean($message['date'] ?? ($message['email_ts'] ?? ($message['timestamp'] ?? '')));
  if ($date !== '') $lines[] = 'Date: ' . $date;
  $message_id = rumble_email_intake_message_id($message);
  if ($message_id !== '') $lines[] = 'Gmail message ID: ' . $message_id;
  $display_url = esc_url_raw($message['displayUrl'] ?? ($message['display_url'] ?? ''));
  if ($display_url !== '') $lines[] = 'Gmail URL: ' . $display_url;
  if (!empty($message['attachments']) && is_array($message['attachments'])) {
    $names = [];
    foreach ($message['attachments'] as $attachment) {
      $name = is_array($attachment) ? rumble_clean($attachment['filename'] ?? '') : rumble_clean($attachment);
      if ($name !== '') $names[] = $name;
    }
    if ($names) $lines[] = 'Attachments: ' . implode(', ', $names);
  }
  $lines[] = '';
  $lines[] = 'Original message:';
  $lines[] = rumble_email_intake_normalize_text($body);
  return trim(implode("\n", $lines));
}

function rumble_email_intake_job_name($subject, $company, array $name_parts){
  $subject = rumble_clean($subject);
  $subject = preg_replace('/^(re|fwd?)\s*:\s*/i', '', $subject);
  if ($subject !== '') return $subject;
  if ($company !== '') return $company . ' Email Order';
  $name = trim(($name_parts['first'] ?? '') . ' ' . ($name_parts['last'] ?? ''));
  return $name !== '' ? $name . ' Email Order' : 'Email Order';
}

if (defined('WP_CLI') && WP_CLI) {
  WP_CLI::add_command('rumble email-intake', function($args, $assoc_args){
    $file = $assoc_args['file'] ?? '';
    if (!$file || !is_readable($file)) WP_CLI::error('Pass --file=/path/to/email.json.');
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) WP_CLI::error('File must contain a JSON object.');
    $result = rumble_email_intake_create_from_message($data);
    if (is_wp_error($result)) WP_CLI::error($result->get_error_message());
    WP_CLI::success(sprintf('Created %s #%s (%s).', $result['intent'], $result['order_number'], $result['status']));
  });
}
