<?php
if (!defined('ABSPATH')) exit;

function rumble_accounting_bank_parse(string $csv, string $source): array {
  if ($source === '' || strlen($source) > 60) throw new InvalidArgumentException('Enter an account label, such as Chase checking 1234. Use the same label on later imports.');
  if (strlen($csv) > 2 * 1024 * 1024 || strpos($csv, "\0") !== false) throw new InvalidArgumentException('Use a CSV file no larger than 2 MB.');
  $stream = fopen('php://temp', 'r+'); fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv)); rewind($stream);
  $headers = fgetcsv($stream, 0, ',', '"', '');
  if (!$headers) { fclose($stream); throw new InvalidArgumentException('The CSV is empty.'); }
  $headers = array_map(fn($s)=>strtolower(trim($s)), $headers);
  $date_col = array_search('posting date', $headers, true);
  if ($date_col === false) $date_col = array_search('post date', $headers, true);
  $description_col = array_search('description', $headers, true);
  $amount_col = array_search('amount', $headers, true);
  if ($date_col === false || $description_col === false || $amount_col === false) { fclose($stream); throw new InvalidArgumentException('Expected Chase CSV columns: Posting Date (or Post Date), Description, Amount. Download activity as CSV from Chase.'); }
  $rows = []; $occurrences = []; $line = 1;
  try {
    while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
      $line++;
      if (!array_filter($row, fn($v)=>trim((string)$v) !== '')) continue;
      if ($line > 5001) throw new InvalidArgumentException('Import at most 5,000 transactions at a time.');
      $raw_date = trim($row[$date_col] ?? ''); $date = null;
      foreach (['!m/d/Y','!Y-m-d'] as $format) { $d = DateTimeImmutable::createFromFormat($format,$raw_date); if ($d && $d->format(substr($format,1)) === $raw_date) { $date=$d->format('Y-m-d'); break; } }
      $description = sanitize_text_field($row[$description_col] ?? '');
      $raw_amount = trim($row[$amount_col] ?? '');
      if (!$date || $date > current_time('Y-m-d') || $description === '' || !preg_match('/^-?\d{1,9}(?:\.\d{1,2})?$/D',$raw_amount)) throw new InvalidArgumentException('Invalid date, description, or amount on CSV row '.$line.'. Nothing was imported.');
      $amount = rumble_accounting_cents(ltrim($raw_amount,'-')) * (strpos($raw_amount,'-') === 0 ? -1 : 1);
      if (!$amount) continue;
      $base = hash('sha256',strtolower($source).'|'.$date.'|'.$description.'|'.$amount);
      $occurrences[$base] = ($occurrences[$base] ?? 0) + 1;
      $id = hash('sha256',$base.'|'.$occurrences[$base]);
      $rows[$id] = ['date'=>$date,'description'=>$description,'amount'=>$amount,'source'=>$source,'ignored'=>false,'created'=>current_time('mysql'),'user'=>get_current_user_id()];
    }
  } finally { fclose($stream); }
  if (!$rows) throw new InvalidArgumentException('No nonzero transactions found in this CSV.');
  return $rows;
}
function rumble_accounting_bank_allocated(array $data, string $id): int {
  $total=0;
  foreach ($data['entries'] as $e) if (!$e['void'] && ($e['bank_id'] ?? '') === $id) $total += $e['amount'];
  return $total;
}
function rumble_accounting_bank_apply(array $data, array $p): array {
  $op=$p['operation']; $id=sanitize_key($p['id'] ?? '');
  if ($op === 'bank_import') {
    $source = sanitize_text_field(trim($p['source'] ?? ''));
    $rows=rumble_accounting_bank_parse((string)($p['csv'] ?? ''),$source);
    $added=0;
    foreach ($rows as $key=>$row) if (!isset($data['bank'][$key])) { $data['bank'][$key]=$row; $added++; }
    $data['bank_last_import']=['added'=>$added,'duplicates'=>count($rows)-$added,'at'=>current_time('mysql')];
  } else {
    $bank=$data['bank'][$id] ?? null;
    if (!$bank) throw new InvalidArgumentException('Bank transaction not found.');
    $remaining=abs($bank['amount'])-rumble_accounting_bank_allocated($data,$id);
    if ($op === 'bank_recheck') {
      if (rumble_accounting_bank_allocated($data,$id)) throw new InvalidArgumentException('Void the linked entries in transaction history before reviewing the bank correction.');
      $data['bank'][$id]['bank_review']=false;
    } elseif ($op === 'bank_ignore' || $op === 'bank_restore') {
      if ($op === 'bank_ignore' && rumble_accounting_bank_allocated($data,$id)) throw new InvalidArgumentException('Void linked accounting entries before ignoring this transaction.');
      $data['bank'][$id]['ignored']=$op === 'bank_ignore';
    } elseif ($op === 'bank_record' || $op === 'bank_match') {
      if (!empty($bank['pending']) || !empty($bank['removed']) || !empty($bank['bank_review'])) throw new InvalidArgumentException('Only posted, current bank transactions can be assigned. Review the bank correction first.');
      if ($bank['ignored'] || $remaining <= 0) throw new InvalidArgumentException('This transaction is already reviewed.');
      if ($op === 'bank_match') {
        $entry_id=sanitize_key($p['entry_id'] ?? ''); $entry=$data['entries'][$entry_id] ?? null;
        if (!$entry || $entry['void'] || !empty($entry['bank_id']) || $entry['kind'] !== 'payment' || $entry['amount'] > $remaining) throw new InvalidArgumentException('Choose an unlinked payment within the remaining amount.');
        $account=$data['accounts'][$entry['account']];
        if (($bank['amount'] > 0) !== ($account['type'] === 'receivable')) throw new InvalidArgumentException('Money in can match collections; money out can match expenses or debt payments.');
        $data['entries'][$entry_id]['bank_id']=$id;
        $data['entries'][$entry_id]['bank_linked_at']=current_time('mysql');
        $data['entries'][$entry_id]['bank_linked_by']=get_current_user_id();
      } else {
        $account_id=sanitize_key($p['account'] ?? ''); $account=$data['accounts'][$account_id] ?? null;
        $amount=rumble_accounting_cents($p['amount'] ?? '');
        if (!$account || (($bank['amount'] > 0) !== ($account['type'] === 'receivable')) || $amount > $remaining) throw new InvalidArgumentException('Choose an appropriate account and an amount within the remaining bank transaction.');
        $before=array_keys($data['entries']);
        $data=rumble_accounting_apply($data,['version'=>$data['version'],'operation'=>'entry','account'=>$account_id,'kind'=>'payment','date'=>$bank['date'],'amount'=>number_format($amount/100,2,'.',''),'notes'=>$bank['source'].': '.$bank['description']]);
        $new=array_values(array_diff(array_keys($data['entries']),$before))[0];
        $data['entries'][$new]['bank_id']=$id;
        return $data;
      }
    } else throw new InvalidArgumentException('Unknown bank action.');
  }
  $data['version']++;
  return $data;
}
function rumble_accounting_bank_render(array $data): void {
  $rows=$data['bank'] ?? []; $pending=0; $in=0; $out=0;
  foreach($rows as $id=>$row) { if (!empty($row['pending'])) continue; if (!empty($row['bank_review']) || (empty($row['removed']) && !$row['ignored'] && rumble_accounting_bank_allocated($data,$id)<abs($row['amount']))) $pending++; if(empty($row['removed'])) {if($row['amount']>0)$in+=$row['amount'];else $out-= $row['amount'];} }
  ?>
  <section class="rumble-panel rumble-bank" id="bank-activity">
    <h2>Chase bank activity</h2>
    <p>Import Chase transactions, review them, then match them to your expense and debt tracker. CSV imports are available without a bank connection or Plaid setup.</p>
    <div class="rumble-accounting-summary">
      <div><strong><?php echo esc_html((string)$pending); ?></strong><p>Awaiting review</p></div>
      <div><strong><?php echo esc_html(rumble_accounting_money($in)); ?></strong><p>Money in · all imported activity</p></div>
      <div><strong><?php echo esc_html(rumble_accounting_money($out)); ?></strong><p>Money out · all imported activity</p></div>
    </div>
    <p>Imported bank activity does not change accounting balances until you record a payment. Linking an existing payment leaves its balance unchanged. Pending and removed transactions cannot be recorded.</p>
    <?php if ($rows): ?><p>Already imported a CSV? Check for overlapping dates before recording transactions from the live feed. CSV rows and live-feed rows are kept separately; link or ignore duplicates during review.</p><?php endif; ?>
    <details open><summary>Import Chase CSV</summary>
      <p>In Chase, download account activity as CSV. Use a consistent account label on every import. Reimporting the same rows skips duplicates; identical transactions are counted separately when they appear together in one file. Review overlapping exports for identical same-day payments.</p>
      <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="rumble-accounting-form">
      <?php wp_nonce_field('rumble_accounting'); ?>
      <input type="hidden" name="action" value="rumble_accounting_save"><input type="hidden" name="operation" value="bank_import"><input type="hidden" name="version" value="<?php echo esc_attr($data['version']); ?>">
      <?php rumble_accounting_input('Account label (e.g. Chase checking 1234)','source','','text',true); ?>
      <label>Chase CSV (up to 2 MB)<input class="rumble-filter-input" type="file" name="bank_csv" accept=".csv,text/csv" required></label>
      <button class="rumble-panel-action" type="submit">Import for review</button></form>
      <p>Supports checking and credit card exports with Posting Date / Post Date, Description, and Amount columns. Negative amounts are money out; positive amounts are money in. CSV files are processed privately and are not stored in the media library.</p>
    </details>
    <?php rumble_plaid_render(); ?>
    <?php if (!empty($data['bank_last_import'])): $last=$data['bank_last_import']; ?><p role="status"><?php echo esc_html('Last import: '.$last['added'].' added · '.$last['duplicates'].' duplicates skipped · '.$last['at']); ?></p><?php endif; ?>
    <?php if (!$rows): ?>
      <div class="rumble-bank-empty"><h3>Your bank review queue is ready</h3><p>Connect Chase above or import a CSV. Your real transactions will appear here with options to record, split, link to an existing payment, or ignore.</p><p>For example: a $2,200 payment to Carl can be recorded as $1,200 rent, then $1,000 business principal. This example has not been added to your books.</p></div>
    <?php else:
      uasort($rows,fn($a,$b)=>strcmp($b['date'],$a['date']));
      foreach ([false=>'Needs review',true=>'Reviewed activity'] as $reviewed=>$title): ?>
      <details <?php echo !$reviewed?'open':''; ?>><summary><?php echo esc_html($title); ?></summary>
      <?php $count=0; foreach($rows as $id=>$row): $allocated=rumble_accounting_bank_allocated($data,$id); $remaining=abs($row['amount'])-$allocated; if ((bool)$reviewed !== (empty($row['bank_review']) && ($row['ignored'] || $remaining<=0 || !empty($row['removed']) || !empty($row['pending'])))) continue; $count++; ?>
      <article class="rumble-bank-row">
      <h3><?php echo esc_html($row['description']); ?></h3><p><?php echo esc_html($row['date'].' · '.$row['source'].' · '.($row['amount']<0?'Money out: ':'Money in: ').rumble_accounting_money(abs($row['amount']))); ?></p>
      <?php foreach($data['entries'] as $entry) if (!$entry['void'] && ($entry['bank_id'] ?? '')===$id): ?><p><?php echo esc_html('Linked: '.$data['accounts'][$entry['account']]['name'].' · '.rumble_accounting_money($entry['amount'])); ?></p><?php endif; ?>
      <?php if (!empty($row['bank_review'])): ?><p role="alert"><strong>Bank correction needs review.</strong> Chase changed or removed this transaction after it was linked. Recorded accounting entries have been kept. Void the linked entries in transaction history, then acknowledge this correction before assigning the updated amount.</p>
      <?php if (!$allocated): rumble_accounting_form_start($data,'bank_recheck',$id); ?><button class="rumble-panel-action" type="submit">Acknowledge bank correction</button></form><?php endif; ?>
      <?php elseif (!empty($row['removed'])): ?><p>Removed by bank · excluded from activity totals</p>
      <?php elseif (!empty($row['pending'])): ?><p>Pending · waiting for the bank to post this transaction</p>
      <?php elseif ($row['ignored']): ?><p>Ignored · excluded from accounting</p><?php rumble_accounting_form_start($data,'bank_restore',$id); ?><button class="rumble-panel-action" type="submit">Return to review</button></form>
      <?php elseif ($remaining>0): ?><p><strong><?php echo esc_html('Still to assign: '.rumble_accounting_money($remaining)); ?></strong></p>
      <details><summary>Record payment / split across accounts</summary>
      <?php rumble_accounting_form_start($data,'bank_record',$id); ?>
      <label>Account<select name="account" class="rumble-filter-input" required><option value="">Choose account</option><?php foreach($data['accounts'] as $aid=>$a) if ($a['active'] && (($row['amount']>0) === ($a['type']==='receivable'))): ?><option value="<?php echo esc_attr($aid); ?>"><?php echo esc_html($a['name']); ?></option><?php endif; ?></select></label>
      <?php rumble_accounting_input('Amount to assign ($)','amount',number_format($remaining/100,2,'.',''),'number',true); ?><button class="rumble-panel-action" type="submit">Record this amount</button></form><p>For a split, record the first amount, then assign the remainder. Check existing payments below before recording another payment.</p></details>
      <details><summary>Link a payment already in Accounting</summary>
      <?php rumble_accounting_form_start($data,'bank_match',$id); ?>
      <label>Existing payment (check date and amount)<select class="rumble-filter-input" name="entry_id" required><option value="">Choose recorded payment</option>
      <?php foreach($data['entries'] as $eid=>$entry) if (!$entry['void'] && empty($entry['bank_id']) && $entry['kind']==='payment' && $entry['amount']<=$remaining && (($row['amount']>0)===($data['accounts'][$entry['account']]['type']==='receivable'))): ?><option value="<?php echo esc_attr($eid); ?>"><?php echo esc_html($entry['date'].' · '.$data['accounts'][$entry['account']]['name'].' · '.rumble_accounting_money($entry['amount']).' · '.$entry['notes']); ?></option><?php endif; ?></select></label><button class="rumble-panel-action" type="submit">Link existing payment</button></form></details>
      <?php if (!$allocated): rumble_accounting_form_start($data,'bank_ignore',$id); ?><button class="rumble-panel-action" type="submit">Ignore / outside this tracker</button></form><?php endif; ?>
      <?php else: ?><p>Fully matched</p><?php endif; ?></article>
      <?php endforeach; if(!$count): ?><p>No transactions in this group.</p><?php endif; ?></details>
      <?php endforeach; endif; ?>
  </section>
  <?php
}
