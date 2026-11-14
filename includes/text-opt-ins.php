<?php
if (!defined('ABSPATH')) exit;

// WooCommerce's legacy datastore needs an explicit mapping for custom metadata.
add_filter('woocommerce_order_data_store_cpt_get_orders_query', function($query, $vars) {
  if (!empty($vars['rumble_text_opt_ins'])) {
    $query['meta_query'][] = ['relation'=>'OR', ['key'=>'_rumble_sms_consent', 'value'=>'yes'], ['key'=>'_rumble_email_consent', 'value'=>'yes']];
  }
  return $query;
}, 10, 2);

function rumble_text_opt_ins_people(): array {
  $people = [];
  $page = 1;
  $args = ['type' => 'shop_order', 'limit' => 100, 'orderby' => 'ID', 'order' => 'DESC'];
  if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
    $args['meta_query'] = [['relation'=>'OR', ['key'=>'_rumble_sms_consent', 'value'=>'yes'], ['key'=>'_rumble_email_consent', 'value'=>'yes']]];
  } else {
    $args['rumble_text_opt_ins'] = true;
  }
  do {
    $orders = wc_get_orders(array_merge($args, ['page' => $page++]));
    foreach ($orders as $order) {
      $sms = rumble_order_has_sms_consent($order);
      $email = rumble_order_has_email_consent($order);
      if (!$sms && !$email) continue;
      $phone = rumble_sms_normalize_phone($order->get_billing_phone());
      $consented_at = (string) $order->get_meta($email ? '_rumble_email_consent_at' : '_rumble_sms_consent_at');
      $phone = $sms ? $phone : 'email:'.strtolower($order->get_billing_email());
      $timestamp = strtotime($consented_at) ?: 0;
      // Keep the most recent consent record for each mobile number.
      if (isset($people[$phone]) && $people[$phone]['timestamp'] >= $timestamp) continue;
      $people[$phone] = [
        'channels' => implode(' + ', array_filter([$sms ? 'Text' : '', $email ? 'Email' : ''])),
        'name' => trim($order->get_billing_first_name().' '.$order->get_billing_last_name()),
        'company' => $order->get_billing_company(),
        'phone' => $order->get_billing_phone(),
        'email' => $order->get_billing_email(),
        'timestamp' => $timestamp,
        'order_id' => $order->get_id(),
        'order_number' => $order->get_order_number(),
      ];
    }
  } while (count($orders) === 100);
  $people = array_values($people);
  usort($people, function($a, $b) {
    return ($b['timestamp'] <=> $a['timestamp']) ?: strcasecmp($a['name'], $b['name']);
  });
  return $people;
}

function rumble_render_text_opt_ins_screen(): void {
  if (!rumble_current_user_can_access()) wp_die('You do not have access to Rumble.', 'Rumble Access Denied', ['response' => 403]);
  rumble_enqueue_busy_assets();
  $people = rumble_text_opt_ins_people();
  $total = count($people);
  $pages = max(1, (int) ceil($total / 50));
  $page = min($pages, max(1, absint($_GET['opt_in_page'] ?? 1)));
  ?>
  <section class="rumble-hero" aria-labelledby="rumble-text-opt-ins-title">
    <div><h1 id="rumble-text-opt-ins-title">Text &amp; Email Opt Ins</h1><p>Customers who opted to receive order status updates. Text and email permissions are shown separately.</p></div>
  </section>
  <section class="rumble-panel rumble-status-detail-screen">
    <div class="rumble-section-head"><h2><?php echo esc_html($total.' '.($total === 1 ? 'Opted-In Contact' : 'Opted-In Contacts')); ?></h2></div>
    <div class="rumble-status-table-wrap">
      <table class="rumble-status-table">
        <thead><tr><th scope="col">Customer</th><th scope="col">Company</th><th scope="col">Phone</th><th scope="col">Email</th><th scope="col">Updates</th><th scope="col">Opted In</th><th scope="col">Order</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($people, ($page - 1) * 50, 50) as $person): ?>
          <tr>
            <td><strong><?php echo esc_html($person['name'] ?: '-'); ?></strong></td>
            <td><?php echo esc_html($person['company'] ?: '-'); ?></td>
            <td><?php echo rumble_customer_phone_html($person['phone']); ?></td>
            <td><?php echo esc_html($person['email'] ?: '-'); ?></td>
            <td><?php echo esc_html($person['channels']); ?></td>
            <td><?php echo esc_html($person['timestamp'] ? wp_date(get_option('date_format').' '.get_option('time_format'), $person['timestamp']) : '-'); ?></td>
            <td><a href="<?php echo esc_url(add_query_arg('order_id', $person['order_id'], home_url('/rumble/order-details/'))); ?>"><?php echo esc_html('#'.$person['order_number']); ?></a></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$people): ?><tr><td colspan="7">No customers have opted in to updates yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
      <nav aria-label="Text opt in pages"><?php echo wp_kses_post(paginate_links(['base' => add_query_arg('opt_in_page', '%#%', home_url('/rumble/text-opt-ins/')), 'format' => '', 'current' => $page, 'total' => $pages])); ?></nav>
    <?php endif; ?>
  </section>
  <?php
}
