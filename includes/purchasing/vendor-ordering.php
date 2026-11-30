<?php
if (!defined('ABSPATH')) exit;

function rumble_vendor_can_purchase() {
  return rumble_current_user_can_access() && rumble_current_user_has_setting('vendor_ordering_users');
}
function rumble_vendor_pos() {
  return get_posts(['post_type' => 'eject_po', 'post_status' => ['draft', 'publish'], 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'DESC']);
}
// Match regenerated editor item IDs by garment/size and existing color first.
function rumble_vendor_corrected_line($line, $requirements) {
  if (isset($requirements[$line['key']])) return $requirements[$line['key']];
  $candidates = array_values(array_filter($requirements, function($r) use ($line) {
    return $r['code'] === $line['code'] && $r['size'] === $line['size'];
  }));
  $exact = array_values(array_filter($candidates, function($r) use ($line) { return $r['color'] === $line['color']; }));
  if (count($exact) === 1) return $exact[0];
  $ids = array_map('intval', $line['item_ids'] ?? []); sort($ids);
  foreach ($candidates as $r) {
    $rids = array_map('intval', $r['item_ids']); sort($rids);
    if ($ids && $ids === $rids) return $r;
  }
  // The editor recreates rows in their original sequence. Only use that sequence
  // when all reserved garment/size rows have a corresponding current row.
  $old = [];
  foreach (rumble_vendor_pos() as $po) {
    if (get_post_meta($po->ID, '_rumble_vendor_cancelled', true)) continue;
    $raw = get_post_meta($po->ID, '_rumble_vendor_lines', true);
    foreach (is_array($raw) ? $raw : [] as $r) {
      if ((int)$r['order_id'] === (int)$line['order_id'] && $r['code'] === $line['code'] && $r['size'] === $line['size']) $old[$r['key']] = $r;
    }
  }
  $order = wc_get_order($line['order_id']);
  $stock = $order ? $order->get_meta('_rumble_stock_pulls', true) : [];
  foreach (is_array($stock) ? $stock : [] as $r) {
    if ($r['code'] === $line['code'] && $r['size'] === $line['size']) $old[$r['key']] = $r;
  }
  if (count($old) !== count($candidates)) return null;
  $old = array_values($old);
  $sort = function($a, $b) { return min($a['item_ids']) <=> min($b['item_ids']); };
  usort($old, $sort); usort($candidates, $sort);
  foreach ($old as $i=>$r) if ($r['key'] === $line['key']) return $candidates[$i];
  return null;
}
function rumble_vendor_lines($id) {
  $lines = get_post_meta($id, '_rumble_vendor_lines', true);
  if (!is_array($lines)) return [];
  // Drafts follow corrections to the same order items; issued purchases stay fixed.
  if (!get_post_meta($id, '_rumble_vendor_cart', true) || get_post_meta($id, '_po_number', true) || get_post_meta($id, '_ordered', true) || get_post_meta($id, '_rumble_vendor_cancelled', true)) return $lines;
  $requirements = [];
  foreach ($lines as &$line) {
    $oid = (int)$line['order_id'];
    if (!isset($requirements[$oid])) {
      $order = wc_get_order($oid);
      $requirements[$oid] = $order ? rumble_vendor_requirements($order) : [];
    }
    if (isset($requirements[$oid][$line['key']])) continue;
    $corrected = rumble_vendor_corrected_line($line, $requirements[$oid]);
    if ($corrected) {
      foreach (['key', 'item_ids', 'color', 'description', 'order_number'] as $field) $line[$field] = $corrected[$field];
    }
  }
  unset($line);
  return $lines;
}
function rumble_vendor_state($id) {
  if (get_post_meta($id, '_rumble_vendor_cancelled', true)) return 'Cancelled';
  if (!get_post_meta($id, '_ordered', true)) return get_post_meta($id, '_po_number', true) ? 'Ready for checkout' : 'Draft cart';
  $lines = rumble_vendor_lines($id);
  $qty = array_sum(array_column($lines, 'qty'));
  $received = array_sum(array_column($lines, 'received'));
  return $qty && $received >= $qty ? 'Received' : ($received ? 'Partially received' : 'Ordered');
}
function rumble_vendor_ordered_label($id, $state) {
  if (!get_post_meta($id, '_ordered', true)) return $state;
  $user_id = (int)get_post_meta($id, '_ordered_by_user_id', true);
  $user = $user_id ? get_userdata($user_id) : false;
  $name = $user ? ($user->first_name ?: $user->display_name) : ($user_id ? 'User #'.$user_id : 'unknown user');
  $saved = get_post_meta($id, '_ordered_at', true);
  $date = $saved ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $saved, wp_timezone()) : false;
  $label = 'Ordered by '.$name.($date ? ' on '.$date->format('m-d-y').' @ '.$date->format('g:iA') : ' (time not recorded)');
  return $label.($state !== 'Ordered' ? ' · '.$state : '');
}
function rumble_vendor_name($name) {
  $name = trim(sanitize_text_field($name));
  $key = strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
  $aliases = ['sanmar'=>'SanMar', 'onestop'=>'OneStop', 'ss'=>'S&S Activewear', 'ssactivewear'=>'S&S Activewear'];
  return $aliases[$key] ?? $name;
}
// Use the same size interpretation as the existing order's Consolidate Sizes action.
function rumble_vendor_requirements($order) {
  $result = [];
  foreach (rumble_consolidate_sizes_for_order($order) as $row) {
    // Internal decoration/service charges describe work on garments, not additional goods.
    if (strcasecmp(trim((string)$row['vendor']), 'The Bear Traxs') === 0 && trim((string)$row['item_code']) === '000') continue;
    $ids = $row['item_ids']; sort($ids);
    foreach (['adult', 'youth'] as $group) foreach ($row[$group] as $size => $qty) {
      if ($qty <= 0) continue;
      $key = hash('sha256', wp_json_encode([$ids, $row['item_code'], $row['color'], $group, (string)$size]));
      $result[$key] = ['key'=>$key, 'order_id'=>$order->get_id(), 'order_number'=>$order->get_order_number(), 'item_ids'=>$ids,
        'vendor'=>rumble_vendor_name($row['vendor']), 'code'=>$row['item_code'] ?: $row['title'], 'description'=>$row['title'], 'color'=>$row['color'],
        'size'=>($group === 'youth' ? 'Youth ' : '').$size, 'qty'=>(int)$qty, 'received'=>0];
    }
  }
  return $result;
}
function rumble_vendor_allocated($order_id, $key, $ordered_only = false) {
  $order = wc_get_order($order_id);
  $stock = $order ? $order->get_meta('_rumble_stock_pulls', true) : [];
  $qty = 0;
  $requirements = $order ? rumble_vendor_requirements($order) : [];
  $target = $requirements[$key] ?? [];
  if (is_array($stock)) {
    foreach ($stock as $pull) {
      $corrected = rumble_vendor_corrected_line($pull, $requirements);
      $matches = $pull['key'] === $key || ($corrected && $corrected['key'] === $key && $corrected['color'] === $pull['color']);
      if (!$matches && $target) {
        $matches = rumble_vendor_allocation_identity_matches($target, $pull);
      }
      if ($matches) $qty += (int)$pull['qty'];
    }
  }
  foreach (rumble_vendor_pos() as $po) {
    if (get_post_meta($po->ID, '_rumble_vendor_cancelled', true)) continue;
    if ($ordered_only && !get_post_meta($po->ID, '_ordered', true)) continue;
    foreach (rumble_vendor_lines($po->ID) as $line) {
      if ((int)$line['order_id'] !== (int)$order_id) continue;
      $matches = $line['key'] === $key;
      if (!$matches && $target) $matches = rumble_vendor_allocation_identity_matches($target, $line);
      if ($matches) $qty += (int)$line['qty'];
    }
  }
  return $qty;
}

/** Match allocations after an order edit replaces the original line IDs/keys. */
function rumble_vendor_allocation_identity_matches(array $required, array $allocation): bool {
  foreach (['vendor', 'code', 'color', 'size'] as $field) {
    if (strtolower(trim((string)($required[$field] ?? ''))) !== strtolower(trim((string)($allocation[$field] ?? '')))) return false;
  }
  return true;
}
function rumble_vendor_has_legacy($order_id) {
  // Legacy POs lack precise size allocations. Do not silently purchase those orders again.
  foreach (rumble_vendor_pos() as $po) {
    if (get_post_meta($po->ID, '_rumble_vendor_cart', true) || get_post_meta($po->ID, '_rumble_vendor_cancelled', true)) continue;
    if (in_array((int)$order_id, array_map('intval', (array)get_post_meta($po->ID, '_order_ids', true)), true)) return true;
  }
  return false;
}
function rumble_vendor_save_lines($id, array $lines) {
  update_post_meta($id, '_rumble_vendor_lines', wp_slash(array_values($lines)));
  update_post_meta($id, '_order_ids', array_values(array_unique(array_map('intval', array_column($lines, 'order_id')))));
  // Keep the existing PO item schema available to legacy reporting/readers.
  $items = [];
  foreach ($lines as $line) {
    $key = hash('sha256', wp_json_encode([$line['code'], $line['color'], $line['size']]));
    if (!isset($items[$key])) $items[$key] = ['vendor_item'=>$line['code'], 'product'=>$line['code'], 'color'=>$line['color'], 'size'=>$line['size'], 'qty'=>0, 'order_ids'=>[], 'order_qty'=>[]];
    $items[$key]['qty'] += $line['qty'];
    $oid = $line['order_id'];
    $items[$key]['order_ids'][$oid] = $oid;
    $items[$key]['order_qty'][$oid] = ($items[$key]['order_qty'][$oid] ?? 0) + $line['qty'];
  }
  foreach ($items as &$item) $item['order_ids'] = array_values($item['order_ids']);
  unset($item);
  update_post_meta($id, '_items', wp_slash(wp_json_encode(array_values($items))));
}
function rumble_vendor_validate_cart($id) {
  $lines = rumble_vendor_lines($id);
  if (!$lines) throw new RuntimeException('This cart is empty.');
  foreach ($lines as $line) {
    $order = wc_get_order($line['order_id']);
    if (!$order || $order->get_status() !== 'on-hold') throw new RuntimeException('Order #'.$line['order_number'].' is no longer in Order Goods. Cancel this PO and review the order.');
    $requirements = rumble_vendor_requirements($order);
    if (!isset($requirements[$line['key']]) || rumble_vendor_allocated($order->get_id(), $line['key']) > $requirements[$line['key']]['qty']) {
      throw new RuntimeException('Order #'.$line['order_number'].' has an item or quantity change that needs review. Color corrections to matching draft items sync automatically; review this cart against the order.');
    }
  }
  if ($lines !== get_post_meta($id, '_rumble_vendor_lines', true)) rumble_vendor_save_lines($id, $lines);
}
function rumble_vendor_maybe_advance($order) {
  if ($order->get_status() !== 'on-hold') return;
  $requirements = rumble_vendor_requirements($order);
  if (!$requirements) return;
  foreach ($requirements as $key=>$line) if (rumble_vendor_allocated($order->get_id(), $key, true) < $line['qty']) return;
  $order->update_meta_data('_rumble_goods_ordered_at', current_time('mysql'));
  $order->update_meta_data('_rumble_goods_ordered_by', get_current_user_id());
  $order->save();
  $order->update_status('on-order', 'Rumble: all required quantities covered by no-purchase-needed selections or confirmed vendor purchases.');
}
function rumble_vendor_ajax() {
  check_ajax_referer('rumble', 'nonce');
  if (!rumble_current_user_can_access()) wp_send_json_error(['message'=>'Rumble employee access required.'], 403);
  $op = sanitize_key($_POST['operation'] ?? '');
  if (!in_array($op, ['preview', 'add', 'remove', 'unlink', 'issue', 'confirm', 'cancel', 'receive'], true)) wp_send_json_error(['message'=>'Unknown action.'], 400);
  if (in_array($op, ['issue','confirm','cancel','receive','unlink'], true) && !rumble_vendor_can_purchase()) wp_send_json_error(['message'=>'Vendor Ordering access required.'], 403);
  global $wpdb;
  // Serialize cart additions and checkout so double clicks/concurrent users cannot reserve twice.
  $lock = 'rumble_vendor_'.get_current_blog_id();
  if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) wp_send_json_error(['message'=>'Another purchasing update is saving. Please try again.'], 409);
  $error = ''; $result = [];
  try {
    $result = rumble_vendor_operation($op);
  } catch (Throwable $e) { $error = $e->getMessage(); }
  finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
  if ($error) wp_send_json_error(['message'=>$error], 400);
  wp_send_json_success($result);
}
add_action('wp_ajax_rumble_vendor_ordering', 'rumble_vendor_ajax');

function rumble_vendor_po_number($id) {
  return 'BT'.str_pad(strtoupper(base_convert((string)$id, 10, 36)), 8, '0', STR_PAD_LEFT);
}

function rumble_vendor_operation($op) {
  if (in_array($op, ['preview','add'], true)) {
    $order = wc_get_order(absint($_POST['order_id'] ?? 0));
    if (!$order || $order->get_status() !== 'on-hold') throw new RuntimeException('Open an Order Goods order to add items.');
    if (rumble_vendor_has_legacy($order->get_id())) throw new RuntimeException('This order is linked to an older Traxs PO. Review its existing purchase before adding it to a new cart.');
    $requirements = rumble_vendor_requirements($order);
    $available = [];
    foreach ($requirements as $key=>$line) {
      $line['ordered'] = min($line['qty'], rumble_vendor_allocated($order->get_id(), $key));
      $line['available'] = max(0, $line['qty'] - $line['ordered']);
      $available[$key] = $line;
    }
    if ($op === 'preview') {
      // Fully allocated lines do not belong in the add-to-cart workflow.
      $available = array_filter($available, static function($line) { return (int)($line['available'] ?? 0) > 0; });
      $purchase_lines = array_values($available);
      // Match the order's ITEMS section, keeping merged garments at their first occurrence.
      $item_positions = array_flip(array_keys($order->get_items('line_item')));
      $position = function($line) use ($item_positions) {
        $positions = array_map(function($id) use ($item_positions) { return $item_positions[$id] ?? PHP_INT_MAX; }, $line['item_ids']);
        return $positions ? min($positions) : PHP_INT_MAX;
      };
      usort($purchase_lines, function($a, $b) use ($position) { return $position($a) <=> $position($b); });
      return ['lines'=>$purchase_lines, 'consolidated'=>rumble_vendor_consolidated_sizes($purchase_lines)];
    }
    $selected = json_decode(wp_unslash($_POST['lines'] ?? ''), true);
    if (!is_array($selected) || !$selected) throw new RuntimeException('Select quantities to add.');
    $groups = []; $seen = []; $pulls = [];
    $stock = $order->get_meta('_rumble_stock_pulls', true);
    if (!is_array($stock)) $stock = [];
    foreach ($selected as $input) {
      $key = sanitize_text_field($input['key'] ?? '');
      $qty = filter_var($input['qty'] ?? null, FILTER_VALIDATE_INT);
      $pull = filter_var($input['stock_qty'] ?? 0, FILTER_VALIDATE_INT);
      $vendor = rumble_vendor_name($input['vendor'] ?? '');
      if (isset($seen[$key]) || !isset($available[$key]) || $qty === false || $pull === false || $qty < 0 || $pull < 0 || $qty + $pull < 1 || $qty + $pull > $available[$key]['available'] || ($qty > 0 && $vendor === '')) throw new RuntimeException('Check the vendor and available quantity for each selected item.');
      $seen[$key] = true;
      $line = $requirements[$key]; $line['qty'] = $qty; $line['vendor'] = $vendor;
      if ($qty) $groups[strtolower($vendor)][] = $line;
      if ($pull) {
        $pulled = $requirements[$key]; $pulled['qty'] = $pull;
        $pulls[] = $pulled;
        $pulled['qty'] += (int)($stock[$key]['qty'] ?? 0);
        $pulled['at'] = current_time('mysql'); $pulled['by'] = get_current_user_id();
        $stock[$key] = $pulled;
      }
    }
    $ids = [];
    foreach ($groups as $group) {
      $vendor = $group[0]['vendor']; $id = 0;
      foreach (rumble_vendor_pos() as $po) {
        if (get_post_meta($po->ID, '_rumble_vendor_cart', true) && rumble_vendor_state($po->ID) === 'Draft cart' && strcasecmp(get_post_meta($po->ID, '_vendor_id', true), $vendor) === 0) { $id = $po->ID; break; }
      }
      if (!$id) {
        $id = wp_insert_post(['post_type'=>'eject_po', 'post_status'=>'draft', 'post_title'=>$vendor.' purchasing cart'], true);
        if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
        update_post_meta($id, '_rumble_vendor_cart', 1);
        update_post_meta($id, '_vendor_id', $vendor);
      }
      $lines = rumble_vendor_lines($id);
      foreach ($group as $line) {
        $found = false;
        foreach ($lines as &$existing) {
          if ($existing['order_id'] === $line['order_id'] && $existing['key'] === $line['key']) { $existing['qty'] += $line['qty']; $found = true; break; }
        }
        unset($existing);
        if (!$found) $lines[] = $line;
      }
      rumble_vendor_save_lines($id, $lines); $ids[] = $id;
      $order->add_order_note('Rumble: added items to '.$vendor.' purchasing cart #'.$id.'. Purchase not yet confirmed.', false, true);
    }
    if ($pulls) {
      $order->update_meta_data('_rumble_stock_pulls', $stock);
      $order->save();
      foreach ($pulls as $pulled) $order->add_order_note('Rumble: no purchase needed for '.$pulled['qty'].' × '.$pulled['code'].' '.$pulled['color'].' '.$pulled['size'].'.', false, true);
      rumble_vendor_maybe_advance($order);
    }
    return ['message'=>$pulls ? 'No-purchase-needed quantities saved'.($ids ? ' and items added to purchasing carts.' : '.') : 'Items saved to purchasing carts.', 'ids'=>$ids];
  }
  $id = absint($_POST['po_id'] ?? 0); $post = get_post($id);
  if (!$post || $post->post_type !== 'eject_po' || !in_array($post->post_status, ['draft','publish'], true) || (!get_post_meta($id, '_rumble_vendor_cart', true) && $op !== 'cancel')) throw new RuntimeException('Purchasing cart not found.');
  $state = rumble_vendor_state($id); $lines = rumble_vendor_lines($id);
  $number = get_post_meta($id, '_po_number', true);
  if ($op === 'remove') {
    if ($state !== 'Draft cart') throw new RuntimeException('Only draft cart items can be removed.');
    $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
    if ($index === false || !isset($lines[$index])) throw new RuntimeException('Item not found.');
    $removed = $lines[$index]; unset($lines[$index]); rumble_vendor_save_lines($id, $lines);
    $order = wc_get_order($removed['order_id']);
    if ($order) $order->add_order_note('Rumble: removed '.$removed['qty'].' × '.$removed['code'].' '.$removed['size'].' from purchasing cart #'.$id.'.', false, true);
  } elseif ($op === 'unlink') {
    if (!$state || !get_post_meta($id, '_ordered', true)) throw new RuntimeException('Only ordered POs can use this correction action.');
    $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
    if ($index === false || !isset($lines[$index])) throw new RuntimeException('Item not found.');
    $removed = $lines[$index];
    if ((int)($removed['received'] ?? 0) > 0) throw new RuntimeException('This item has received quantities and cannot be unlinked here.');
    unset($lines[$index]);
    rumble_vendor_save_lines($id, $lines);
    $order = wc_get_order($removed['order_id']);
    if ($order) {
      $order->delete_meta_data('_rumble_goods_ordered_at');
      $order->delete_meta_data('_rumble_goods_ordered_by');
      $order->set_status('on-hold');
      $order->add_order_note('Rumble: unlinked '.$removed['qty'].' × '.$removed['code'].' '.$removed['color'].' '.$removed['size'].' from ordered PO '.$number.'. Returned to Order Goods; inventory was not deleted.', false, true);
      $order->save();
    }
  } elseif ($op === 'issue') {
    if ($number && $state === 'Ready for checkout') return ['message'=>'PO '.$number.' is ready for vendor checkout.', 'po_number'=>$number];
    if ($state !== 'Draft cart') throw new RuntimeException('This cart cannot be prepared for checkout.');
    rumble_vendor_validate_cart($id);
    // The immutable WP post ID makes numbers unique, even after cancellations/deletions.
    $number = rumble_vendor_po_number($id);
    update_post_meta($id, '_po_number', $number);
    update_post_meta($id, '_po_date', wp_date('Y-m-d'));
    update_post_meta($id, '_rumble_vendor_issued_by', get_current_user_id());
    wp_update_post(['ID'=>$id, 'post_status'=>'publish', 'post_title'=>get_post_meta($id, '_vendor_id', true).' PO '.$number]);
    return ['message'=>'PO '.$number.' created. Enter it on the vendor website, then enter the vendor confirmation number below.', 'po_number'=>$number];
  } elseif ($op === 'cancel') {
    if ($state === 'Cancelled') return ['message'=>'PO already cancelled.'];
    if (!in_array($state, ['Draft cart','Ready for checkout'], true)) throw new RuntimeException('Purchased POs cannot be cancelled here.');
    update_post_meta($id, '_rumble_vendor_cancelled', current_time('mysql'));
    foreach ((array)get_post_meta($id, '_order_ids', true) as $oid) {
      $order = wc_get_order($oid);
      if ($order) $order->add_order_note('Rumble: purchasing cart / PO '.($number ?: '#'.$id).' cancelled; its items are available to add again.', false, true);
    }
  } elseif ($op === 'confirm') {
    if (get_post_meta($id, '_ordered', true)) return ['message'=>'Purchase already confirmed.'];
    if ($state !== 'Ready for checkout') throw new RuntimeException('Create the PO number before confirming purchase.');
    rumble_vendor_validate_cart($id);
    $confirmation = sanitize_text_field(wp_unslash($_POST['confirmation'] ?? ''));
    if ($confirmation === '' && rumble_vendor_name(get_post_meta($id, '_vendor_id', true)) !== 'OneStop') throw new RuntimeException('Enter the vendor confirmation number.');
    update_post_meta($id, '_vendor_confirmation', $confirmation);
    update_post_meta($id, '_ordered', 1);
    update_post_meta($id, '_ordered_at', current_time('mysql'));
    update_post_meta($id, '_ordered_by_user_id', get_current_user_id());
    foreach (array_unique(array_column($lines, 'order_id')) as $oid) {
      $order = wc_get_order($oid); if (!$order) continue;
      $parts = [];
      foreach ($lines as $line) if ((int)$line['order_id'] === (int)$oid) $parts[] = $line['qty'].' × '.$line['code'].' '.$line['color'].' '.$line['size'];
      $order->add_order_note('Rumble: purchased on PO '.$number.' ('.get_post_meta($id, '_vendor_id', true).')'.($confirmation !== '' ? ', vendor confirmation '.$confirmation : '').': '.implode('; ', $parts).'.', false, true);
      rumble_vendor_maybe_advance($order);
    }
  } elseif ($op === 'receive') {
    if (!get_post_meta($id, '_ordered', true)) throw new RuntimeException('Confirm purchase before receiving.');
    $receipts = json_decode(wp_unslash($_POST['receipts'] ?? ''), true);
    if (!is_array($receipts)) throw new RuntimeException('Enter received quantities.');
    $changes = [];
    foreach ($receipts as $index=>$value) {
      $qty = filter_var($value, FILTER_VALIDATE_INT);
      if (!isset($lines[$index]) || $qty === false || $qty < ($lines[$index]['received'] ?? 0) || $qty > $lines[$index]['qty']) throw new RuntimeException('Received totals must be between the previous received quantity and the ordered quantity.');
      $delta = $qty - ($lines[$index]['received'] ?? 0);
      if ($delta) $changes[] = ['line'=>$lines[$index], 'qty'=>$delta];
      $lines[$index]['received'] = $qty;
    }
    rumble_vendor_save_lines($id, $lines);
    foreach ($changes as $change) {
      $order = wc_get_order($change['line']['order_id']);
      if ($order) $order->add_order_note('Rumble: received '.$change['qty'].' × '.$change['line']['code'].' '.$change['line']['color'].' '.$change['line']['size'].' against PO '.$number.'.', false, true);
    }
    if ($changes) add_post_meta($id, '_rumble_vendor_receipt', ['at'=>current_time('mysql'), 'by'=>get_current_user_id(), 'changes'=>$changes]);
  }
  return ['message'=>'Saved.'];
}

// Build once per status list, rather than querying every PO for every row.
function rumble_vendor_cart_indicators() {
  $orders = [];
  foreach (rumble_vendor_pos() as $po) {
    if (!get_post_meta($po->ID, '_rumble_vendor_cart', true) || get_post_meta($po->ID, '_rumble_vendor_cancelled', true)) continue;
    foreach (rumble_vendor_lines($po->ID) as $line) {
      $oid = (int)$line['order_id'];
      if (!isset($orders[$oid])) $orders[$oid] = ['qty'=>0, 'keys'=>[], 'carts'=>[]];
      $orders[$oid]['qty'] += (int)$line['qty'];
      $orders[$oid]['keys'][$line['key']] = ($orders[$oid]['keys'][$line['key']] ?? 0) + (int)$line['qty'];
      $orders[$oid]['carts'][$po->ID] = ['id'=>$po->ID, 'label'=>get_post_meta($po->ID, '_vendor_id', true).' · '.(get_post_meta($po->ID, '_po_number', true) ?: 'Cart #'.$po->ID).' · '.rumble_vendor_state($po->ID)];
    }
  }
  return $orders;
}

function rumble_vendor_order_summary($order) {
  $links = [];
  $stock = $order->get_meta('_rumble_stock_pulls', true);
  if (is_array($stock)) foreach ($stock as $pulled) $links[] = esc_html('No purchase needed: '.$pulled['qty'].' × '.$pulled['code'].' '.$pulled['color'].' '.$pulled['size']);
  foreach (rumble_vendor_pos() as $po) {
    if (get_post_meta($po->ID, '_rumble_vendor_cancelled', true)) continue;
    if (!in_array((int)$order->get_id(), array_map('intval', (array)get_post_meta($po->ID, '_order_ids', true)), true)) continue;
    $label = get_post_meta($po->ID, '_vendor_id', true).' · '.(get_post_meta($po->ID, '_po_number', true) ?: 'Cart #'.$po->ID).' · '.rumble_vendor_state($po->ID);
    $links[] = '<a href="'.esc_url(home_url('/rumble/purchasing/').'#vendor-po-'.$po->ID).'">'.esc_html($label).'</a>';
  }
  if ($links) echo '<p class="rumble-vendor-summary">'.implode('<br>', $links).'</p>';
}

function rumble_vendor_consolidated_sizes(array $lines) {
  $groups = [];
  foreach ($lines as $line) {
    if ((int)$line['qty'] <= 0) continue;
    $size = trim((string)$line['size']);
    $youth = stripos($size, 'Youth ') === 0;
    if ($youth) $size = trim(substr($size, 6));
    $aliases = ['SMALL'=>'S', 'SM'=>'S', 'MEDIUM'=>'M', 'MED'=>'M', 'LARGE'=>'L', 'LG'=>'L', 'XXL'=>'2XL', 'XXXL'=>'3XL'];
    $size = $aliases[strtoupper($size)] ?? strtoupper($size);
    $key = wp_json_encode([(string)$line['code'], (string)$line['color'], $youth, (string)($line['vendor'] ?? '')]);
    if (!isset($groups[$key])) $groups[$key] = ['code'=>$line['code'], 'color'=>$line['color'], 'vendor'=>$line['vendor'] ?? '', 'youth'=>$youth, 'quantities'=>[], 'ordered_total'=>0, 'members'=>[]];
    if (isset($line['key'])) $groups[$key]['members'][$line['key']] = $size;
    $groups[$key]['quantities'][$size] = ($groups[$key]['quantities'][$size] ?? 0) + (int)$line['qty'];
    $groups[$key]['ordered_total'] += (int)($line['ordered'] ?? 0);
  }
  foreach ($groups as &$group) {
    $sizes = ['XS', 'S', 'M', 'L', 'XL', '2XL'];
    foreach (array_keys($group['quantities']) as $size) if (!in_array($size, $sizes, true)) $sizes[] = $size;
    $standard = ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL', '4XL', '5XL', '6XL'];
    usort($sizes, function($a, $b) use ($standard) {
      $ai = array_search($a, $standard, true); $bi = array_search($b, $standard, true);
      $ai = $ai === false ? 100 : $ai; $bi = $bi === false ? 100 : $bi;
      return $ai === $bi ? strnatcasecmp($a, $b) : $ai <=> $bi;
    });
    $group['sizes'] = $sizes;
  }
  unset($group);
  return array_values($groups);
}

function rumble_vendor_render_page() {
  if (!rumble_current_user_can_access()) wp_die('Rumble employee access required.');
  $can = rumble_vendor_can_purchase();
  echo '<section class="rumble-hero"><div><h1>Vendor Ordering</h1><p>Add items from individual Order Goods orders. Create a PO number before vendor checkout; confirm the purchase afterward.</p></div></section>';
  echo '<section class="rumble-panel rumble-vendor-page"><label>Find a cart or PO <input type="search" data-vendor-search placeholder="Vendor, PO, confirmation, or order number"></label>';
  $pos = rumble_vendor_pos();
  $description_requirements = [];
  if (!$pos) echo '<p>No purchasing carts yet. Open an Order Goods order and choose Add to Purchasing Cart.</p>';
  foreach ($pos as $po) {
    $id = $po->ID; $lines = rumble_vendor_lines($id); $state = rumble_vendor_state($id);
    $number = get_post_meta($id, '_po_number', true); $vendor = get_post_meta($id, '_vendor_id', true);
    $confirmation = get_post_meta($id, '_vendor_confirmation', true);
    echo '<details class="rumble-vendor-po" id="vendor-po-'.esc_attr($id).'" data-vendor-po="'.esc_attr($id).'"'.(in_array($state, ['Draft cart','Ready for checkout'], true) ? ' open' : '').'><summary>'.esc_html($vendor.' · '.($number ?: 'Cart #'.$id).' · '.rumble_vendor_ordered_label($id, $state)).'</summary>';
    if ($number && $state === 'Ready for checkout') echo '<div class="rumble-vendor-po-copy"><strong>'.esc_html($number).'</strong><button type="button" data-vendor-copy-po="'.esc_attr($number).'">Copy PO Number</button><span role="status" data-vendor-copy-status></span></div>';
    if ($confirmation) echo '<p>Vendor confirmation: <strong>'.esc_html($confirmation).'</strong></p>';
    if (!get_post_meta($id, '_rumble_vendor_cart', true)) {
      echo '<p>Existing Traxs PO — retained for reference.</p>';
      rumble_purchasing_load_legacy();
      $old = Eject_Service::decode_po_items_meta(get_post_meta($id, '_items', true));
      echo '<ul>';
      foreach ($old as $item) echo '<li>'.esc_html(($item['qty'] ?? '').' × '.($item['vendor_item'] ?? '').' '.($item['color'] ?? '').' '.($item['size'] ?? '')).'</li>';
      echo '</ul><p>Orders: '.esc_html(implode(', ', (array)get_post_meta($id, '_order_ids', true))).'</p>';
      if ($can && !get_post_meta($id, '_ordered', true) && $state !== 'Cancelled') echo '<p>If this older PO was never purchased, cancel it to release its orders for the new purchasing carts.</p><button type="button" data-vendor-action="cancel">Cancel Old Unpurchased PO</button>';
      echo '</details>'; continue;
    }
    echo '<div class="rumble-vendor-table-wrap"><table><thead><tr><th>Order</th><th>Item</th><th>Description</th><th>Color</th><th>Size</th><th>Quantity</th><th>Received total</th><th></th></tr></thead><tbody>';
    foreach ($lines as $index=>$line) {
      $description = trim((string) ($line['description'] ?? ''));
      if ($description === '') {
        $order_id = (int) $line['order_id'];
        if (!isset($description_requirements[$order_id])) {
          $source_order = wc_get_order($order_id);
          $description_requirements[$order_id] = $source_order ? rumble_vendor_requirements($source_order) : [];
        }
        $description = (string) ($description_requirements[$order_id][$line['key']]['description'] ?? '');
      }
      echo '<tr><td><a href="'.esc_url(rumble_job_details_url($line['order_id'])).'">#'.esc_html($line['order_number']).'</a></td><td>'.esc_html($line['code']).'</td><td class="rumble-vendor-description">'.esc_html($description ?: '-').'</td><td>'.esc_html($line['color']).'</td><td>'.esc_html($line['size']).'</td><td>'.esc_html($line['qty']).'</td><td>';
      if ($can && get_post_meta($id, '_ordered', true)) echo '<input aria-label="Received total for order '.esc_attr($line['order_number'].' '.$line['code'].' '.$line['size']).'" type="number" min="'.esc_attr($line['received']).'" max="'.esc_attr($line['qty']).'" value="'.esc_attr($line['received']).'" data-vendor-received="'.esc_attr($index).'">';
      else echo esc_html($line['received']);
      echo '</td><td>';
      if ($state === 'Draft cart') echo '<button type="button" data-vendor-action="remove" data-index="'.esc_attr($index).'">Remove</button>';
      elseif ($can && get_post_meta($id, '_ordered', true) && (int)($line['received'] ?? 0) === 0) echo '<button type="button" data-vendor-action="unlink" data-index="'.esc_attr($index).'">Remove from order</button>';
      echo '</td></tr>';
    }
    echo '</tbody></table></div><div class="rumble-vendor-actions">';
    if ($can && $lines && $state === 'Draft cart') echo '<button type="button" data-vendor-action="issue">Create PO Number</button>';
    if ($can && $state === 'Ready for checkout') {
      echo '<p>Use <strong>'.esc_html($number).'</strong> on the vendor website.</p>';
      if (rumble_vendor_name($vendor) === 'OneStop') echo '<p>No vendor confirmation number is needed for OneStop. Confirm after completing the purchase on its website.</p>';
      else echo '<label>Vendor confirmation number <input type="text" data-vendor-confirmation></label>';
      echo '<button type="button" data-vendor-action="confirm">Confirm Purchased</button>';
    }
    if ($can && in_array($state, ['Draft cart','Ready for checkout'], true)) echo '<button type="button" data-vendor-action="cancel">Cancel '.($number ? 'PO' : 'Cart').'</button>';
    if ($can && get_post_meta($id, '_ordered', true)) echo '<button type="button" data-vendor-action="receive">Save Received Totals</button>';
    echo '</div></details>';
  }
  echo '</section>';
}
