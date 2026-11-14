<?php
if (!defined('ABSPATH')) exit;

/** Validate before sanitizing: never silently join or discard mistyped recipients. */
function rumble_email_addresses($value) {
  if (!is_string($value)) return false;
  if (trim($value) === '') return [];
  $addresses = [];
  foreach (explode(',', $value) as $part) {
    $email = trim($part);
    if (!$email || !is_email($email) || preg_match('/[\r\n]/', $email)) return false;
    $addresses[strtolower($email)] = $email;
  }
  return array_values($addresses);
}

/** The saved intake list is authoritative, including invalid historical input. */
function rumble_order_email_recipients($order): string {
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $raw = is_array($payload) && array_key_exists('email', $payload) ? $payload['email'] : $order->get_billing_email();
  $emails = rumble_email_addresses($raw);
  return $emails ? implode(', ', $emails) : '';
}

function rumble_invoice_email_recipients(int $invoice_id, string $fallback = ''): string {
  $order_id = (int) rumble_invoice_meta($invoice_id, 'order_id', 0);
  $order = $order_id ? wc_get_order($order_id) : false;
  if ($order instanceof WC_Order) return rumble_order_email_recipients($order);
  $raw = rumble_invoice_meta($invoice_id, 'customer_emails', '') ?: rumble_invoice_meta($invoice_id, 'customer_email', '') ?: $fallback;
  $emails = rumble_email_addresses($raw);
  return $emails ? implode(', ', $emails) : '';
}

/** One visible input per recipient; retain the established stored list format. */
function rumble_render_email_fields(string $value, string $name = 'email', bool $required = false): void {
  $emails = array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen')) ?: [''];
  $id = 'rumble-' . $name;
  ?>
  <div class="rumble-email-fields" data-rumble-email-fields>
    <label for="<?php echo esc_attr($id); ?>">Email</label>
    <div class="rumble-email-rows" data-rumble-email-rows>
      <?php foreach ($emails as $index => $email): ?>
        <div class="rumble-email-row">
          <input type="email" data-rumble-email-input name="<?php echo esc_attr($index === 0 ? $name : 'email_extra[]'); ?>" <?php if ($index === 0): ?>id="<?php echo esc_attr($id); ?>" <?php if ($required): ?>required<?php endif; ?><?php endif; ?> aria-label="<?php echo $index === 0 ? 'Primary email' : 'Additional email'; ?>" aria-describedby="<?php echo esc_attr($id . '-help'); ?>" placeholder="name@example.com" value="<?php echo esc_attr($email); ?>">
          <?php if ($index === 0): ?><button type="button" class="rumble-email-add" data-rumble-email-add aria-label="Add another email" title="Add another email">+</button><?php else: ?><button type="button" class="rumble-email-remove" data-rumble-email-remove aria-label="Remove this email" title="Remove this email">&times;</button><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <small id="<?php echo esc_attr($id . '-help'); ?>">All contacts receive emails. First is the billing contact.</small>
  </div>
  <?php
}
