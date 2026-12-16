<?php
if (!defined('ABSPATH')) exit;

function rumble_register_cpt(){
  register_post_type('rumble_quote', [
    'labels' => [
      'name' => 'Rumble Quotes',
      'singular_name' => 'Rumble Quote',
    ],
    'public' => false,
    'show_ui' => true,
    'show_in_menu' => false,
    'supports' => ['title'],
  ]);
}

function rumble_register_order_statuses(){
  $statuses = [
    'wc-prospect' => ['label' => 'Prospects', 'public' => false],
    'wc-rumble-draft' => ['label' => 'Draft', 'public' => false],
    'wc-art-approval' => ['label' => 'Design Approval', 'public' => true],
    'wc-quote' => ['label' => 'Quote', 'public' => true],
    'wc-waiting-payment' => ['label' => 'Waiting for payment', 'public' => true],
    'wc-investigating' => ['label' => 'Investigating', 'public' => true],
    // Existing imported orders still carry this status. Register it so WooCommerce
    // can load those records, but keep it out of all status controls.
    'wc-ecom' => ['label' => 'Order Goods', 'public' => false, 'legacy' => true],
    'wc-on-order' => ['label' => 'On Order', 'public' => true],
    'wc-ready-pickup' => ['label' => 'Ready for Pickup', 'public' => true],
    'wc-ready-ship' => ['label' => 'Ready for Ship', 'public' => true],
    'wc-ready-delivery' => ['label' => 'Ready for Delivery', 'public' => true],
  ];

  foreach ($statuses as $status => $args) {
    register_post_status($status, [
      'label' => $args['label'],
      'public' => $args['public'],
      'exclude_from_search' => false,
      'show_in_admin_all_list' => empty($args['legacy']),
      'show_in_admin_status_list' => empty($args['legacy']),
      'label_count' => _n_noop($args['label'].' <span class="count">(%s)</span>', $args['label'].' <span class="count">(%s)</span>'),
    ]);
  }
}

add_filter('wc_order_statuses', function($statuses){
  $next = [];
  foreach ($statuses as $status => $label) {
    // Keep old records readable in reports, but never expose the retired
    // Popup Store status as a selectable WooCommerce status.
    if ($status === 'wc-ecom') continue;
    if ($status === 'wc-pending') {
      $next['wc-prospect'] = 'Prospects';
      $next['wc-rumble-draft'] = 'Draft';
      $next['wc-art-approval'] = 'Design Approval';
      $next['wc-quote'] = 'Quote';
      $next[$status] = 'Needs Invoicing';
      $next['wc-waiting-payment'] = 'Waiting for payment';
      $next['wc-investigating'] = 'Investigating';
      continue;
    }
    if ($status === 'wc-on-hold') {
      $next[$status] = 'Order Goods';
      $next['wc-on-order'] = 'On Order';
      continue;
    }
    if ($status === 'wc-processing') {
      $next['wc-ready-pickup'] = 'Ready for Pickup';
      $next['wc-ready-ship'] = 'Ready for Ship';
      $next['wc-ready-delivery'] = 'Ready for Delivery';
      $next[$status] = $label;
      continue;
    }
    $next[$status] = $label;
  }
  if (!isset($next['wc-rumble-draft'])) $next['wc-rumble-draft'] = 'Draft';
  if (!isset($next['wc-prospect'])) $next['wc-prospect'] = 'Prospects';
  if (!isset($next['wc-art-approval'])) $next['wc-art-approval'] = 'Design Approval';
  if (!isset($next['wc-quote'])) $next['wc-quote'] = 'Quote';
  if (!isset($next['wc-waiting-payment'])) $next['wc-waiting-payment'] = 'Waiting for payment';
  if (!isset($next['wc-investigating'])) $next['wc-investigating'] = 'Investigating';
  if (!isset($next['wc-on-order'])) $next['wc-on-order'] = 'On Order';
  if (!isset($next['wc-ready-pickup'])) $next['wc-ready-pickup'] = 'Ready for Pickup';
  if (!isset($next['wc-ready-ship'])) $next['wc-ready-ship'] = 'Ready for Ship';
  if (!isset($next['wc-ready-delivery'])) $next['wc-ready-delivery'] = 'Ready for Delivery';
  return $next;
});
