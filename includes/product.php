<?php
if (!defined('ABSPATH')) exit;

function rumble_accept_quote($post_id, $data){
  $result = rumble_invoice_with_lock('legacy-accept-' . (int) $post_id, function() use ($post_id, $data) {
    $saved = get_post_meta($post_id, '_rumble', true);
    if (is_array($saved)) $data = $saved;
    if (!empty($data['order_id'])) {
      $result = rumble_accept_order_quote((int) $data['order_id'], true);
      return is_wp_error($result) ? $result : 'Quote accepted. Order #' . $data['order_id'] . ' created.';
    }
    return rumble_accept_legacy_quote_create_order($post_id, $data);
  });
  return is_wp_error($result) ? $result->get_error_message() : $result;
}

function rumble_accept_legacy_quote_create_order($post_id, $data){
  if (!class_exists('WC_Product_Simple')) return 'WooCommerce required.';
  $cat = rumble_company_term($data['customer']['company']);
  $products = [];
  foreach ($data['items'] as $item){
    $pid = !empty($item['product_id']) ? intval($item['product_id']) : 0;
    if(!$pid){
      $p = new WC_Product_Simple();
      $p->set_name($item['title']);
      $p->set_regular_price($item['price']);
      $p->set_tax_status($item['taxable']==='none' ? 'none' : 'taxable');
      if ($cat) $p->set_category_ids([$cat]);
      $p->set_short_description($item['notes']);
      $pid = $p->save();
      if ($item['vendor_codes']) update_post_meta($pid, '_rumble_vendor_codes', $item['vendor_codes']);
    }
    $products[] = ['id'=>$pid,'item'=>$item];
  }

  $order = wc_create_order(['customer_id'=>$data['user_id']]);
  if (is_wp_error($order)) return $order;
  $order->set_address(rumble_wc_addr($data['billing']), 'billing');
  if (!$order->get_billing_email() && !empty($data['customer']['email'])) $order->set_billing_email(sanitize_email($data['customer']['email']));
  $order->set_address(rumble_wc_addr($data['shipping']), 'shipping');
  if (!empty($data['customer']['emails'])) $order->update_meta_data('_rumble_new_order_payload', wp_json_encode(['email' => $data['customer']['emails']]));
  foreach ($products as $prod){
    $qty = array_sum($prod['item']['quantities']) ?: 1;
    $order->add_product(wc_get_product($prod['id']), $qty);
  }
  $order->set_payment_method('cheque');
  $order->calculate_totals();
  $quote_sent_by = function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name($data['quote_sent_by'] ?? '') : rumble_clean($data['quote_sent_by'] ?? '');
  if ($quote_sent_by !== '') {
    $order->update_meta_data('_rumble_quote_sent_by', $quote_sent_by);
  }
  $order->save();
  $data['order_id'] = $order->get_id();
  update_post_meta($post_id, '_rumble', $data);
  $result = rumble_accept_order_quote($order->get_id(), true);
  if (is_wp_error($result)) return $result;
  $data['accepted'] = current_time('mysql');
  $data['order_id'] = $order->get_id();
  update_post_meta($post_id, '_rumble', $data);
  if (function_exists('rumble_log_event')) {
    rumble_log_event('accept_quote', 'Client accepted legacy quote #'.$post_id.'.', [
      'object_type' => 'quote',
      'object_id' => $post_id,
      'allow_system' => true,
      'details' => [
        'order_id' => $order->get_id(),
      ],
    ]);
  }
  return 'Quote accepted. Order #'.$order->get_id().' created.';
}

function rumble_company_term($company){
  $company = rumble_clean($company);
  if (!$company) return 0;
  $term = get_term_by('name', $company, 'product_cat');
  if ($term) return $term->term_id;
  $created = wp_insert_term($company, 'product_cat');
  return is_wp_error($created) ? 0 : ($created['term_id'] ?? 0);
}

function rumble_wc_addr($a){
  return [
    'first_name' => $a['first_name'] ?? '',
    'last_name' => $a['last_name'] ?? '',
    'company' => $a['company'] ?? '',
    'address_1' => $a['line1'] ?? '',
    'address_2' => $a['line2'] ?? '',
    'city' => $a['city'] ?? '',
    'state' => $a['state'] ?? '',
    'postcode' => $a['zip'] ?? '',
    'phone' => $a['phone'] ?? '',
    'email' => $a['email'] ?? '',
  ];
}
