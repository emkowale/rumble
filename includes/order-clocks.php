<?php
if (!defined('ABSPATH')) exit;

// Real UTC timestamps throughout. Older status history used WP local timestamps;
// leave those records intact rather than guessing missing/truncated intervals.
function rumble_order_clock_rollout(){
  $started = (int) get_option('rumble_order_clock_started_at', 0);
  if (!$started) {
    add_option('rumble_order_clock_started_at', time(), '', false);
    $started = (int) get_option('rumble_order_clock_started_at');
  }
  return $started;
}
add_action('init', 'rumble_order_clock_rollout', 5);

function rumble_order_clock_group($status){
  $status = preg_replace('/^wc-/', '', sanitize_key((string) $status));
  if (in_array($status, ['on-hold', 'ecom', 'on-order', 'processing'], true)) return 'production';
  if (in_array($status, ['rumble-draft', 'checkout-draft', 'draft', 'art-approval', 'quote', 'rumble_quote'], true)) return 'preproduction';
  if (in_array($status, ['ready-pickup', 'ready-delivery', 'ready-ship'], true)) return 'fulfillment';
  return ''; // Investigating, payment/invoicing, terminal and unknown statuses.
}

function rumble_order_clock_state(WC_Order $order, $now = null, $initial_status = null){
  $state = $order->get_meta('_rumble_order_clock');
  if (is_array($state) && ($state['version'] ?? 0) === 1) return $state;
  $now = $now === null ? time() : (int) $now;
  $created = $order->get_date_created();
  $created_at = $created ? $created->getTimestamp() : $now;
  $rollout = rumble_order_clock_rollout();
  $started = min($now, max($rollout, $created_at));
  return [
    'version' => 1,
    'tracked_from' => $started,
    'partial_history' => $created_at < $rollout,
    'status' => $initial_status === null ? $order->get_status() : $initial_status,
    'entered_at' => $started,
    'entered_by' => 0,
    'status_seconds' => [],
  ];
}

// Runs for new orders, including drafts, using WooCommerce CRUD (HPOS safe).
function rumble_order_clock_initialize($order){
  if (!$order instanceof WC_Order || $order->get_id()) return;
  $now = time();
  $state = rumble_order_clock_state($order, $now);
  // The intake form can backdate date_created to midnight or an earlier day.
  // Start at the actual save, never invent time before this order existed here.
  $state['tracked_from'] = $now;
  $state['entered_at'] = $now;
  $state['entered_by'] = get_current_user_id();
  $order->update_meta_data('_rumble_order_clock', $state);
}
add_action('woocommerce_before_order_object_save', 'rumble_order_clock_initialize');

// Called by the existing status-history writer. Each transition closes the old
// interval and opens the new one; repeated visits accumulate instead of reset.
function rumble_order_clock_transition(WC_Order $order, $old_status, $new_status, $now = null){
  $now = $now === null ? time() : (int) $now;
  $state = rumble_order_clock_state($order, $now, $old_status);
  if ($state['status'] === $new_status) return []; // Duplicate notification.
  $entered = (int) $state['entered_at'];
  $now = max($entered, $now);
  $status = $state['status'];
  $state['status_seconds'][$status] = (int) ($state['status_seconds'][$status] ?? 0) + ($now - $entered);
  $interval = [
    'from_entered_at_utc' => $entered,
    'from_exited_at_utc' => $now,
    'from_entered_by' => (int) $state['entered_by'],
    'at_utc' => $now,
  ];
  $state['status'] = $new_status;
  $state['entered_at'] = $now;
  $state['entered_by'] = get_current_user_id();
  $order->update_meta_data('_rumble_order_clock', $state);
  return $interval;
}

function rumble_order_clock_snapshot(WC_Order $order, $now = null){
  $now = $now === null ? time() : (int) $now;
  $state = rumble_order_clock_state($order, $now);
  $seconds = $state['status_seconds'];
  $seconds[$state['status']] = (int) ($seconds[$state['status']] ?? 0) + max(0, $now - (int) $state['entered_at']);
  $clocks = ['production' => 0, 'preproduction' => 0, 'fulfillment' => 0];
  $paused = 0;
  foreach ($seconds as $status => $duration) {
    $group = rumble_order_clock_group($status);
    if ($group !== '') $clocks[$group] += $duration;
    if ($group !== 'production') $paused += $duration;
  }
  return array_merge($state, [
    'seconds' => $clocks,
    'status_seconds' => $seconds,
    'production_paused_seconds' => $paused,
    'production_running' => rumble_order_clock_group($state['status']) === 'production',
  ]);
}
