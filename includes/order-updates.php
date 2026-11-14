<?php
if (!defined('ABSPATH')) exit;

function rumble_order_update_statuses(): array {
  return ['on-hold'=>'Order Goods', 'ecom'=>'Order Goods', 'processing'=>'Processing', 'ready-ship'=>'Ready to Ship', 'ready-delivery'=>'Ready for Delivery', 'ready-pickup'=>'Ready for Pickup'];
}

function rumble_customer_order_url(WC_Order $order, string $notice = ''): string {
  $token = (string) $order->get_meta('_rumble_customer_view_token');
  if ($token === '') {
    $token = wp_generate_password(48, false, false);
    $order->update_meta_data('_rumble_customer_view_token', $token);
    $order->save();
  }
  return add_query_arg(['rumble_order_update'=>$order->get_id(), 'key'=>$token, 'notice'=>$notice], home_url('/'));
}

function rumble_customer_order_from_link(int $id, string $token) {
  $order = wc_get_order($id);
  if (!$order instanceof WC_Order || strlen($token) !== 48) return false;
  $saved = (string) $order->get_meta('_rumble_customer_view_token');
  return $saved !== '' && hash_equals($saved, $token) ? $order : false;
}

function rumble_notify_order_status($id, $from, $to, $order): void {
  $statuses = rumble_order_update_statuses();
  if (!$order instanceof WC_Order || !isset($statuses[$to]) || $from === $to) return;
  // Legacy Ecom and Order Goods represent the same stage.
  if (isset($statuses[$from]) && $statuses[$from] === $statuses[$to]) return;
  $email = rumble_order_has_email_consent($order);
  $sms = rumble_order_has_sms_consent($order);
  if (!$email && !$sms) return;
  // Combined popup orders contain multiple customers; never expose that master order.
  if ($order->get_meta('_rumble_popup_master_source_order_ids')) return;
  $lock = 'rumble_order_update_lock_'.absint($id);
  if (!add_option($lock, time(), '', false)) return;
  try {
    $notice = wp_generate_password(24, false, false);
    $url = rumble_customer_order_url($order, $notice);
    $notices = $order->get_meta('_rumble_order_update_notices');
    $notices = is_array($notices) ? $notices : [];
    $notices[$notice] = ['status'=>$to, 'sent_at'=>current_time('mysql'), 'viewed_at'=>''];
    $order->update_meta_data('_rumble_order_update_notices', $notices);
    $order->save();
    $job = trim(wp_strip_all_tags((string) $order->get_meta('_rumble_job_name')));
    $context = 'order #'.$order->get_order_number().($job !== '' ? ' ('.$job.')' : '');
    $message = "The Bear Traxs has an update on your ".$context.".\n\nView your order and current status:\n".$url."";
    if ($email) {
      $result = rumble_mail_send_result(function() use ($order, $message) {
        return rumble_wp_mail($order->get_billing_email(), 'An update on your Bear Traxs order', $message, ['Content-Type: text/plain; charset=UTF-8']);
      });
      $order->add_order_note($result['sent'] ? 'Order status update email sent: '.$statuses[$to].'.' : 'Order status update email failed: '.$result['error'], false, true);
    }
    if ($sms) {
      $text = 'The Bear Traxs: Update on order #'.$order->get_order_number().'. View your order: '.$url.' Reply STOP to cancel.';
      $result = rumble_twilio_send_order_update($order, $text);
      $order->add_order_note($result['sent'] ? 'Order status text accepted by Twilio: '.$statuses[$to].'. Message SID: '.$result['sid'].'.' : 'Order status text not sent: '.$result['error'], false, true);
    }
  } finally {
    delete_option($lock);
  }
}
add_action('woocommerce_order_status_changed', 'rumble_notify_order_status', 40, 4);

function rumble_record_customer_order_view(WC_Order $order, string $notice): void {
  $notices = $order->get_meta('_rumble_order_update_notices');
  $notices = is_array($notices) ? $notices : [];
  if ($notice === '' || !isset($notices[$notice]) || !empty($notices[$notice]['viewed_at'])) return;
  $lock = 'rumble_order_view_'.hash('sha256', $order->get_id().':'.$notice);
  if (!add_option($lock, time(), '', false)) return;
  try {
    $order = wc_get_order($order->get_id());
    $notices = $order->get_meta('_rumble_order_update_notices');
    if (!is_array($notices) || !isset($notices[$notice]) || !empty($notices[$notice]['viewed_at'])) return;
    $at = current_time('mysql');
    $notices[$notice]['viewed_at'] = $at;
    $order->update_meta_data('_rumble_order_update_notices', $notices);
    $status = rumble_order_update_statuses()[$notices[$notice]['status']] ?? $notices[$notice]['status'];
    $note = '['.$at.'] Client viewed their order through the '.$status.' update link.';
    rumble_accept_append_private_note($order, $note);
    $order->save();
    $order->add_order_note($note, false, false);
  } finally {
    delete_option($lock);
  }
}

/** Image access is restricted to artwork already attached to this authorized order. */
function rumble_customer_order_image(WC_Order $order): void {
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $items = rumble_job_detail_items($order, is_array($payload) ? $payload : []);
  $link = $items[absint($_GET['item'] ?? 0)]['art_links'][absint($_GET['art'] ?? 0)] ?? null;
  if (!is_array($link) || ($link['type'] ?? '') === 'folder') wp_die('Mockup not found.', '', ['response'=>404]);
  $image = rumble_workorders_fetch_art_image_result($link);
  $path = $image['path'] ?? '';
  if (!$path || !is_file($path)) wp_die('Mockup is temporarily unavailable.', '', ['response'=>404]);
  try {
    $mime = wp_get_image_mime($path);
    if (!in_array($mime, ['image/jpeg','image/png','image/gif','image/webp'], true)) wp_die('Mockup format unavailable.', '', ['response'=>415]);
    header('Content-Type: '.$mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: '.filesize($path));
    readfile($path);
  } finally {
    wp_delete_file($path);
  }
  exit;
}

function rumble_render_customer_order($order = null, string $message = ''): void {
  $demo = !$order instanceof WC_Order;
  $status = $demo ? 'Processing' : (rumble_order_update_statuses()[$order->get_status()] ?? wc_get_order_status_name($order->get_status()));
  $number = $demo ? 'EXAMPLE' : $order->get_order_number();
  $job = $demo ? 'Team shirts' : (string) $order->get_meta('_rumble_job_name');
  $payload = $demo ? [] : json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload = is_array($payload) ? $payload : [];
  $items = $demo ? [['name'=>'Team T-shirt', 'qty'=>24, 'color'=>'Navy', 'm'=>12, 'l'=>12, 'method'=>'Screen Print', 'price_each'=>'15.00', 'total'=>'360.00', 'sales_tax'=>'N', 'art_links'=>[]]] : rumble_job_detail_items($order, $payload);
  $currency = $demo ? 'USD' : $order->get_currency();
  wp_enqueue_style('rumble-customer-order', RUMBLE_URL.'assets/customer-order.css', [], filemtime(RUMBLE_PATH.'assets/customer-order.css'));
  rumble_enqueue_busy_assets();
  wp_enqueue_script('rumble-customer-order', RUMBLE_URL.'assets/customer-order.js', ['rumble-busy'], filemtime(RUMBLE_PATH.'assets/customer-order.js'), true);
  rumble_accept_page_open('Your Bear Traxs order');
  wp_print_styles(['rumble-customer-order']);
  ?>
  <main class="rumble-accept rumble-customer-order">
    <header class="rumble-accept-header"><span>The Bear Traxs<?php echo $demo ? ' · Sample order' : ''; ?></span><h1>Order #<?php echo esc_html($number); ?></h1></header>
    <div class="rumble-accept-body">
      <?php if ($demo): ?><p class="rumble-alert">This is an example using sample information.</p><?php endif; ?>
      <?php if ($job): ?><p class="rumble-meta"><?php echo esc_html($job); ?></p><?php endif; ?>
      <p class="rumble-alert">Current status: <strong><?php echo esc_html($status); ?></strong></p>
      <?php if (!$demo): ?>
      <section class="rumble-customer-card" aria-label="Order details"><h2>Order details</h2><dl class="rumble-customer-fields">
        <?php $created = $order->get_date_created(); if ($created): ?><div><dt>Order date</dt><dd><?php echo esc_html(wc_format_datetime($created)); ?></dd></div><?php endif; ?>
        <?php foreach (['needed_by'=>'Needed by', 'event_date'=>'Event date', 'fulfillment_method'=>'Fulfillment'] as $key=>$label):
          $value = $payload[$key] ?? $order->get_meta('_rumble_'.$key);
          if ($value === '') continue;
        ?><div><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html(ucfirst((string)$value)); ?></dd></div><?php endforeach; ?>
      </dl></section>
      <?php endif; ?>
      <section aria-labelledby="customer-items"><h2 id="customer-items">Your items</h2><div class="rumble-customer-items">
      <?php foreach ($items as $item_index=>$item):
        if (rumble_is_separator($item)): ?><h3 class="rumble-customer-separator"><?php echo esc_html($item['name']); ?></h3><?php continue; endif;
        $sizes = [];
        foreach (['xs'=>'XS','s'=>'S','m'=>'M','l'=>'L','xl'=>'XL','other'=>'Other'] as $key=>$label) {
          if (!empty($item[$key])) $sizes[] = $label.': '.$item[$key];
        }
        $details = ['Item code'=>$item['item_code'] ?? '', 'Color'=>$item['color'] ?? '', 'Sizes'=>implode(' · ', $sizes), 'Decoration'=>$item['method'] ?? '', 'Quantity'=>(string)absint($item['qty'] ?? 0), 'Price each'=>rumble_job_detail_plain_text_price($item['price_each'] ?? ''), 'Sales tax'=>($item['sales_tax'] ?? 'N') === 'Y' ? 'Taxable' : 'Not taxed'];
        $line_total = $item['total'] ?? '';
        if (is_numeric($line_total)) $line_total = wc_price((float)$line_total, ['currency'=>$currency]);
        ?>
        <article class="rumble-customer-card">
          <div class="rumble-customer-item-heading"><h3><?php echo nl2br(esc_html($item['name'])); ?></h3><div class="rumble-customer-line-total"><span>Line total</span><strong><?php echo wp_kses_post($line_total); ?></strong></div></div>
          <dl class="rumble-customer-fields">
            <?php foreach ($details as $label=>$value): if ($value === '') continue; ?><div><dt><?php echo esc_html($label); ?></dt><dd><?php echo $label === 'Price each' && is_numeric($value) ? wp_kses_post(wc_price((float)$value, ['currency'=>$currency])) : esc_html($value); ?></dd></div><?php endforeach; ?>
          </dl>
          <?php if (!empty($item['art_links'])): ?><div class="rumble-customer-mockups">
          <?php foreach ($item['art_links'] as $art_index=>$link):
            if (($link['type'] ?? '') === 'folder' || empty($link['url'])) continue;
            $image_url = add_query_arg(['rumble_order_update'=>$order->get_id(), 'key'=>(string)$order->get_meta('_rumble_customer_view_token'), 'rumble_order_image'=>1, 'item'=>$item_index, 'art'=>$art_index], home_url('/'));
            $title = 'Mockup '.($art_index+1).' — '.$item['name'];
          ?>
            <a class="rumble-customer-mockup" href="<?php echo esc_url($image_url); ?>" data-customer-mockup aria-label="<?php echo esc_attr('Enlarge '.$title); ?>"><img src="<?php echo esc_url($image_url); ?>" alt="<?php echo esc_attr($title); ?>" loading="lazy" width="112" height="112"><span>View mockup</span></a>
          <?php endforeach; ?></div><?php endif; ?>
        </article>
      <?php endforeach; ?>
      </div></section>
      <section class="rumble-customer-card rumble-customer-totals" aria-labelledby="customer-totals"><h2 id="customer-totals">Order total</h2><dl>
        <?php $totals = $demo ? [['label'=>'Subtotal', 'value'=>'$360.00'], ['label'=>'Total', 'value'=>'$360.00']] : $order->get_order_item_totals();
        foreach ($totals as $key=>$row): ?><div class="<?php echo $key === 'order_total' ? 'is-total' : ''; ?>"><dt><?php echo esc_html(rtrim(wp_strip_all_tags($row['label']), ':')); ?></dt><dd><?php echo wp_kses_post($row['value']); ?></dd></div><?php endforeach; ?>
      </dl></section>
      <?php if (!$demo): ?>
      <section class="rumble-customer-card"><h2>Customer &amp; fulfillment</h2><div class="rumble-customer-addresses">
        <div><h3>Billing</h3><address><?php echo wp_kses_post($order->get_formatted_billing_address() ?: 'Not provided'); ?></address><p><?php echo esc_html($order->get_billing_email()); ?><br><?php echo esc_html($order->get_billing_phone()); ?></p></div>
        <?php if ($order->get_formatted_shipping_address()): ?><div><h3>Ship / deliver to</h3><address><?php echo wp_kses_post($order->get_formatted_shipping_address()); ?></address></div><?php endif; ?>
      </div>
      <?php $notes = trim((string)($payload['notes'] ?? $order->get_customer_note())); if ($notes !== ''): ?><h3>Customer notes</h3><p><?php echo nl2br(esc_html($notes)); ?></p><?php endif; ?>
      <?php $delivery_notes = trim((string)($payload['delivery_notes'] ?? '')); if ($delivery_notes !== ''): ?><h3>Delivery / pickup instructions</h3><p><?php echo nl2br(esc_html($delivery_notes)); ?></p><?php endif; ?>
      </section>
      <?php endif; ?>
      <p>Questions? Contact The Bear Traxs and mention order #<?php echo esc_html($number); ?>.</p>
    </div>
  </main>
  <dialog class="rumble-customer-lightbox" aria-labelledby="customer-mockup-title" data-customer-lightbox>
    <div class="rumble-customer-lightbox-bar"><h2 id="customer-mockup-title">Order mockup</h2><button type="button" data-customer-lightbox-close>Close</button></div>
    <div class="rumble-customer-lightbox-image"><img alt="" data-customer-lightbox-image><p role="status" hidden data-customer-lightbox-error>We could not load this mockup. Please close this viewer and try again.</p></div>
  </dialog>
  <?php
  wp_print_scripts(['rumble-customer-order']);
  rumble_accept_page_close();
}

function rumble_handle_customer_order(): void {
  if (!isset($_GET['rumble_order_update'])) return;
  rumble_accept_disable_cache();
  header('Referrer-Policy: no-referrer');
  header('X-Robots-Tag: noindex, nofollow, noarchive');
  if ($_GET['rumble_order_update'] === 'example') { rumble_render_customer_order(); exit; }
  $order = rumble_customer_order_from_link(absint($_GET['rumble_order_update']), sanitize_text_field(wp_unslash($_GET['key'] ?? '')));
  if ($order && $order->get_meta('_rumble_popup_master_source_order_ids')) $order = false;
  if (!$order) wp_die('This order link is invalid. Please contact The Bear Traxs.', 'Order not found', ['response'=>404]);
  if (isset($_GET['rumble_order_image'])) rumble_customer_order_image($order);
  if ($_SERVER['REQUEST_METHOD'] === 'GET') rumble_record_customer_order_view($order, sanitize_text_field(wp_unslash($_GET['notice'] ?? '')));
  rumble_render_customer_order($order);
  exit;
}
add_action('template_redirect', 'rumble_handle_customer_order', 0);
