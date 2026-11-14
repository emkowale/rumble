<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/accounting-bank.php';
require_once __DIR__.'/accounting-plaid.php';

// This feature deliberately has no administrator or configurable role bypass.
function rumble_accounting_can_access(): bool {
  $user = wp_get_current_user();
  return $user && $user->exists() && strtolower((string) $user->user_login) === 'eric' && rumble_current_user_can_access();
}
function rumble_accounting_seed(): array {
  $data = ['version'=>1, 'accounts'=>[], 'entries'=>[]];
  $add = function($id, $type, $name, $opening, $monthly, $notes) use (&$data) {
    $data['accounts'][$id] = compact('type','name','opening','monthly','notes') + ['active'=>true];
  };
  $items = [['RJs',433550],['Coonans',244860],['Sins of a madman',57771],['redburn',115540],['Ride the wind',89082],['The Sandbar',236575],['Temporary Kicks (loss)',111306],['1 2x4 panel LED (row 9)',6000],['Wrecking Crue #44934',37708],['Wrecking Crue #44996',121400],['Temporary Job loss #44509',null],['1 2x4 panel LED (row 13)',6000]];
  foreach ($items as $i=>$item) $add('carl-'.$i,'receivable',$item[0],$item[1],null,($i===8 || $i===9 ? 'Did Carl pay Juan? Confirm before settling. ' : '').($i===10 ? 'Amount missing in source. ' : '').'Carl Debt, row '.($i+2).'.');
  foreach ([['electric',58300,'Allocation in sheet: 1/2,1/4,1/4; amount treated as listed, allocation not applied.'],['water/sewer',6000,'Allocation in sheet: 3/4,1/6,1/6 (does not sum to 100%); confirm split.'],['trash',null,'Allocation: 1/2,1/4,1/4. Amount missing.'],['Google email',null,'Amount missing.'],['Liquidweb',null,'Amount missing.'],['Supplies',null,'Amount missing.'],['Rent to Carl',120000,'Separate from business purchase. Proposed rent reduction is not applied.']] as $i=>$item) $add('expense-'.$i,'expense',$item[0],null,$item[1],$item[2]);
  $add('business','debt','Business purchase — Carl',10000000,100000,'Purchase price $100,000. Sheet lists $2,200 combined: $1,200 rent + $1,000 principal. May–October payments imported as listed, not bank-verified. November is planned, not recorded.');
  $add('dtg','debt','DTG printer — Carl',1900000,29800,'Needs confirmation: sheet shows original $22,000, then $19,000 and $298. Using $19,000 as opening balance on 2026-10-26 and $298 monthly target.');
  $add('embroidery','debt','Embroidery machine — Carl',770000,26600,'Needs confirmation: sheet shows original $8,900, then $7,700 and $266. Using $7,700 as opening balance on 2026-10-26 and $266 monthly target.');
  for ($m=5;$m<=10;$m++) $data['entries']['import-'.$m] = ['account'=>'business','kind'=>'payment','amount'=>100000,'date'=>sprintf('2026-%02d-01',$m),'notes'=>'Imported from Carl Debt; listed payment, not bank-verified.','created'=>'2026-10-26 00:00:00','user'=>0,'void'=>false];
  return $data;
}
function rumble_accounting_data(): array {
  $data = get_option('rumble_accounting_v1', false);
  if ($data === false) {
    add_option('rumble_accounting_v1', rumble_accounting_seed(), '', false);
    $data = get_option('rumble_accounting_v1');
  }
  return $data;
}
// Store money as integer cents; never accept signs, exponents, or excess decimals.
function rumble_accounting_cents($value, bool $nullable = false): ?int {
  $value = trim((string) $value);
  if ($nullable && $value === '') return null;
  if (!preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $value)) throw new InvalidArgumentException('Enter a positive dollar amount with at most two decimal places.');
  $parts = explode('.', $value);
  return (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
}
function rumble_accounting_balance(array $data, string $id, string $through): ?int {
  $a = $data['accounts'][$id];
  if ($a['opening'] === null) return null;
  $balance = $a['opening'];
  foreach ($data['entries'] as $e) if (!$e['void'] && $e['account'] === $id && $e['date'] <= $through) $balance += $e['kind'] === 'charge' ? $e['amount'] : -$e['amount'];
  return $balance;
}
function rumble_accounting_money($cents): string { return $cents === null ? 'Not set' : '$'.number_format($cents / 100, 2); }
function rumble_accounting_apply(array $data, array $p): array {
  if ((string)($p['version'] ?? '') !== (string)$data['version']) throw new InvalidArgumentException('This page is out of date. Reload Accounting before saving.');
  $op = $p['operation'] ?? '';
  $id = sanitize_key($p['id'] ?? '');
  if (strpos((string)$op, 'bank_') === 0) return rumble_accounting_bank_apply($data, $p);
  if ($op === 'account') {
    $old = $data['accounts'][$id] ?? null;
    $type = $old['type'] ?? sanitize_key($p['type'] ?? '');
    if (!in_array($type, ['expense','debt','receivable'], true)) throw new InvalidArgumentException('Choose an account type.');
    $name = sanitize_text_field($p['name'] ?? '');
    if ($name === '') throw new InvalidArgumentException('Enter an account name.');
    $id = $old ? $id : wp_generate_uuid4();
    $data['account_history'][] = ['account'=>$id,'before'=>$old,'at'=>current_time('mysql'),'user'=>get_current_user_id()];
    $data['accounts'][$id] = ['type'=>$type,'name'=>$name,'opening'=>$type === 'expense' ? null : rumble_accounting_cents($p['opening'] ?? '',true),'monthly'=>rumble_accounting_cents($p['monthly'] ?? '',true),'notes'=>sanitize_textarea_field($p['notes'] ?? ''),'active'=>($p['active'] ?? '') === '1'];
  } elseif ($op === 'entry') {
    $id = sanitize_key($p['account'] ?? '');
    $a = $data['accounts'][$id] ?? null;
    if (!$a || !$a['active']) throw new InvalidArgumentException('Choose an active account.');
    $kind = sanitize_key($p['kind'] ?? '');
    if (!in_array($kind, ['payment','charge'],true) || ($a['type'] === 'expense' && $kind !== 'payment')) throw new InvalidArgumentException('Choose a valid transaction type.');
    $date = $p['date'] ?? '';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date || $date > current_time('Y-m-d')) throw new InvalidArgumentException('Use a valid date on or before today. Future payments are not recorded as paid.');
    $amount = rumble_accounting_cents($p['amount'] ?? '');
    if ($amount <= 0) throw new InvalidArgumentException('Amount must be greater than zero.');
    $balance = rumble_accounting_balance($data,$id,current_time('Y-m-d'));
    if ($kind === 'payment' && $a['type'] !== 'expense' && ($balance === null || $amount > $balance)) throw new InvalidArgumentException('Set the opening balance first, and keep payments within the outstanding balance.');
    if (trim((string)($p['notes'] ?? '')) === '') throw new InvalidArgumentException('Enter a note or payment reference.');
    $data['entries'][wp_generate_uuid4()] = ['account'=>$id,'kind'=>$kind,'amount'=>$amount,'date'=>$date,'notes'=>sanitize_textarea_field($p['notes'] ?? ''),'created'=>current_time('mysql'),'user'=>get_current_user_id(),'void'=>false];
  } elseif ($op === 'void') {
    if (!isset($data['entries'][$id]) || $data['entries'][$id]['void']) throw new InvalidArgumentException('That transaction is unavailable or already voided.');
    $reason = sanitize_text_field($p['reason'] ?? '');
    if ($reason === '') throw new InvalidArgumentException('Enter a reason for this correction.');
    $data['entries'][$id]['void'] = true;
    $data['entries'][$id]['void_reason'] = $reason;
    $data['entries'][$id]['void_at'] = current_time('mysql');
    $data['entries'][$id]['void_user'] = get_current_user_id();
  } else throw new InvalidArgumentException('Unknown accounting action.');
  $data['version']++;
  return $data;
}
add_action('admin_post_nopriv_rumble_accounting_save', function() { wp_die('Sign in as Eric to use Accounting.', '', ['response'=>403]); });
add_action('admin_post_rumble_accounting_save', function() {
  if (!rumble_accounting_can_access()) wp_die('Accounting is available to Eric only.', '', ['response'=>403]);
  check_admin_referer('rumble_accounting');
  // Atomic short-lived write lock plus version check prevents double submissions/lost updates.
  $lock = 'rumble_accounting_write_lock';
  if (!add_option($lock, time(), '', false)) {
    $at = (int)get_option($lock);
    if ($at && $at < time()-60) delete_option($lock);
    wp_die('Another accounting save is in progress. Reload Accounting and try again.', '', ['response'=>409,'back_link'=>true]);
  }
  $error = '';
  try {
    $post = wp_unslash($_POST);
    if (($post['operation'] ?? '') === 'bank_import') {
      $file = $_FILES['bank_csv'] ?? [];
      if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '') || filesize($file['tmp_name']) > 2 * 1024 * 1024) throw new InvalidArgumentException('Choose a CSV file no larger than 2 MB.');
      $post['csv'] = file_get_contents($file['tmp_name']);
    }
    $data = rumble_accounting_apply(rumble_accounting_data(), $post);
    if (!update_option('rumble_accounting_v1', $data, false)) throw new RuntimeException('The save failed. Reload Accounting and try again.');
  } catch (Throwable $e) { $error = $e->getMessage(); }
  finally { delete_option($lock); }
  if ($error) wp_die(esc_html($error), 'Accounting', ['response'=>400,'back_link'=>true]);
  wp_safe_redirect(add_query_arg('saved','1',home_url('/rumble/accounting/'))); exit;
});
add_action('wp_enqueue_scripts', function() {
  if (!rumble_is_kiosk_page()) return;
  $path = trim((string)wp_parse_url($_SERVER['REQUEST_URI'] ?? '',PHP_URL_PATH),'/');
  if ($path !== 'rumble/accounting' && get_query_var('rumble_screen') !== 'accounting') return;
  wp_enqueue_style('rumble-accounting', RUMBLE_URL.'assets/accounting.css', ['rumble-front'], filemtime(RUMBLE_PATH.'assets/accounting.css'));
});
function rumble_accounting_form_start(array $data, string $op, string $id = ''): void {
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="rumble-accounting-form">';
  wp_nonce_field('rumble_accounting');
  foreach (['action'=>'rumble_accounting_save','operation'=>$op,'version'=>$data['version'],'id'=>$id] as $k=>$v) echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr($v).'">';
}
function rumble_accounting_input(string $label,string $name,$value='',string $type='text',bool $required=false): void {
  echo '<label>'.esc_html($label).'<input class="rumble-filter-input" type="'.esc_attr($type).'" name="'.esc_attr($name).'" value="'.esc_attr($value).'"'.($required?' required':'').($type==='number'?' min="0" max="999999999.99" step="0.01" inputmode="decimal"':'').'></label>';
}
function rumble_accounting_account_fields(array $data, string $id = ''): void {
  $a = $data['accounts'][$id] ?? ['name'=>'','type'=>'expense','opening'=>null,'monthly'=>null,'notes'=>'','active'=>true];
  rumble_accounting_form_start($data,'account',$id);
  if (!$id) echo '<label>Type<select class="rumble-filter-input" name="type"><option value="expense">Monthly expense</option><option value="debt">Debt we owe</option><option value="receivable">Carl owes us</option></select></label>';
  rumble_accounting_input('Name','name',$a['name'],'text',true);
  if (!$id || $a['type'] !== 'expense') rumble_accounting_input('Opening balance ($; blank if unknown)','opening',$a['opening'] === null ? '' : number_format($a['opening']/100,2,'.',''),'number');
  rumble_accounting_input('Monthly amount / target ($)','monthly',$a['monthly'] === null ? '' : number_format($a['monthly']/100,2,'.',''),'number');
  echo '<label>Notes<textarea class="rumble-filter-input" name="notes" rows="3">'.esc_textarea($a['notes']).'</textarea></label><label>Status<select class="rumble-filter-input" name="active"><option value="1"'.selected($a['active'],true,false).'>Active</option><option value="0"'.selected($a['active'],false,false).'>Archived</option></select></label><button class="rumble-panel-action" type="submit">Save account</button></form>';
}
function rumble_render_accounting_screen(): void {
  if (!rumble_accounting_can_access()) wp_die('Accounting is available to Eric only.', '', ['response'=>403]);
  rumble_enqueue_busy_assets();
  $data = rumble_accounting_data(); $today = current_time('Y-m-d');
  $month = sanitize_text_field(wp_unslash($_GET['month'] ?? substr($today,0,7)));
  if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month)) $month=substr($today,0,7);
  $end = min($today, date('Y-m-t',strtotime($month.'-01')));
  $totals = ['debt'=>0,'receivable'=>0,'expense'=>0]; $unknown = ['debt'=>0,'receivable'=>0,'expense'=>0];
  foreach ($data['accounts'] as $id=>$a) {
    if ($a['type'] === 'expense' && !$a['active']) continue;
    $n = $a['type'] === 'expense' ? $a['monthly'] : rumble_accounting_balance($data,$id,$today);
    if ($n === null) $unknown[$a['type']]++; else $totals[$a['type']] += $n;
  }
  ?>
  <div class="rumble-accounting">
  <section class="rumble-hero"><div><h1>Accounting</h1><p>Eric’s office · Expenses, Carl’s receivables, and debt paydown</p></div></section>
  <?php if (isset($_GET['saved'])): ?><p role="status" class="rumble-panel">Accounting saved.</p><?php endif; ?>
  <div class="rumble-accounting-summary">
  <?php foreach (['expense'=>'Known monthly expenses','debt'=>'Debt we owe today','receivable'=>'Carl owes us today'] as $type=>$label): ?>
  <section class="rumble-panel"><h2><?php echo esc_html($label); ?></h2><strong><?php echo esc_html(rumble_accounting_money($totals[$type])); ?></strong><p><?php echo esc_html($unknown[$type] ? $unknown[$type].' amount(s) still need to be entered.' : 'Based on recorded amounts.'); ?></p></section>
  <?php endforeach; ?></div>
  <?php rumble_accounting_bank_render($data); ?>
  <section class="rumble-panel"><h2>Starting point — review with Carl</h2><p>Imported from Carl Debt on October 26, 2026. This is a standalone tracker; changes here do not update Google Sheets. Rent, debt payments, and amounts Carl owes us stay separate. No interest or automatic offsets are applied.</p><p>The sheet proposes paying Carl $500 less per month and discussing an electricity/rent adjustment. Those are notes only. Record an agreed offset as two matching entries: a collection from Carl and a payment against the relevant debt or expense, with the same reference in both notes.</p><p>Business purchase: May–October principal payments are imported as listed; November’s $1,000 is planned and has not been recorded. Equipment balances and monthly targets need confirmation. Opening balances for equipment and receivables are as of October 26; earlier views are not historical statements.</p><p>The receivable lines total <?php echo esc_html(rumble_accounting_money(1459792)); ?>, matching the sheet’s total; the blank job-loss amount is excluded.</p><a href="https://docs.google.com/spreadsheets/d/18dsexj63lHj3kYStI-9Ga5J9LpYfLzmmMZL1rHkTfWo/edit#gid=2006458767" target="_blank" rel="noopener">Open source spreadsheet</a></section>
  <section class="rumble-panel"><h2>Record a payment, collection, or new charge</h2>
  <?php rumble_accounting_form_start($data,'entry'); ?>
  <label>Account<select class="rumble-filter-input" name="account" required><option value="">Choose account</option><?php foreach ($data['accounts'] as $id=>$a) if ($a['active']): ?><option value="<?php echo esc_attr($id); ?>"><?php echo esc_html(['expense'=>'Expense: ','debt'=>'We owe: ','receivable'=>'Carl owes: '][$a['type']].$a['name']); ?></option><?php endif; ?></select></label>
  <label>Transaction<select class="rumble-filter-input" name="kind"><option value="payment">Payment / collection / agreed offset (reduces balance)</option><option value="charge">New charge (increases debt or receivable)</option></select></label>
  <?php rumble_accounting_input('Date','date',$today,'date',true); rumble_accounting_input('Amount ($)','amount','','number',true); rumble_accounting_input('Notes / payment reference','notes','','text',true); ?>
  <button class="rumble-panel-action" type="submit">Record transaction</button></form></section>
  <section class="rumble-panel"><form method="get" action="<?php echo esc_url(home_url('/rumble/accounting/')); ?>" class="rumble-accounting-form"><?php rumble_accounting_input('Review month','month',$month,'month',true); ?><button class="rumble-panel-action" type="submit">View month</button></form><p>Balances above are current. Monthly figures below include non-voided transactions through <?php echo esc_html($end); ?>.</p></section>
  <?php foreach (['expense'=>'Monthly expenses','debt'=>'Three debts / paydown accounts','receivable'=>'What Carl owes us'] as $type=>$label): ?>
  <section class="rumble-panel"><h2><?php echo esc_html($label); ?></h2><div class="rumble-accounting-cards">
  <?php foreach ($data['accounts'] as $id=>$a): if ($a['type'] !== $type) continue;
    $paid=0; foreach ($data['entries'] as $e) if (!$e['void'] && $e['account']===$id && $e['kind']==='payment' && substr($e['date'],0,7)===$month && $e['date']<=$end) $paid+=$e['amount'];
    $balance=rumble_accounting_balance($data,$id,$today);
  ?>
  <article class="rumble-panel"><h3><?php echo esc_html($a['name'].(!$a['active']?' (archived)':'')); ?></h3>
  <p><?php echo esc_html($type==='expense'?'Monthly budget: '.rumble_accounting_money($a['monthly']):'Outstanding today: '.rumble_accounting_money($balance)); ?></p>
  <?php if ($type==='debt'): ?><p><?php echo esc_html('Monthly target: '.rumble_accounting_money($a['monthly'])); ?></p><?php endif; ?>
  <p><?php echo esc_html(($type==='receivable'?'Collected / offset this month: ':'Paid / offset this month: ').rumble_accounting_money($paid)); ?></p>
  <?php if ($type!=='receivable' && $a['monthly']!==null): ?><p><?php echo esc_html('Remaining monthly target: '.rumble_accounting_money(max(0,$a['monthly']-$paid))); ?></p><?php endif; ?>
  <p class="rumble-accounting-notes"><?php echo esc_html($a['notes']); ?></p><details><summary>Edit account</summary><?php rumble_accounting_account_fields($data,$id); ?></details></article>
  <?php endforeach; ?></div></section><?php endforeach; ?>
  <section class="rumble-panel"><details><summary>Add expense or account</summary><?php rumble_accounting_account_fields($data); ?></details></section>
  <section class="rumble-panel"><h2><?php echo esc_html($month.' transaction history'); ?></h2><p>To correct an entry, void it with a reason and record its replacement. Voided entries remain visible.</p><div class="rumble-status-table-wrap"><table class="rumble-status-table"><thead><tr><th>Date</th><th>Account</th><th>Type</th><th>Amount</th><th>Notes / correction</th></tr></thead><tbody>
  <?php $entries=$data['entries']; uasort($entries,fn($a,$b)=>strcmp($b['date'],$a['date']) ?: strcmp($b['created'],$a['created'])); $count=0; foreach ($entries as $id=>$e): if(substr($e['date'],0,7)!==$month) continue; $count++; ?>
  <tr><td><?php echo esc_html($e['date']); ?></td><td><?php echo esc_html($data['accounts'][$e['account']]['name']); ?></td><td><?php echo esc_html($e['void']?'VOID':($e['kind']==='charge'?'New charge':'Payment / collection')); ?></td><td><?php echo esc_html(rumble_accounting_money($e['amount'])); ?></td><td><?php echo esc_html($e['notes']); ?>
  <?php if ($e['void']): ?><p><?php echo esc_html($e['void_reason'].' · '.$e['void_at']); ?></p><?php else: ?><details><summary>Void / correct</summary><?php rumble_accounting_form_start($data,'void',$id); rumble_accounting_input('Correction reason','reason','','text',true); ?><button class="rumble-panel-action" type="submit">Void transaction</button></form></details><?php endif; ?></td></tr>
  <?php endforeach; if (!$count): ?><tr><td colspan="5">No transactions recorded for this month.</td></tr><?php endif; ?></tbody></table></div></section></div>
  <?php
}
