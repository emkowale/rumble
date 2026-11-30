<?php
// Standalone purchasing workflow tests; never bootstraps WordPress or touches real orders.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
$GLOBALS['posts'] = []; $GLOBALS['meta'] = []; $GLOBALS['orders'] = []; $GLOBALS['can_purchase'] = true; $GLOBALS['can_access'] = true;
function add_action(...$args) {}
function get_posts($args) { return array_values($GLOBALS['posts']); }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta($id, $key, $single = true) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
function add_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key][] = $value; }
function wp_insert_post($data, $error = false) { $id = count($GLOBALS['posts']) + 100; $GLOBALS['posts'][$id] = (object)array_merge($data, ['ID'=>$id]); return $id; }
function wp_update_post($data) { foreach ($data as $k=>$v) $GLOBALS['posts'][$data['ID']]->$k = $v; }
function is_wp_error($value) { return false; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? null; }
function rumble_consolidate_sizes_for_order($order) { return $order->rows; }
function wp_json_encode($v) { return json_encode($v); }
function wp_slash($v) { return $v; }
function wp_unslash($v) { return $v; }
function sanitize_text_field($v) { return trim(strip_tags((string)$v)); }
function sanitize_key($v) { return $v; }
function absint($v) { return abs((int)$v); }
function current_time($v) { return '2026-10-05 12:00:00'; }
function wp_date($v) { return date($v, 1791201600); }
function get_current_user_id() { return 7; }
function get_userdata($id) { return $id === 7 ? (object)['first_name'=>'Eric','display_name'=>'Eric Test'] : false; }
function wp_timezone() { return new DateTimeZone('America/Detroit'); }
function rumble_current_user_can_access() { return $GLOBALS['can_access']; }
function rumble_current_user_has_setting($key) { return $GLOBALS['can_purchase']; }
function get_current_blog_id() { return 1; }
function check_ajax_referer(...$args) { if (!empty($GLOBALS['bad_nonce'])) throw new RuntimeException('Bad nonce'); }
class JsonResult extends Exception { public $data; public $success; function __construct($data, $success) { $this->data=$data; $this->success=$success; parent::__construct($data['message'] ?? ''); } }
function wp_send_json_error($data, $code = 400) { throw new JsonResult($data, false); }
function wp_send_json_success($data) { throw new JsonResult($data, true); }
class FakeDB { public $busy = false; function prepare($q, $v) { return $q; } function get_var($q) { return str_contains($q, 'RELEASE_LOCK') ? 1 : ($this->busy ? 0 : 1); } }
$wpdb = new FakeDB;
class VendorTestOrder {
  public $rows; public $status='on-hold'; public $notes=[]; public $meta=[]; public $id;
  function __construct($id, $rows) { $this->id=$id; $this->rows=$rows; $GLOBALS['orders'][$id]=$this; }
  function get_id() { return $this->id; } function get_order_number() { return 'R'.$this->id; } function get_status() { return $this->status; }
  function get_items($type = 'line_item') { $items = []; foreach ($this->rows as $row) foreach ($row['item_ids'] as $id) $items[$id] = (object)['id'=>$id]; ksort($items); return $items; }
  function add_order_note($note, ...$args) { $this->notes[]=$note; }
  function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
  function update_meta_data($key, $value) { $this->meta[$key]=$value; } function save() {}
  function update_status($status, $note) { $this->status=$status; $this->notes[]=$note; }
}
require __DIR__.'/../includes/purchasing/vendor-ordering.php';
$checks=0;
function check($condition, $label) { global $checks; $checks++; if (!$condition) throw new RuntimeException('FAIL: '.$label); echo "PASS: $label\n"; }
function callop($op, $data=[]) { $_POST=array_merge(['operation'=>$op],$data); try { rumble_vendor_ajax(); } catch (JsonResult $e) { return $e; } }
function row($id,$vendor,$size,$qty) { return ['item_ids'=>[$id],'vendor'=>$vendor,'item_code'=>'PC54','color'=>'Navy','title'=>'Shirt','adult'=>[$size=>$qty],'youth'=>[]]; }
$orderedRows = [];
foreach ([[26864,'1801GD','Black'],[26861,'23302','Black'],[26862,'23302','Navy'],[26865,'HF-10','Black'],[26863,'HF-16','Black'],[26866,'Names','']] as [$id,$code,$color]) {
  $entry = row($id,'LA Apparel','S',1); $entry['item_code']=$code; $entry['color']=$color; $orderedRows[]=$entry;
}
new VendorTestOrder(44893,$orderedRows);
$preview=callop('preview',['order_id'=>44893]);
check(array_map(fn($g)=>[$g['code'],$g['color']],$preview->data['consolidated']) === [['23302','Black'],['23302','Navy'],['HF-16','Black'],['1801GD','Black'],['HF-10','Black'],['Names','']], 'Purchasing preview follows order ITEMS sequence instead of item code sorting');
$o=new VendorTestOrder(1,[row(11,'SanMar','L',5),row(12,'S&S','M',7)]);
$p=callop('preview',['order_id'=>1]); check($p->success && count($p->data['lines'])===2,'Individual order exposes both vendors');
$inputs=array_map(fn($l)=>['key'=>$l['key'],'vendor'=>$l['vendor'],'qty'=>$l['available']],$p->data['lines']);
$GLOBALS['can_purchase']=false;
$r=callop('add',['order_id'=>1,'lines'=>json_encode($inputs)]); check($r->success && count($r->data['ids'])===2,'Regular employee adds one order across two vendor carts');
[$a,$b]=$r->data['ids'];
check(!get_post_meta($a,'_po_number',true),'Staff cart has no PO number');
foreach (['issue','confirm','cancel','receive'] as $op) check(!callop($op,['po_id'=>$a])->success,'Staff cannot '.$op);
check(!callop('add',['order_id'=>1,'lines'=>json_encode($inputs)])->success,'Repeated add cannot duplicate reserved quantities');
$o2=new VendorTestOrder(2,[row(21,'SanMar','L',3)]);
$p=callop('preview',['order_id'=>2]); $l=$p->data['lines'][0];
$r=callop('add',['order_id'=>2,'lines'=>json_encode([['key'=>$l['key'],'vendor'=>'sanmar','qty'=>3]])]);
check($r->success && $r->data['ids']===[$a] && count(rumble_vendor_lines($a))===2,'Second customer order joins same vendor cart with separate allocation');
$GLOBALS['can_purchase']=true;
check(callop('issue',['po_id'=>$a])->success && get_post_meta($a,'_po_number',true),'Authorized purchaser gets PO before checkout');
check($o->status==='on-hold' && $o2->status==='on-hold','Issuing number does not mark goods purchased');
$number=get_post_meta($a,'_po_number',true); callop('issue',['po_id'=>$a]); check($number===get_post_meta($a,'_po_number',true),'Repeated issue returns same permanent number');
check(!callop('remove',['po_id'=>$a,'index'=>0])->success,'Numbered PO contents are locked');
check(!callop('confirm',['po_id'=>$a])->success,'Confirmation requires vendor reference');
check(callop('confirm',['po_id'=>$a,'confirmation'=>'V123'])->success,'Purchase confirmation succeeds');
check($o->status==='on-hold' && $o2->status==='on-order','Multi-vendor order waits; fully purchased order advances');
$count=count($o->notes); callop('confirm',['po_id'=>$a,'confirmation'=>'V123']); check(count($o->notes)===$count,'Repeated confirmation does not duplicate notes');
callop('issue',['po_id'=>$b]); callop('confirm',['po_id'=>$b,'confirmation'=>'V456']); check($o->status==='on-order','Second vendor purchase advances original order');
check(callop('receive',['po_id'=>$a,'receipts'=>json_encode([0=>2,1=>3])])->success && rumble_vendor_state($a)==='Partially received','Partial delivery retained per customer order');
$count=count($o->notes); callop('receive',['po_id'=>$a,'receipts'=>json_encode([0=>2,1=>3])]); check(count($o->notes)===$count,'Repeated receipt does not double receive');
check(!callop('receive',['po_id'=>$a,'receipts'=>json_encode([0=>6])])->success,'Cannot receive beyond ordered quantity');
check(!callop('receive',['po_id'=>$a,'receipts'=>json_encode([0=>1])])->success,'Stale receipt cannot reduce existing total');
callop('receive',['po_id'=>$a,'receipts'=>json_encode([0=>5,1=>3])]); check(rumble_vendor_state($a)==='Received','Final delivery completes PO');
check(!callop('cancel',['po_id'=>$a])->success,'Cannot cancel purchased PO');
$o3=new VendorTestOrder(3,[row(31,'OneStop','S',4)]); $p=callop('preview',['order_id'=>3]); $l=$p->data['lines'][0];
$r=callop('add',['order_id'=>3,'lines'=>json_encode([['key'=>$l['key'],'vendor'=>'OneStop','qty'=>2]])]); $c=$r->data['ids'][0];
check(rumble_vendor_allocated(3,$l['key'])===2,'Partial cart quantity reserves only selected goods');
$o3->rows[0]['adult']['S']=1;
check(!callop('issue',['po_id'=>$c])->success,'Changed order quantity blocks checkout');
$o3->rows[0]['adult']['S']=4;
callop('issue',['po_id'=>$c]); callop('cancel',['po_id'=>$c]); check(rumble_vendor_allocated(3,$l['key'])===0 && get_post_meta($c,'_po_number',true),'Cancellation releases quantities and retains PO history');
$wpdb->busy=true; check(!callop('add',['order_id'=>3,'lines'=>'[]'])->success,'Concurrent update returns retry without mutation'); $wpdb->busy=false;
$GLOBALS['can_access']=false; check(!callop('preview',['order_id'=>1])->success,'Non-employees cannot view purchasing data');
$GLOBALS['can_access']=true; $GLOBALS['bad_nonce']=true; try { callop('issue',['po_id'=>$c]); check(false,'Nonce rejection'); } catch (RuntimeException $e) { check($e->getMessage()==='Bad nonce','Invalid nonce rejected'); }
$GLOBALS['bad_nonce']=false;
$legacy=wp_insert_post(['post_type'=>'eject_po','post_status'=>'draft']); update_post_meta($legacy,'_order_ids',[3]);
check(!callop('preview',['order_id'=>3])->success, 'Legacy PO blocks accidental duplicate purchase');
check(callop('cancel',['po_id'=>$legacy])->success && callop('preview',['order_id'=>3])->success, 'Purchaser can retire an unpurchased legacy draft without deleting history');
$stockOrder=new VendorTestOrder(4,[row(41,'OneStop','M',5),row(42,'OneStop','2XL',5)]);
$p=callop('preview',['order_id'=>4]);
$stockInputs=array_map(fn($l)=>['key'=>$l['key'],'qty'=>0,'stock_qty'=>5,'vendor'=>''],$p->data['lines']);
$before=count($GLOBALS['posts']);
check(callop('add',['order_id'=>4,'lines'=>json_encode($stockInputs)])->success,'Stock-only order saves without vendor');
check(count($GLOBALS['posts'])===$before && $stockOrder->status==='on-order','Stock-only supply creates no PO and advances covered order');
$stockOrder->status='on-hold';
check(!callop('add',['order_id'=>4,'lines'=>json_encode($stockInputs)])->success,'Repeated stock pull cannot cover the same goods twice');
$mixed=new VendorTestOrder(5,[row(51,'OneStop','M',5)]);
$p=callop('preview',['order_id'=>5]); $key=$p->data['lines'][0]['key'];
check(!callop('add',['order_id'=>5,'lines'=>json_encode([['key'=>$key,'qty'=>4,'stock_qty'=>2,'vendor'=>'OneStop']])])->success,'Stock plus purchase cannot exceed requirement');
check(!callop('add',['order_id'=>5,'lines'=>json_encode([['key'=>$key,'qty'=>0,'stock_qty'=>1.5]])])->success,'Fractional stock pull rejected');
$r=callop('add',['order_id'=>5,'lines'=>json_encode([['key'=>$key,'qty'=>3,'stock_qty'=>2,'vendor'=>'OneStop']])]);
check($r->success && $mixed->status==='on-hold','Mixed supply waits for purchase confirmation');
$po=$r->data['ids'][0]; callop('issue',['po_id'=>$po]); callop('confirm',['po_id'=>$po,'confirmation'=>'STOCK-MIX']);
check($mixed->status==='on-order' && rumble_vendor_allocated(5,$key,true)===5,'Stock counts together with confirmed purchases');
$indicators=rumble_vendor_cart_indicators();
check($indicators[1]['qty']===12 && count($indicators[1]['carts'])===2,'Cart indicator combines multiple vendors without losing cart links');
check(!isset($indicators[3]),'Cancelled and legacy POs do not show an active cart indicator');
check(!isset($indicators[4]) && $indicators[5]['qty']===3,'Stock pulls are not mislabeled as vendor cart quantities');
$sizeLines=[];
foreach (['S'=>3,'M'=>2,'L'=>2,'XL'=>6] as $size=>$qty) $sizeLines[]=['code'=>'5000','color'=>'Black','size'=>$size,'qty'=>$qty];
$sizeLines[]=['code'=>'5000','color'=>'Black','size'=>'L','qty'=>3];
$sizeLines[]=['code'=>'5000','color'=>'White','size'=>'M','qty'=>7];
$sizeLines[]=['code'=>'5000','color'=>'Black','size'=>'Youth M','qty'=>4];
$sizeGroups=rumble_vendor_consolidated_sizes($sizeLines);
check(count($sizeGroups)===3 && implode(' ',array_map(fn($size)=>$sizeGroups[0]['quantities'][$size] ?? 0,$sizeGroups[0]['sizes']))==='0 3 2 5 6 0','Consolidation merges garment/color quantities across orders in labeled size order');
check(implode(' ',array_map(fn($size)=>$sizeGroups[1]['quantities'][$size] ?? 0,$sizeGroups[1]['sizes']))==='0 0 7 0 0 0' && $sizeGroups[2]['youth'],'Colors and youth sizes remain separate');
$sizeLines[]=['code'=>'5000','color'=>'Black','size'=>'XXXL','qty'=>2];
$sizeLines[]=['code'=>'5000','color'=>'Black','size'=>'XS','qty'=>1];
$sizeGroups=rumble_vendor_consolidated_sizes($sizeLines);
check(implode(' ',array_map(fn($size)=>$sizeGroups[0]['quantities'][$size] ?? 0,$sizeGroups[0]['sizes']))==='1 3 2 5 6 0 2','Extended sizes retain correct order and normalize 3XL alias');
check(strlen(rumble_vendor_po_number(44984))===10,'New PO is exactly 10 characters');
check(strlen(rumble_vendor_po_number(1234567))===10 && rumble_vendor_po_number(1234567)!==rumble_vendor_po_number(1234568),'Large IDs retain short unique PO numbers');
$oneStopOrder=new VendorTestOrder(6,[row(61,'One Stop','M',2)]);
$p=callop('preview',['order_id'=>6]); $l=$p->data['lines'][0];
$r=callop('add',['order_id'=>6,'lines'=>json_encode([['key'=>$l['key'],'qty'=>2,'vendor'=>'One Stop']])]); $oneStopPO=$r->data['ids'][0];
callop('issue',['po_id'=>$oneStopPO]);
check(callop('confirm',['po_id'=>$oneStopPO])->success && $oneStopOrder->status==='on-order','OneStop purchase confirms without vendor confirmation number');
check(!str_contains(end($oneStopOrder->notes),'vendor confirmation'),'OneStop notes do not invent a vendor confirmation');
check(rumble_vendor_ordered_label($oneStopPO, 'Ordered') === 'Ordered by Eric on 10-05-26 @ 12:00PM', 'Purchased summary uses recorded purchaser and local timestamp');
check(rumble_vendor_ordered_label($oneStopPO, 'Received') === 'Ordered by Eric on 10-05-26 @ 12:00PM · Received', 'Received summary retains purchase attribution');
check(rumble_vendor_ordered_label($c, 'Cancelled') === 'Cancelled', 'Unpurchased summary keeps cart state');
update_post_meta($oneStopPO, '_ordered_by_user_id', ''); update_post_meta($oneStopPO, '_ordered_at', '');
check(rumble_vendor_ordered_label($oneStopPO, 'Ordered') === 'Ordered by unknown user (time not recorded)', 'Missing historical attribution is explicit rather than invented');
$correctedOrder=new VendorTestOrder(7,[row(71,'OneStop','XL',1),row(72,'OneStop','XL',1)]);
$correctedOrder->rows[0]['color']='Kelly Green'; $correctedOrder->rows[1]['color']='Yellow';
$p=callop('preview',['order_id'=>7]);
$inputs=array_map(fn($l)=>['key'=>$l['key'],'vendor'=>'OneStop','qty'=>1],$p->data['lines']);
$r=callop('add',['order_id'=>7,'lines'=>json_encode($inputs)]); $correctedPO=$r->data['ids'][0];
$correctedOrder->rows[0]['color']='Turf Green'; $correctedOrder->rows[0]['title']='PC54 Turf Green';
$correctedOrder->rows[1]['color']='Daisy'; $correctedOrder->rows[1]['title']='PC54 Daisy';
$correctedOrder->rows[0]['item_ids']=[171]; $correctedOrder->rows[1]['item_ids']=[172];
$lines=rumble_vendor_lines($correctedPO);
check(array_column($lines,'color')===['Turf Green','Daisy'], 'Draft follows both corrected colors after the editor regenerates order item IDs');
check(array_column($lines,'qty')===[1,1] && array_column($lines,'item_ids')===[[171],[172]], 'Color sync preserves quantities and links to current order items');
$p=callop('preview',['order_id'=>7]);
check(array_sum(array_column($p->data['lines'],'available'))===0, 'Corrected colors stay reserved and cannot be purchased twice');
check(!callop('add',['order_id'=>7,'lines'=>json_encode($inputs)])->success, 'Stale browser selections cannot add old colors');
check(callop('issue',['po_id'=>$correctedPO])->success, 'Corrected draft issues without rebuilding cart');
check(array_column(get_post_meta($correctedPO,'_rumble_vendor_lines',true),'description')===['PC54 Turf Green','PC54 Daisy'], 'Issuing persists corrected descriptions and allocation keys');
$items=json_decode(get_post_meta($correctedPO,'_items',true),true);
check(array_column($items,'color')===['Turf Green','Daisy'], 'Legacy PO item metadata uses corrected colors');
$correctedOrder->rows[0]['color']='Red';
check(rumble_vendor_lines($correctedPO)[0]['color']==='Turf Green' && !callop('confirm',['po_id'=>$correctedPO])->success, 'Issued PO stays fixed and changed purchase requires review');
$correctedOrder->rows[0]['color']='Turf Green';
check(callop('confirm',['po_id'=>$correctedPO])->success && $correctedOrder->status==='on-order', 'Corrected purchase completes normal order coverage');
$service = row(801, 'The Bear Traxs', '???', 409);
$service['item_code'] = '000';
$service['title'] = 'Adding numbers to the back of all 409 shirts';
$late = new VendorTestOrder(80, [row(802, 'OneStop', 'S', 409)]);
$p = callop('preview', ['order_id'=>80]);
$r = callop('add', ['order_id'=>80, 'lines'=>json_encode([['key'=>$p->data['lines'][0]['key'], 'vendor'=>'OneStop', 'qty'=>409]])]);
$latePO = $r->data['ids'][0];
callop('issue', ['po_id'=>$latePO]); callop('confirm', ['po_id'=>$latePO]);
$late->status = 'processing';
$late->rows = [$service, row(803, 'OneStop', 'S', 410), row(804, 'OneStop', 'M', 1)];
$late->status = 'on-hold';
$p = callop('preview', ['order_id'=>80]);
check(count($p->data['lines']) === 2 && array_sum(array_column($p->data['lines'], 'available')) === 2, 'Late additions exclude internal decoration charges and subtract purchased garments after IDs change');
$late->rows[1]['adult']['S'] = 409;
$p = callop('preview', ['order_id'=>80]);
check(count($p->data['lines']) === 1 && $p->data['lines'][0]['size'] === 'M', 'Fully purchased garments and internal service row are absent from purchasing preview');
echo "$checks checks passed.\n";
