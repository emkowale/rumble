<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/invoice-card-payments.php';

function rumble_invoice_manual_payments(int $invoice_id): array {
  $payments = rumble_invoice_meta($invoice_id, 'manual_payments', []);
  return is_array($payments) ? $payments : [];
}

function rumble_invoice_payment_methods(): array {
  return ['cash' => 'Cash', 'check' => 'Check', 'charge' => 'Debit/Credit Card', 'other' => 'Other'];
}

function rumble_invoice_validate_received_payment(array $input, float $balance) {
  $raw = trim((string) ($input['amount'] ?? ''));
  $decimals = wc_get_price_decimals();
  if (!preg_match('/^\d+(?:\.\d{1,' . max(1, $decimals) . '})?$/D', $raw)) return new WP_Error('amount', 'Enter a valid positive payment amount.');
  $amount = round((float) $raw, $decimals);
  if (!is_finite($amount) || $amount <= 0 || $amount > round($balance, $decimals)) return new WP_Error('amount', 'The payment must be greater than zero and cannot exceed the balance due.');
  $method = (string) ($input['method'] ?? '');
  if (!isset(rumble_invoice_payment_methods()[$method])) return new WP_Error('method', 'Select a payment method.');
  $date = (string) ($input['date'] ?? '');
  $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
  if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > current_time('Y-m-d')) return new WP_Error('date', 'Enter a valid payment date that is not in the future.');
  return ['amount' => $amount, 'method' => $method, 'date' => $date,
    'reference' => sanitize_text_field($input['reference'] ?? ''),
    'note' => sanitize_textarea_field($input['note'] ?? '')];
}

function rumble_handle_receive_invoice_payment(): void {
  if (!rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) wp_die('Unauthorized', '', ['response' => 403]);
  check_admin_referer('rumble_receive_invoice_payment');
  $invoice_id = absint($_POST['invoice_id'] ?? 0);
  if (get_post_type($invoice_id) !== RUMBLE_INVOICE_POST_TYPE) wp_die('Invoice not found.', '', ['response' => 404]);
  $input = wp_unslash($_POST);
  $request_id = (string) ($input['request_id'] ?? '');
  if (!preg_match('/^[a-f0-9-]{36}$/D', $request_id)) wp_die('Invalid payment request.', '', ['response' => 400]);
  $url = add_query_arg('invoice_id', $invoice_id, home_url('/rumble/invoice/'));
  // add_option provides an atomic per-invoice lock across simultaneous form submissions.
  $lock = 'rumble_receive_payment_lock_' . $invoice_id;
  if (!add_option($lock, time(), '', false)) wp_die('Another payment is being recorded. Please reload the invoice and try again.', '', ['response' => 409]);
  $error = '';
  try {
    $payments = rumble_invoice_manual_payments($invoice_id);
    $duplicate = false;
    foreach ($payments as $payment) if (($payment['id'] ?? '') === $request_id) $duplicate = true;
    if (($input['method'] ?? '') === 'charge') {
      $error = 'Use the Debit/Credit Card fields in Receive Payment to process the card.';
    } elseif (!$duplicate) {
      $balance = max(0, (float) rumble_invoice_meta($invoice_id, 'total', 0) - rumble_invoice_payment_total($invoice_id));
      $payment = rumble_invoice_validate_received_payment($input, $balance);
      if (is_wp_error($payment)) {
        $error = $payment->get_error_message();
      } else {
        $payment['id'] = $request_id;
        $payment['recorded_by'] = get_current_user_id();
        $receiver = wp_get_current_user();
        $payment['received_by_name'] = $receiver->display_name ?: $receiver->user_login;
        $payment['recorded_at'] = current_time('mysql');
        $payments[] = $payment;
        if (!update_post_meta($invoice_id, '_rumble_invoice_manual_payments', $payments)) {
          $error = 'Payment could not be saved. Please reload the invoice before trying again.';
        } else {
          $message = sprintf('%s payment of %s received on %s by %s.', rumble_invoice_payment_methods()[$payment['method']], rumble_invoice_plain_money($payment['amount']), $payment['date'], $payment['received_by_name']);
          if ($payment['reference'] !== '') $message .= ' Reference: ' . $payment['reference'] . '.';
          if ($payment['note'] !== '') $message .= ' ' . $payment['note'];
          rumble_invoice_add_note($invoice_id, $message, false);
          if (round($balance - $payment['amount'], wc_get_price_decimals()) <= 0) {
            rumble_invoice_mark_paid($invoice_id);
          } else {
            update_post_meta($invoice_id, '_rumble_invoice_status', 'Partially Paid');
            delete_post_meta($invoice_id, '_rumble_invoice_paid_at');
          }
          rumble_invoice_advance_paid_order($invoice_id);
          $order_id = absint(rumble_invoice_meta($invoice_id, 'order_id', 0));
          $order = $order_id ? wc_get_order($order_id) : false;
          if ($order instanceof WC_Order) $order->add_order_note('Rumble invoice #' . $invoice_id . ': ' . $message, false, true);
        }
      }
    }
  } finally {
    delete_option($lock);
  }
  wp_safe_redirect(add_query_arg($error !== '' ? ['payment_error' => $error] : ['payment_received' => '1'], $url));
  exit;
}
add_action('admin_post_rumble_receive_invoice_payment', 'rumble_handle_receive_invoice_payment');

function rumble_render_invoice_payments(int $invoice_id): void {
  $total = (float) rumble_invoice_meta($invoice_id, 'total', 0);
  $received = rumble_invoice_payment_total($invoice_id);
  $balance = max(0, round($total - $received, wc_get_price_decimals()));
  $methods = rumble_invoice_payment_methods();
  $receiver = wp_get_current_user();
  ?>
  <?php if (!empty($_GET['payment_received']) || !empty($_GET['payment_error'])): ?>
  <div class="rumble-panel" id="rumble-invoice-payments">
    <?php if (!empty($_GET['payment_received'])): ?><p role="status">Payment saved in private notes.</p><?php endif; ?>
    <?php if (!empty($_GET['payment_error'])): ?><p role="alert" data-rumble-payment-error><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['payment_error']))); ?></p><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if (rumble_invoice_pending_payment($invoice_id)): ?><p class="rumble-panel">A card payment is under review in Authorize.Net. Confirm its status before collecting another payment.</p><?php endif; ?>
  <?php if (rumble_invoice_pending_payment($invoice_id) || $balance <= 0 || !rumble_invoices_current_user_can_access() || rumble_invoices_use_freshbooks()) return; ?>
  <template id="rumble-receive-payment-template">
    <section class="rumble-dialog rumble-payment-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-payment-title" tabindex="-1">
      <header><h2 id="rumble-payment-title">Receive Payment</h2></header>
      <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
        <?php wp_nonce_field('rumble_receive_invoice_payment'); ?>
        <input type="hidden" name="action" value="rumble_receive_invoice_payment">
        <input type="hidden" name="invoice_id" value="<?php echo esc_attr((string) $invoice_id); ?>">
        <input type="hidden" name="request_id" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
        <div class="rumble-payment-fields">
          <label>Amount<input name="amount" type="number" min="<?php echo esc_attr((string) pow(10, -wc_get_price_decimals())); ?>" max="<?php echo esc_attr(wc_format_decimal($balance, wc_get_price_decimals())); ?>" step="<?php echo esc_attr((string) pow(10, -wc_get_price_decimals())); ?>" value="<?php echo esc_attr(wc_format_decimal($balance, wc_get_price_decimals())); ?>" required></label>
          <label>Method<select name="method" required><?php foreach ($methods as $key => $label): ?><option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
          <label>Date<input name="date" type="date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>" max="<?php echo esc_attr(current_time('Y-m-d')); ?>" required></label>
          <label>Private note <span>(optional)</span><textarea name="note" rows="2" maxlength="2000" placeholder="Check number, reference, or payment details"></textarea></label>
          <small>Received by <?php echo esc_html($receiver->display_name ?: $receiver->user_login); ?></small>
          <fieldset data-rumble-card-fields hidden disabled>
            <legend>Debit/Credit Card</legend>
            <label>Card number<input data-rumble-card-number type="text" inputmode="numeric" autocomplete="cc-number" maxlength="23" required></label>
            <div class="rumble-card-row"><label>Expiration<input data-rumble-card-expiry type="text" inputmode="numeric" autocomplete="cc-exp" placeholder="MM / YY" maxlength="9" required></label>
            <label>CVV2<input data-rumble-card-cvv type="password" inputmode="numeric" autocomplete="cc-csc" maxlength="4" required></label></div>
            <label>Billing ZIP/postal code (optional)<input name="billing_zip" type="text" autocomplete="off" value="" maxlength="20"></label>
          </fieldset>
        </div>
        <footer><button type="button" data-rumble-dialog-secondary data-rumble-payment-cancel>Cancel</button><button type="submit">Save Payment</button></footer>
      </form>
    </section>
  </template>
  <?php
}
