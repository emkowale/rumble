<?php
if (!defined('ABSPATH')) exit;

function rumble_invoice_billing_fields(): array {
  return ['company' => 'Company', 'first_name' => 'First name', 'last_name' => 'Last name', 'phone' => 'Phone',
    'address_1' => 'Billing street', 'address_2' => 'Address line 2', 'city' => 'City', 'state' => 'State / province code',
    'postcode' => 'Postal code', 'country' => 'Country code (US, CA, etc.)'];
}

function rumble_render_invoice_billing_form(int $invoice_id, WC_Order $order): void {
  $url = add_query_arg('invoice_id', $invoice_id, home_url('/rumble/invoice/'));
  $logo_url = rumble_logo_url();
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload = array_merge(is_array($payload) ? $payload : [], rumble_new_order_payload_from_order($order));
  $payload['email'] = rumble_order_email_recipients($order);
  $value = function($key, $default = '') use ($payload) { return rumble_clean($payload[$key] ?? $default); };
  ?>
  <section class="rumble-panel rumble-order-screen" id="new-order" aria-labelledby="rumble-new-order-title">
    <div class="rumble-order-header">
      <div></div>
      <?php if ($logo_url): ?><img src="<?php echo esc_url($logo_url); ?>" alt="The Bear Traxs"><?php endif; ?>
      <?php $store_address = rumble_store_address_lines(); ?>
      <address><strong><?php echo esc_html($store_address[0] ?? ''); ?></strong><span><?php echo esc_html($store_address[1] ?? ''); ?></span><span><?php echo esc_html(rumble_store_phone()); ?></span><span>info@thebeartraxs.com</span></address>
    </div>
    <div class="rumble-section-head"><div>
      <h2 id="rumble-new-order-title">Edit Customer Info</h2>
      <label class="rumble-quote-toggle"><input type="checkbox" disabled <?php checked($order->has_status('art-approval')); ?>> Design Approval</label>
      <label class="rumble-quote-toggle"><input type="checkbox" disabled <?php checked($order->has_status('quote')); ?>> Quote</label>
    </div><div class="rumble-order-actions">
      <button type="submit" form="rumble-new-order-form">Save</button>
      <a class="rumble-edit-order-link" href="<?php echo esc_url($url); ?>">Cancel</a>
    </div></div>
    <form id="rumble-new-order-form" class="rumble-order-form" data-rumble-customer-info method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
      <?php wp_nonce_field('rumble_invoice_billing_' . $invoice_id); ?>
      <input type="hidden" name="action" value="rumble_invoice_billing_save">
      <input type="hidden" name="invoice_id" value="<?php echo esc_attr((string) $invoice_id); ?>">
      <?php rumble_render_order_customer_fields($value, $order, true); ?>
      <div class="rumble-order-actions rumble-order-actions-bottom"><button type="submit">Save</button><a class="rumble-edit-order-link" href="<?php echo esc_url($url); ?>">Cancel</a></div>
    </form>
  </section>
  <?php
}

/** Change contact data only: never recalculate totals, change status or copy shipping. */
function rumble_invoice_apply_billing(int $invoice_id, WC_Order $order, array $billing, array $emails): void {
  $before = $order->get_address('billing');
  $old_recipients = rumble_order_email_recipients($order);
  $billing['email'] = $emails[0];
  $order->set_address($billing, 'billing');
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload = is_array($payload) ? $payload : [];
  foreach (['company' => 'company', 'first_name' => 'buyer_first', 'last_name' => 'buyer_last', 'phone' => 'phone',
    'address_1' => 'billing_street', 'city' => 'billing_city', 'state' => 'billing_state', 'postcode' => 'billing_zip'] as $key => $payload_key) {
    $payload[$payload_key] = $billing[$key];
  }
  $payload['email'] = implode(', ', $emails);
  $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
  $order->save();
  $name = trim($billing['company']) ?: trim($billing['first_name'] . ' ' . $billing['last_name']);
  wp_update_post(['ID' => $invoice_id, 'post_title' => 'Invoice for ' . $name]);
  foreach (['customer_name' => $name, 'customer_email' => $emails[0], 'customer_emails' => implode(', ', $emails)] as $key => $value) {
    update_post_meta($invoice_id, '_rumble_invoice_' . $key, $value);
  }
  $changed = [];
  foreach ($billing as $key => $value) if ((string) ($before[$key] ?? '') !== $value) $changed[] = $key;
  if ($old_recipients !== implode(', ', $emails)) $changed[] = 'email recipients';
  if ($changed) {
    $note = 'Billing contact updated by ' . rumble_current_user_first_name() . ' on linked order and invoice. Changed: ' . implode(', ', array_unique($changed)) . '.';
    $order->add_order_note($note);
    rumble_invoice_add_system_note($invoice_id, $note);
  }
}

function rumble_invoice_billing_save(): void {
  if (!rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) wp_die('Unauthorized.', '', ['response' => 403]);
  $invoice_id = absint($_POST['invoice_id'] ?? 0);
  check_admin_referer('rumble_invoice_billing_' . $invoice_id);
  $invoice = get_post($invoice_id);
  if (!$invoice || $invoice->post_type !== RUMBLE_INVOICE_POST_TYPE) wp_die('Invoice not found.', '', ['response' => 404]);
  $order = wc_get_order(absint(rumble_invoice_meta($invoice_id, 'order_id', 0)));
  if (!$order instanceof WC_Order) wp_die('Linked order not found.', '', ['response' => 404]);
  if (isset($_POST['billing'])) {
    $raw = wp_unslash($_POST['billing']);
  } else {
    $raw = $order->get_address('billing');
    foreach (['company' => 'company', 'first_name' => 'buyer_first', 'last_name' => 'buyer_last', 'phone' => 'phone',
      'address_1' => 'billing_street', 'city' => 'billing_city', 'state' => 'billing_state', 'postcode' => 'billing_zip'] as $key => $field) {
      $raw[$key] = wp_unslash($_POST[$field] ?? null);
    }
  }
  if (!is_array($raw)) wp_die('Invalid billing details.');
  $billing = [];
  foreach (rumble_invoice_billing_fields() as $key => $label) {
    if (!isset($raw[$key]) || !is_string($raw[$key])) wp_die('Invalid billing details.');
    $billing[$key] = sanitize_text_field($raw[$key]);
  }
  $billing['country'] = strtoupper($billing['country']);
  if ($billing['country'] !== '' && !array_key_exists($billing['country'], WC()->countries->get_countries())) wp_die('Enter a valid two-letter country code.');
  if ($billing['company'] === '' && trim($billing['first_name'] . ' ' . $billing['last_name']) === '') wp_die('Enter a billing name or company.');
  $primary = wp_unslash($_POST['email'] ?? $_POST['customer_email'] ?? '');
  $extra = wp_unslash($_POST['email_extra'] ?? []);
  if (!is_string($primary) || !is_array($extra)) wp_die('Enter a valid address in each email box.');
  $fields = array_merge([$primary], $extra);
  foreach ($fields as $field) if (!is_string($field) || !is_email(trim($field))) wp_die('Enter a valid address in each email box.');
  $emails = rumble_email_addresses(implode(', ', $fields));
  if (!$emails) wp_die('Enter a valid billing email.');
  $result = rumble_invoice_with_lock('billing-' . $invoice_id, function() use ($invoice_id, $billing, $emails) {
    $order = wc_get_order(absint(rumble_invoice_meta($invoice_id, 'order_id', 0)));
    if (!$order instanceof WC_Order) return new WP_Error('missing_order', 'Linked order not found.');
    rumble_invoice_apply_billing($invoice_id, $order, $billing, $emails);
    return true;
  });
  if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()));
  wp_safe_redirect(add_query_arg('invoice_id', $invoice_id, home_url('/rumble/invoice/')));
  exit;
}
add_action('admin_post_rumble_invoice_billing_save', 'rumble_invoice_billing_save');
