<?php
if (!defined('ABSPATH')) exit;

function rumble_popup_is_master($order): bool {
  return $order instanceof WC_Order && rumble_wc_bridge_is_verified_popup_master_order($order);
}

function rumble_popup_sources(WC_Order $master): array {
  $orders = [];
  foreach (rumble_wc_bridge_popup_master_source_order_ids($master) as $id) {
    $order = wc_get_order($id);
    if ($order instanceof WC_Order) $orders[$id] = $order;
  }
  return $orders;
}

// Purchasing uses the original size labels. Never infer a size from a design or merge vendors.
function rumble_popup_garment_rows(array $lines): array {
  $rows = [];
  foreach ($lines as $line) {
    $vendor = trim((string) ($line['vendor_code'] ?? ''));
    $code = trim((string) ($line['vendor_item_code'] ?? ''));
    $color = trim((string) ($line['color'] ?? ''));
    $name = rumble_workorders_batch_product_label($line['product_name'], $color, $line['size']);
    $key = strtolower(implode('|', [$vendor, $code ?: $name, $color]));
    if (!isset($rows[$key])) $rows[$key] = ['vendor'=>$vendor,'code'=>$code,'name'=>$name,'color'=>$color,'sizes'=>[],'qty'=>0];
    $size = trim(html_entity_decode((string) $line['size'], ENT_QUOTES, 'UTF-8')) ?: 'Not recorded';
    $qty = (int) $line['qty'];
    $rows[$key]['sizes'][$size] = ($rows[$key]['sizes'][$size] ?? 0) + $qty;
    $rows[$key]['qty'] += $qty;
  }
  ksort($rows, SORT_NATURAL | SORT_FLAG_CASE);
  return array_values($rows);
}

// Match saved purchasing edits through the retained mockup links, never row position
// or the vendor/color fields that staff are editing. Keep source sizes and designs.
function rumble_popup_saved_garment_edits(WC_Order $master, array $source_lines): array {
  $master_lines = rumble_workorders_lines_for_order($master);
  $matches = []; $quantities = [];
  foreach ($source_lines as $line) {
    $urls = array_column($line['art_links'] ?? [], 'url');
    if (!$urls) continue;
    $candidates = [];
    foreach ($master_lines as $saved) {
      if (!array_intersect($urls, array_column($saved['art_links'] ?? [], 'url'))) continue;
      $candidates[] = $saved;
    }
    // A unique mockup relationship survives an item-code correction. Shared
    // design still needs the original code to disambiguate existing garments.
    if (count($candidates) > 1) {
      $candidates = array_values(array_filter($candidates, static function($saved) use ($line){
        return (string) $saved['vendor_item_code'] === (string) $line['vendor_item_code'];
      }));
    }
    // Ambiguous or incomplete relationships must not assign an edit to a customer.
    if (count($candidates) !== 1) continue;
    $saved = $candidates[0];
    $matches[$line['item_id']] = $saved;
    $id = $saved['item_id'];
    $quantities[$id] = ($quantities[$id] ?? 0) + (int) $line['qty'];
  }
  foreach ($matches as $id => $saved) {
    if ($quantities[$saved['item_id']] !== (int) $saved['qty']) unset($matches[$id]);
  }
  return $matches;
}

function rumble_popup_data(WC_Order $master): array {
  static $cache=[];
  if(isset($cache[$master->get_id()]))return $cache[$master->get_id()];
  $sources = rumble_popup_sources($master);
  $lines = []; $designs = []; $groups = []; $item_keys = []; $customer_lines = [];
  foreach ($sources as $id => $order) {
    $customer_lines[$id] = rumble_workorders_lines_for_order($order);
  }
  $source_lines = $customer_lines ? array_merge(...array_values($customer_lines)) : [];
  $saved_edits = rumble_popup_saved_garment_edits($master, $source_lines);
  foreach ($sources as $id=>$order) {
    foreach ($customer_lines[$id] as $line) {
      if (isset($saved_edits[$line['item_id']])) {
        $saved = $saved_edits[$line['item_id']];
        // Strip original color/size suffixes before displaying the edited color.
        $line['product_name'] = rumble_workorders_batch_product_label($line['product_name'], $line['color'], $line['size']);
        $line['vendor_code'] = $saved['vendor_code'];
        $line['vendor_item_code'] = $saved['vendor_item_code'];
        $line['color'] = $saved['color'];
      }
      $lines[] = $line;
      $item = $order->get_item($line['item_id']);
      $locations = $item->get_meta('_sunstreaker_logo_locations');
      if (is_string($locations)) $locations = json_decode($locations, true);
      if (!is_array($locations) || !$locations) $locations = [['review'=>true]];
      $seen = [];
      foreach ($locations as $location) {
        if (!is_array($location)) continue;
        $url = esc_url_raw(str_replace('\\/', '/', (string) ($location['logo_url'] ?? '')));
        $place = trim((string) ($location['location_label'] ?? ''));
        $review = !empty($location['review']) || (!$url && empty($location['is_no_design'])) || (!$place && empty($location['is_no_design']));
        $none = !empty($location['is_no_design']);
        $design_key = $review ? 'zz-review' : ($none ? 'zz-none' : strtok($url, '?').'|'.strtolower($place));
        $method = trim((string) ($location['production'] ?? $line['production'])) ?: 'Not recorded';
        $group_key = $design_key.'|'.strtolower($method);
        if (isset($seen[$group_key])) continue;
        $seen[$group_key] = true;
        if (!isset($designs[$design_key])) $designs[$design_key] = ['label'=>$review ? 'Design selection missing' : ($none ? 'No design' : (string) ($location['logo_label'] ?? 'Design')), 'location'=>$place ?: 'Not recorded','url'=>$url,'review'=>$review,'none'=>$none];
        if (!isset($groups[$group_key])) $groups[$group_key] = ['design_key'=>$design_key,'method'=>$method,'lines'=>[]];
        $copy = $line; $copy['production'] = $method;
        $groups[$group_key]['lines'][] = $copy;
        $item_keys[$line['item_id']][] = $group_key;
      }
    }
  }
  ksort($designs, SORT_NATURAL); ksort($groups, SORT_NATURAL);
  $n=0; $letters=[];
  foreach ($designs as &$d) $d['ref'] = $d['review'] ? 'REVIEW' : ($d['none'] ? 'NONE' : 'D'.(++$n));
  unset($d);
  foreach ($groups as &$g) {
    $key=$g['design_key'];$letters[$key]=($letters[$key]??0)+1;
    $g['ref']=$designs[$key]['ref'].'-'.chr(64+$letters[$key]);
    $g['qty']=array_sum(array_column($g['lines'],'qty'));
    $g['rows']=rumble_popup_garment_rows($g['lines']);
  }
  unset($g);
  $refs=[];foreach($item_keys as $id=>$keys)foreach($keys as $key)$refs[$id][]=$groups[$key]['ref'];
  return $cache[$master->get_id()] = ['sources'=>$sources,'lines'=>$lines,'customer_lines'=>$customer_lines,'designs'=>$designs,'groups'=>$groups,'refs'=>$refs,'purchasing'=>rumble_popup_garment_rows($lines),'qty'=>array_sum(array_column($lines,'qty'))];
}

function rumble_popup_size_columns(array $rows): array {
  $sizes=[];foreach($rows as $r)foreach($r['sizes'] as $size=>$qty)$sizes[$size]=true;
  $rank=['OSFA','OS','One Size','YXS','YS','YM','YL','YXL','XS','S','M','L','XL','2XL','XXL','3XL','4XL','5XL','6XL'];
  $sizes=array_keys($sizes);usort($sizes,static function($a,$b)use($rank){$ai=array_search($a,$rank,true);$bi=array_search($b,$rank,true);return ($ai===false?999:$ai)<=>($bi===false?999:$bi) ?: strnatcasecmp($a,$b);});return $sizes;
}

function rumble_popup_render_garments(array $rows): void {
  $sizes=rumble_popup_size_columns($rows);
  echo '<div class="rumble-popup-scroll"><table class="rumble-popup-table"><thead><tr>';
  foreach(array_merge(['Vendor','Item Code','Description','Color'],$sizes,['Total']) as $label)echo '<th>'.esc_html($label).'</th>';
  echo '</tr></thead><tbody>';
  foreach($rows as $r){echo '<tr>';foreach(['vendor','code','name','color'] as $k)echo '<td>'.esc_html($r[$k] ?: '-').'</td>';foreach($sizes as $size)echo '<td class="rumble-popup-qty">'.esc_html($r['sizes'][$size]??'').'</td>';echo '<td><strong>'.(int)$r['qty'].'</strong></td></tr>';}
  echo '</tbody></table></div>';
}

function rumble_popup_fulfillment_labels(): array {
  return ['awaiting_packing'=>'Awaiting packing','packed'=>'Packed','picked_up'=>'Picked up','shipped'=>'Shipped','delivered'=>'Delivered'];
}

function rumble_popup_fulfillment_label_for_order(WC_Order $order, string $status): string {
  if ($status === 'packed') {
    $fulfillment = rumble_wc_bridge_affiliate_fulfillment($order);
    if (!empty($fulfillment['pickup'])) return 'Ready for Pickup';
    if (!empty($fulfillment['deliver'])) return 'Ready for Delivery';
    return 'Ready for Ship';
  }
  return rumble_popup_fulfillment_labels()[$status] ?? 'Processing';
}

function rumble_popup_fulfillment(WC_Order $order, int $master): array {
  $value=$order->get_meta('_rumble_popup_fulfillment');
  return is_array($value) && (int)($value['master_id']??0)===$master ? $value : ['status'=>'awaiting_packing','revision'=>0];
}

function rumble_popup_render_sections(WC_Order $master): void {
  $data=rumble_popup_data($master);$labels=rumble_popup_fulfillment_labels();
  echo '<section class="rumble-detail-card rumble-popup-section" id="popup-purchasing"><h3>Purchasing</h3><p>'.count($data['sources']).' customer orders · '.$data['qty'].' garments · Grouped by vendor, item code and color</p>';
  rumble_popup_render_garments($data['purchasing']);
  echo '<p><strong>Order total: '.wp_kses_post($master->get_formatted_order_total()).'</strong></p></section>';
  echo '<section class="rumble-detail-card rumble-popup-section" id="popup-production"><h3>Production</h3><p>'.count($data['groups']).' groups · Design / print location / decor method</p>';
  foreach($data['groups'] as $g){$d=$data['designs'][$g['design_key']];echo '<article class="rumble-popup-production"><div class="rumble-popup-design">';
    if($d['url']&&!$d['review'])echo '<a href="'.esc_url($d['url']).'" target="_blank" rel="noopener"><img loading="lazy" src="'.esc_url($d['url']).'" alt="'.esc_attr($d['label']).'"></a>';
    echo '<div><h4>'.esc_html($g['ref'].' — '.$d['location'].' — '.$g['method']).'</h4><p>'.esc_html($d['label']).' · '.$g['qty'].' garments</p>';
    if($d['review'])echo '<p class="rumble-popup-warning">Design and location need review before production. No selection has been guessed.</p>';
    if(in_array(strtolower($g['method']),['fulfill','not recorded'],true))echo '<p class="rumble-popup-warning">Confirm decor method before production.</p>';
    echo '</div></div>';rumble_popup_render_garments($g['rows']);echo '</article>';
  }
  echo '</section>';
  $packed=0;$finished=0;foreach($data['sources'] as $o){$state=rumble_popup_fulfillment($o,$master->get_id());if($state['status']!=='awaiting_packing')$packed++;if(in_array($state['status'],['picked_up','shipped','delivered'],true))$finished++;}
  echo '<section class="rumble-detail-card rumble-popup-section" id="popup-customers"><h3>Customer Orders</h3><p>'.$packed.' of '.count($data['sources']).' packed · '.$finished.' handed over or shipped</p><p>Affiliate Completed means transferred to Rumble. Package progress is tracked below.</p>';
  foreach($data['sources'] as $id=>$o){$state=rumble_popup_fulfillment($o,$master->get_id());$number=$o->get_meta('_affiliate_meta_id') ?: $o->get_order_number();$name=trim($o->get_billing_first_name().' '.$o->get_billing_last_name());$qty=array_sum(array_column($data['customer_lines'][$id],'qty'));
    $fulfillment=rumble_wc_bridge_affiliate_fulfillment($o);$mode=!empty($fulfillment['pickup'])?'Pickup':(!empty($fulfillment['deliver'])?'Delivery':'Shipping');
    echo '<details class="rumble-popup-customer" id="customer-'.(int)$id.'"><summary><strong>#'.esc_html($number).' · '.esc_html($name).'</strong><span>'.$qty.' garments · '.esc_html($mode).' · '.esc_html(rumble_popup_fulfillment_label_for_order($o, (string) $state['status'])).'</span></summary><div class="rumble-popup-customer-body">';
    $fulfillment=rumble_wc_bridge_affiliate_fulfillment($o);$mode=!empty($fulfillment['pickup'])?'Pickup':(!empty($fulfillment['deliver'])?'Delivery':'Shipping');
    echo '<p><strong>'.esc_html($mode).'</strong><br>'.wp_kses_post($o->get_formatted_shipping_address() ?: $o->get_formatted_billing_address()).'</p>';
    if($o->get_customer_note())echo '<p>'.esc_html($o->get_customer_note()).'</p>';
    echo '<div class="rumble-popup-scroll"><table class="rumble-popup-table"><thead><tr><th>Item</th><th>Color</th><th>Size</th><th>Qty</th><th>Design</th><th>Customer mockups</th></tr></thead><tbody>';
    foreach($data['customer_lines'][$id] as $line){$item=$o->get_item($line['item_id']);$urls=[];foreach(rumble_workorders_art_links_from_item($item) as $link){$u=esc_url_raw($link['url']??'');if($u && stripos($u,'mockup')!==false)$urls[$u]=true;}if(!$urls)foreach(['_sunstreaker_preview_image_url','product_image_full','Variation Image URL','Product Image'] as $key){$u=esc_url_raw((string)$item->get_meta($key));if($u)$urls[$u]=true;}
      echo '<tr><td>'.esc_html($line['product_name']).'</td><td>'.esc_html($line['color']).'</td><td>'.esc_html($line['size']).'</td><td>'.(int)$line['qty'].'</td><td>'.esc_html(implode(', ',$data['refs'][$line['item_id']]??['REVIEW'])).'</td><td>';foreach(array_keys($urls) as $u)echo '<a href="'.esc_url($u).'" target="_blank" rel="noopener"><img class="rumble-popup-mockup" loading="lazy" src="'.esc_url($u).'" alt="Customer mockup"></a>';echo '</td></tr>';
    }
    echo '</tbody></table></div><div class="rumble-popup-customer-actions"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('rumble_popup_fulfillment_'.$master->get_id().'_'.$id);echo '<input type="hidden" name="action" value="rumble_popup_fulfillment"><input type="hidden" name="master_id" value="'.$master->get_id().'"><input type="hidden" name="source_id" value="'.$id.'"><input type="hidden" name="revision" value="'.(int)($state['revision']??0).'"><label>Order status <select name="status">';foreach($labels as $key=>$label)echo '<option value="'.esc_attr($key).'" '.selected($state['status'],$key,false).'>'.esc_html(rumble_popup_fulfillment_label_for_order($o, $key)).'</option>';echo '</select></label> <button type="submit">Save status</button></form>';
    if (function_exists('rumble_shipstation_enabled') && rumble_shipstation_enabled() && function_exists('rumble_shipstation_render_export_button')) {
      echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
      wp_nonce_field(Rumble_ShipStation::NONCE_ACTION);
      echo '<input type="hidden" name="action" value="rumble_export_shipstation"><input type="hidden" name="order_id" value="'.(int)$id.'"><input type="hidden" name="redirect_to" value="'.esc_url(rumble_job_details_url($master->get_id()).'#customer-'.$id).'"><button type="submit">Export to ShipStation</button></form>';
    }
    if (function_exists('rumble_shipping_is_native') && rumble_shipping_is_native() && in_array($state['status'], ['packed', 'shipped'], true)) rumble_shipping_render_order_link($o);
    echo '<form method="post" target="_blank" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('rumble_workorders');echo '<input type="hidden" name="action" value="rumble_generate_packing_slips_pdf"><input type="hidden" name="master_id" value="'.$master->get_id().'"><input type="hidden" name="order_numbers" value="'.$id.'"><button type="submit">Print packing slip</button></form></div>';
    if(!empty($state['by']))echo '<p>Updated by '.esc_html($state['by']).' · '.esc_html($state['at']??'').'</p>';
    echo '</div></details>';
  }
  echo '</section>';
}

function rumble_popup_complete_if_fulfilled(WC_Order $master): void {
  if (!rumble_popup_is_master($master) || $master->has_status('completed')) return;
  $ids = rumble_wc_bridge_popup_master_source_order_ids($master);
  if (!$ids) return;
  foreach ($ids as $id) {
    $source = wc_get_order($id);
    if (!$source instanceof WC_Order) return;
    $state = rumble_popup_fulfillment($source, $master->get_id());
    if (!in_array($state['status'], ['picked_up', 'shipped', 'delivered'], true)) return;
  }
  $master->update_status('completed', 'All popup customer orders have been picked up, shipped, or delivered.');
}

function rumble_popup_save_fulfillment(): void {
  if(!is_user_logged_in() || !rumble_current_user_can_access())wp_die('Permission denied.', '', ['response'=>403]);
  $master_id=absint($_POST['master_id']??0);$id=absint($_POST['source_id']??0);
  check_admin_referer('rumble_popup_fulfillment_'.$master_id.'_'.$id);
  $master=wc_get_order($master_id);$order=wc_get_order($id);$status=sanitize_key($_POST['status']??'');
  if(!rumble_popup_is_master($master)||!$order||!in_array($id,rumble_wc_bridge_popup_master_source_order_ids($master),true)||!isset(rumble_popup_fulfillment_labels()[$status]))wp_die('Invalid customer order or package status.', '', ['response'=>400]);
  $key='rumble_popup_package_lock_'.$id;
  if((int)get_option($key,0)>0 && (int)get_option($key)>0 && (int)get_option($key)<time()-300)delete_option($key);
  if(!add_option($key,time(),'',false))wp_die('This customer order is being updated. Refresh and try again.', '', ['response'=>409]);
  try {
    $state=rumble_popup_fulfillment($order,$master_id);
    if((int)($state['revision']??0)!==absint($_POST['revision']??0)){delete_option($key);wp_die('The package status changed. Refresh before saving.', '', ['response'=>409]);}
    $user = wp_get_current_user();
    $name = rumble_current_user_first_name();
    $labels = rumble_popup_fulfillment_labels();
    if ($state['status'] !== $status) {
      $next = ['master_id'=>$master_id, 'status'=>$status, 'revision'=>(int)($state['revision']??0)+1, 'by'=>$name, 'user_id'=>$user->ID, 'at'=>current_time('mysql')];
      $order->update_meta_data('_rumble_popup_fulfillment', $next);
      $order->save();
      $action = 'Package status changed from '.($labels[$state['status']] ?? $state['status']).' to '.$labels[$status];
    } else {
      $action = 'Package status saved as '.$labels[$status].' (unchanged)';
    }
    $master->add_order_note('Customer order #'.($order->get_meta('_affiliate_meta_id') ?: $order->get_order_number()).': '.$action.' by '.$name.'.', false, true);
    rumble_popup_complete_if_fulfilled($master);
  } finally {delete_option($key);}
  wp_safe_redirect(rumble_job_details_url($master_id).'#customer-'.$id);exit;
}
add_action('admin_post_rumble_popup_fulfillment','rumble_popup_save_fulfillment');
