<?php
if (!defined('ABSPATH')) exit;

function rumble_invoice_reporting_current_user_can_access(): bool {
  return rumble_current_user_can_access() && rumble_current_user_has_setting('invoice_reporting_users');
}

/** Read confirmed receipts only; opening a report must never sync or change a payment. */
function rumble_invoice_reporting_order_received(WC_Order $order, DateTimeImmutable $as_of): float {
  if ($order->has_status(['cancelled', 'failed', 'refunded', 'pending', 'on-hold']) || $order->get_meta('_authnet_charge_captured') === 'no') return 0;
  $paid_at = $order->get_date_paid();
  if (!$paid_at || $paid_at->getTimestamp() > $as_of->getTimestamp()) return 0;
  return max(0, (float) $order->get_total() - (float) $order->get_total_refunded());
}

/** Invoice-month cohorts: received + outstanding = billed, without counting receipts twice. */
function rumble_invoice_reporting_data(?DateTimeImmutable $as_of = null): array {
  $as_of = $as_of ?: current_datetime();
  $start = $as_of->setDate((int) $as_of->format('Y'), 1, 1)->setTime(0, 0);
  $months = [];
  for ($month = 1; $month <= (int) $as_of->format('n'); $month++) {
    $date = $start->setDate((int) $start->format('Y'), $month, 1);
    $months[$date->format('Y-m')] = ['label' => $date->format('M'), 'billed' => 0.0, 'received' => 0.0, 'outstanding' => 0.0, 'count' => 0];
  }
  $invoices = get_posts([
    'post_type' => RUMBLE_INVOICE_POST_TYPE, 'post_status' => 'publish', 'numberposts' => -1,
    'date_query' => [['column' => 'post_date', 'after' => $start->format('Y-m-d H:i:s'), 'before' => $as_of->format('Y-m-d H:i:s'), 'inclusive' => true]],
  ]);
  $payments = [];
  // WooCommerce's order API supports both legacy storage and HPOS.
  if ($invoices) foreach (wc_get_orders(['limit' => -1, 'meta_key' => '_rumble_invoice_payment_for', 'meta_compare' => 'EXISTS']) as $payment) {
    $payments[absint($payment->get_meta('_rumble_invoice_payment_for'))][] = $payment;
  }
  $currency = get_woocommerce_currency();
  $excluded_currency = 0;
  foreach ($invoices as $invoice) {
    $id = (int) $invoice->ID;
    $key = substr($invoice->post_date, 0, 7);
    if (!isset($months[$key])) continue;
    $order_id = absint(rumble_invoice_meta($id, 'order_id', 0));
    $order = $order_id ? wc_get_order($order_id) : false;
    if ($order instanceof WC_Order && $order->get_currency() !== $currency) { $excluded_currency++; continue; }
    $manual = rumble_invoice_manual_payments($id);
    $received = 0.0;
    foreach ($manual as $payment) {
      $date = (string) ($payment['date'] ?? '');
      if ($date !== '' && $date <= $as_of->format('Y-m-d')) $received += max(0, (float) ($payment['amount'] ?? 0));
    }
    foreach ($payments[$id] ?? [] as $payment) {
      if ($payment->get_currency() === $currency) $received += rumble_invoice_reporting_order_received($payment, $as_of);
    }
    // Match the legacy fallback used by invoice balances, without double-counting a payment order.
    if (!$manual && empty($payments[$id]) && $order instanceof WC_Order && $order->get_transaction_id()) {
      $received = rumble_invoice_reporting_order_received($order, $as_of);
    }
    // Unsent drafts are not billed. A confirmed payment also establishes an issued invoice.
    $sent_at = (string) rumble_invoice_meta($id, 'sent_at', '');
    if (($sent_at === '' || $sent_at > $as_of->format('Y-m-d H:i:s')) && $received <= 0) continue;
    $total = max(0, round((float) rumble_invoice_meta($id, 'total', 0), wc_get_price_decimals()));
    $received = min($total, round($received, wc_get_price_decimals()));
    $months[$key]['billed'] += $total;
    $months[$key]['received'] += $received;
    $months[$key]['outstanding'] += $total - $received;
    $months[$key]['count']++;
  }
  $totals = [];
  foreach (['billed', 'received', 'outstanding', 'count'] as $field) $totals[$field] = array_sum(array_column($months, $field));
  return compact('months', 'totals', 'start', 'as_of', 'currency', 'excluded_currency');
}

function rumble_render_invoice_reporting_screen(): void {
  if (!rumble_invoice_reporting_current_user_can_access()) wp_die('You do not have access to Rumble invoice reporting.', 'Rumble Access Denied', ['response' => 403]);
  $report = rumble_invoice_reporting_data();
  $months = $report['months'];
  $totals = $report['totals'];
  $money = static function($amount) use ($report) { return wc_price($amount, ['currency' => $report['currency']]); };
  $maximum = max(1, max(array_column($months, 'billed')));
  $step = pow(10, floor(log10($maximum)));
  $maximum = ceil($maximum / $step) * $step;
  $width = max(560, count($months) * 80 + 110);
  $plot_width = $width - 120;
  $column_width = $plot_width / count($months);
  ?>
  <section class="rumble-hero"><div><h1>Invoice Reporting</h1><p>Year to date · <?php echo esc_html($report['start']->format('M j') . ' – ' . $report['as_of']->format('M j, Y')); ?></p></div></section>
  <section class="rumble-invoice-report" aria-label="Invoice income summary">
    <?php if (rumble_invoices_use_freshbooks()): ?><p class="rumble-panel">These totals cover Rumble invoices only. FreshBooks invoices and payments are not included.</p><?php endif; ?>
    <?php if ($report['excluded_currency']): ?><p class="rumble-panel">Invoices in other currencies are excluded. This report is in <?php echo esc_html($report['currency']); ?>.</p><?php endif; ?>
    <div class="rumble-income-totals">
      <?php foreach (['received' => 'Received', 'outstanding' => 'Billed · unpaid', 'billed' => 'Total billed'] as $field => $label): ?>
      <div class="rumble-panel rumble-income-total rumble-income-total--<?php echo esc_attr($field); ?>"><span><?php echo esc_html($label); ?></span><strong><?php echo wp_kses_post($money($totals[$field])); ?></strong><small><?php echo $field === 'billed' ? esc_html($totals['count'] . ' invoices · ' . $report['currency']) : 'Against this year’s invoices'; ?></small></div>
      <?php endforeach; ?>
    </div>
    <section class="rumble-panel rumble-income-panel" aria-labelledby="rumble-income-heading">
      <div class="rumble-section-head"><h2 id="rumble-income-heading">Invoice income</h2><span><?php echo esc_html($report['as_of']->format('Y') . ' · ' . $report['currency']); ?></span></div>
      <div class="rumble-income-legend"><span><i class="rumble-income-key--received" aria-hidden="true"></i>Received</span><span><i class="rumble-income-key--outstanding" aria-hidden="true"></i>Billed · unpaid</span></div>
      <p id="rumble-income-description" class="rumble-income-copy">Each bar groups invoices by their creation month. Green is received to date; the hollow portion is still unpaid. The full bar is total billed. Unsent drafts are excluded. Amounts include invoice tax and shipping.</p>
      <?php if (!$totals['count']): ?><p class="rumble-income-empty" role="status">No billed Rumble invoices yet this year.</p><?php endif; ?>
      <div class="rumble-income-chart-scroll" tabindex="0" role="region" aria-label="Monthly income chart; scroll horizontally on smaller screens">
        <svg class="rumble-income-chart" viewBox="0 0 <?php echo (int) $width; ?> 340" style="min-width:<?php echo (int) $width; ?>px" role="img" aria-labelledby="rumble-income-heading rumble-income-description">
          <?php for ($tick = 0; $tick <= 4; $tick++): $y = 280 - $tick * 60; ?>
          <line x1="100" y1="<?php echo (int) $y; ?>" x2="<?php echo (int) ($width - 20); ?>" y2="<?php echo (int) $y; ?>" class="rumble-income-grid" />
          <text x="88" y="<?php echo (int) ($y + 4); ?>" text-anchor="end" class="rumble-income-axis"><?php echo esc_html(number_format_i18n($maximum * $tick / 4, $maximum < 10 ? 2 : 0)); ?></text>
          <?php endfor; ?>
          <?php $index = 0; foreach ($months as $month):
            $x = 100 + $column_width * $index++ + $column_width * .25;
            $bar_width = $column_width * .5;
            $received_height = $month['received'] / $maximum * 240;
            $unpaid_height = $month['outstanding'] / $maximum * 240;
            $billed_y = 280 - $received_height - $unpaid_height;
            $description = $month['label'] . ': Received ' . wp_strip_all_tags($money($month['received'])) . '; billed unpaid ' . wp_strip_all_tags($money($month['outstanding'])) . '; total billed ' . wp_strip_all_tags($money($month['billed']));
          ?>
          <g><title><?php echo esc_html(html_entity_decode($description, ENT_QUOTES, 'UTF-8')); ?></title>
            <?php if ($unpaid_height > 0): ?><rect x="<?php echo esc_attr((string) $x); ?>" y="<?php echo esc_attr((string) $billed_y); ?>" width="<?php echo esc_attr((string) $bar_width); ?>" height="<?php echo esc_attr((string) $unpaid_height); ?>" class="rumble-income-bar--outstanding" /><?php endif; ?>
            <?php if ($received_height > 0): ?><rect x="<?php echo esc_attr((string) $x); ?>" y="<?php echo esc_attr((string) (280 - $received_height)); ?>" width="<?php echo esc_attr((string) $bar_width); ?>" height="<?php echo esc_attr((string) $received_height); ?>" class="rumble-income-bar--received" /><?php endif; ?>
            <text x="<?php echo esc_attr((string) ($x + $bar_width / 2)); ?>" y="309" text-anchor="middle" class="rumble-income-axis"><?php echo esc_html($month['label']); ?></text>
          </g>
          <?php endforeach; ?>
        </svg>
      </div>
      <details class="rumble-income-breakdown"><summary>Monthly totals</summary>
        <div class="rumble-income-table-scroll" tabindex="0" role="region" aria-label="Monthly invoice totals">
          <table class="rumble-income-table"><caption class="screen-reader-text">Year-to-date invoice totals in <?php echo esc_html($report['currency']); ?></caption><thead><tr><th scope="col">Month</th><th scope="col">Received</th><th scope="col">Billed · unpaid</th><th scope="col">Total billed</th></tr></thead><tbody>
          <?php foreach ($months as $month): ?><tr><th scope="row"><?php echo esc_html($month['label']); ?></th><?php foreach (['received', 'outstanding', 'billed'] as $field): ?><td><?php echo wp_kses_post($money($month[$field])); ?></td><?php endforeach; ?></tr><?php endforeach; ?>
          </tbody><tfoot><tr><th scope="row">Year to date</th><?php foreach (['received', 'outstanding', 'billed'] as $field): ?><td><?php echo wp_kses_post($money($totals[$field])); ?></td><?php endforeach; ?></tr></tfoot></table>
        </div>
      </details>
    </section>
  </section>
  <?php
}
