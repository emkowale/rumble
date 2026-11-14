<?php
if (!defined('ABSPATH')) exit;

// All bank secrets stay server-side; the existing Eric-only gate protects every request.
const RUMBLE_PLAID_OPTION = 'rumble_accounting_plaid_v1';
function rumble_plaid_settings(): array {
  return array_merge(['environment'=>'production','client_id'=>'','secret'=>'','connection'=>null], (array)get_option(RUMBLE_PLAID_OPTION, []));
}
function rumble_plaid_crypt(string $value, bool $decrypt = false): string {
  if (!function_exists('openssl_encrypt')) throw new RuntimeException('Bank connections require OpenSSL on this server.');
  $key=hash('sha256',wp_salt('auth').'|rumble-plaid-v1',true);
  if ($decrypt) {
    $raw=base64_decode($value,true);
    if ($raw === false || strlen($raw)<29) throw new RuntimeException('Bank credentials could not be unlocked. Save the Plaid credentials again.');
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
    if ($plain===false) throw new RuntimeException('Bank credentials could not be unlocked. Save the Plaid credentials again.');
    return $plain;
  }
  $iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($value,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
  if ($cipher===false) throw new RuntimeException('Could not protect bank credentials.');
  return base64_encode($iv.$tag.$cipher);
}
function rumble_plaid_api(string $path, array $body = [], ?array $settings = null): array {
  $allowed=['/institutions/search','/institutions/get_by_id','/link/token/create','/item/public_token/exchange','/item/get','/accounts/get','/transactions/sync','/item/remove'];
  if (!in_array($path,$allowed,true)) throw new InvalidArgumentException('Unsupported bank operation.');
  $settings=$settings ?? rumble_plaid_settings();$env=$settings['environment'];
  if (!in_array($env,['sandbox','production'],true) || !$settings['client_id'] || !$settings['secret']) throw new RuntimeException('Complete Plaid setup before connecting Chase.');
  $body['client_id']=$settings['client_id'];$body['secret']=rumble_plaid_crypt($settings['secret'],true);
  $response=wp_remote_post('https://'.$env.'.plaid.com'.$path,['timeout'=>20,'redirection'=>0,'headers'=>['Content-Type'=>'application/json','Plaid-Version'=>'2020-09-14'],'body'=>wp_json_encode($body)]);
  if (is_wp_error($response)) throw new RuntimeException('Could not reach Plaid. Please try again.');
  $json=json_decode(wp_remote_retrieve_body($response),true);
  if (wp_remote_retrieve_response_code($response)!==200 || !is_array($json)) {
    // Never echo provider messages, request bodies, access tokens, or credentials.
    $code=preg_replace('/[^A-Z_]/','',(string)($json['error_code'] ?? 'BANK_SERVICE_ERROR'));
    $messages=['ITEM_LOGIN_REQUIRED'=>'Chase needs you to reconnect and renew access.','INVALID_API_KEYS'=>'Plaid did not accept those credentials for this environment.','INSTITUTION_NOT_SUPPORTED'=>'Chase is not enabled for this Plaid account. Check Plaid’s institution access settings.','INSTITUTION_NOT_ENABLED'=>'Enable Chase OAuth access in your Plaid dashboard.','PRODUCT_NOT_READY'=>'Chase is still preparing transactions. Check again shortly.','TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION'=>'Bank activity changed during syncing. Please check again.','INVALID_ACCESS_TOKEN'=>'The connection is no longer valid. Disconnect and connect again.'];
    throw new RuntimeException(($messages[$code] ?? 'Plaid could not complete this request. Check your Plaid dashboard or try again.').' ['.$code.']');
  }
  return $json;
}
function rumble_plaid_store(array $settings): void {
  if (get_option(RUMBLE_PLAID_OPTION,false) === $settings) return;
  if (!update_option(RUMBLE_PLAID_OPTION,$settings,false)) throw new RuntimeException('Bank settings could not be saved.');
}
function rumble_plaid_lock(string $name, int $ttl): void {
  if (add_option($name,time(),'',false)) return;
  $at=(int)get_option($name);
  if ($at && $at<time()-$ttl) delete_option($name);
  throw new RuntimeException('Another bank or accounting operation is running. Please try again.');
}
function rumble_plaid_session_key(): string {
  return 'rumble_plaid_'.hash('sha256',get_current_user_id().'|'.wp_get_session_token());
}
function rumble_plaid_ready(array $settings): bool { return !empty($settings['client_id']) && !empty($settings['secret']); }
function rumble_plaid_schedule(): void {
  if (!wp_next_scheduled('rumble_plaid_sync') && !empty(rumble_plaid_settings()['connection'])) wp_schedule_event(time()+120,'hourly','rumble_plaid_sync');
}
add_action('init','rumble_plaid_schedule');

// Deterministic provider transaction IDs prevent duplicate polling imports. Manual ledger entries are never rewritten.
function rumble_plaid_merge(array $data, array $connection, array $accounts, array $pages): array {
  $names=[];
  foreach ($accounts as $a) $names[$a['account_id']]=$connection['name'].' · '.sanitize_text_field($a['name'] ?? 'Account').(!empty($a['mask'])?' •'.sanitize_text_field($a['mask']):'');
  foreach ($pages as $page) {
    foreach (array_merge($page['added'],$page['modified']) as $t) {
      $tid=(string)($t['transaction_id'] ?? '');$aid=(string)($t['account_id'] ?? '');
      if (!$tid || !isset($names[$aid])) throw new RuntimeException('Bank returned an unknown account or transaction. Nothing was saved.');
      if (($t['iso_currency_code'] ?? null) !== 'USD' || !empty($t['unofficial_currency_code'])) throw new RuntimeException('Only USD bank accounts are supported. Nothing was saved.');
      if (!is_numeric($t['amount'] ?? null) || !is_finite((float)$t['amount']) || abs((float)$t['amount'])>999999999.99) throw new RuntimeException('Bank returned an invalid amount. Nothing was saved.');
      $date=(string)($t['date'] ?? '');$d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
      if (!$d || $d->format('Y-m-d')!==$date) throw new RuntimeException('Bank returned an invalid date. Nothing was saved.');
      $key=hash('sha256','plaid|'.$connection['environment'].'|'.$connection['item_id'].'|'.$tid);
      $old=$data['bank'][$key] ?? null;
      $row=['date'=>$date,'description'=>sanitize_text_field($t['name'] ?? $t['merchant_name'] ?? 'Bank transaction'),'amount'=>(int)-round((float)$t['amount']*100),'source'=>$names[$aid],'ignored'=>$old['ignored'] ?? false,'created'=>$old['created'] ?? current_time('mysql'),'user'=>$old['user'] ?? 0,'provider'=>'plaid','provider_connection'=>$connection['id'],'provider_transaction'=>$tid,'provider_account'=>$aid,'pending'=>!empty($t['pending']),'removed'=>false,'bank_review'=>$old['bank_review'] ?? false];
      if ($old) {
        if (isset($old['previous_bank_values'])) $row['previous_bank_values']=$old['previous_bank_values'];
        $changed=$old['date']!==$row['date'] || $old['amount']!==$row['amount'] || $old['description']!==$row['description'] || !empty($old['removed']);
        if ($changed && rumble_accounting_bank_allocated($data,$key)>0) { $row['bank_review']=true; $row['previous_bank_values']=['date'=>$old['date'],'amount'=>$old['amount'],'description'=>$old['description']]; }
      }
      $data['bank'][$key]=$row;
    }
    foreach ($page['removed'] as $removed) {
      $key=hash('sha256','plaid|'.$connection['environment'].'|'.$connection['item_id'].'|'.($removed['transaction_id'] ?? ''));
      if (isset($data['bank'][$key])) { $data['bank'][$key]['removed']=true; if(rumble_accounting_bank_allocated($data,$key))$data['bank'][$key]['bank_review']=true; }
    }
  }
  // An account removed from consent cannot supply reviewable transactions anymore.
  foreach ($data['bank'] ?? [] as $key=>$row) if (($row['provider_connection'] ?? '')===$connection['id'] && !isset($names[$row['provider_account'] ?? ''])) {
    $data['bank'][$key]['removed']=true;
    if (rumble_accounting_bank_allocated($data,$key)) $data['bank'][$key]['bank_review']=true;
  }
  return $data;
}
function rumble_plaid_sync_locked(): array {
  $settings=rumble_plaid_settings();$connection=$settings['connection'];
  if (!$connection) throw new RuntimeException('Connect Chase first.');
  $access=rumble_plaid_crypt($connection['access_token'],true);
  $accounts=rumble_plaid_api('/accounts/get',['access_token'=>$access])['accounts'];
  $original=rumble_accounting_data()['plaid_cursors'][$connection['id']] ?? '';
  $pages=[];$cursor=$original;
  for ($attempt=0;$attempt<2;$attempt++) {
    $pages=[];$cursor=$original;
    try {
      for ($i=0;$i<15;$i++) {
        $body=['access_token'=>$access,'count'=>500];if($cursor!=='')$body['cursor']=$cursor;
        $page=rumble_plaid_api('/transactions/sync',$body);
        foreach(['added','modified','removed','next_cursor','has_more'] as $field) if (!array_key_exists($field,$page)) throw new RuntimeException('Incomplete response from bank. Nothing was saved.');
        $pages[]=$page;$cursor=$page['next_cursor'];
        if (!$page['has_more']) break;
        if ($i===14) throw new RuntimeException('Too much bank activity for one sync. Contact support before retrying. Nothing was saved.');
      }
      break;
    } catch (Throwable $e) {
      if ($attempt===0 && strpos($e->getMessage(),'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION')!==false) continue;
      throw $e;
    }
  }
  rumble_plaid_lock('rumble_accounting_write_lock',60);
  try {
    // Network calls can overlap Eric’s manual saves; discard the earlier per-request option cache.
    wp_cache_delete('rumble_accounting_v1','options');
    $data=rumble_accounting_data();$original_data=$data;$before=count($data['bank'] ?? []);
    $data=rumble_plaid_merge($data,$connection,$accounts,$pages);
    $data['plaid_cursors'][$connection['id']]=$cursor;
    if ($data!==$original_data) {
      $data['version']++;
      if (!update_option('rumble_accounting_v1',$data,false)) throw new RuntimeException('Bank activity could not be saved. Check again.');
    }
    $added=count($data['bank'] ?? [])-$before;
  } finally { delete_option('rumble_accounting_write_lock'); }
  $connection['accounts']=array_map(fn($a)=>['name'=>sanitize_text_field($a['name'] ?? 'Account'),'mask'=>sanitize_text_field($a['mask'] ?? '')],$accounts);
  $connection['last_sync']=current_time('mysql');$connection['error']='';$settings['connection']=$connection;rumble_plaid_store($settings);
  return ['message'=>$added.' new transactions. Available bank updates have been checked.','added'=>$added];
}
function rumble_plaid_sync(): array {
  rumble_plaid_lock('rumble_plaid_operation_lock',900);
  try { return rumble_plaid_sync_locked(); }
  catch(Throwable $e) {
    $s=rumble_plaid_settings();if($s['connection']) { $s['connection']['error']=$e->getMessage();rumble_plaid_store($s); }
    throw $e;
  } finally { delete_option('rumble_plaid_operation_lock'); }
}
add_action('rumble_plaid_sync',function(){try {rumble_plaid_sync();}catch(Throwable $e){/* Visible to Eric on Accounting; never log bank data. */}});

function rumble_plaid_action(string $op, array $p): array {
  if ($op==='sync') return rumble_plaid_sync();
  rumble_plaid_lock('rumble_plaid_operation_lock',900);
  try {
    $s=rumble_plaid_settings();$session_key=rumble_plaid_session_key();
    if ($op==='configure') {
      if ($s['connection']) throw new InvalidArgumentException('Disconnect the bank before changing Plaid setup.');
      $env=(string)($p['environment'] ?? 'production');$client=trim((string)($p['client_id'] ?? ''));$secret=trim((string)($p['secret'] ?? ''));
      if (!in_array($env,['production','sandbox'],true) || !preg_match('/^[a-f0-9]{24}$/iD',$client)) throw new InvalidArgumentException('Enter your Plaid client ID and select an environment.');
      if ($secret==='') {
        if ($s['environment']!==$env || $s['client_id']!==$client || !$s['secret']) throw new InvalidArgumentException('Enter the Plaid secret for this environment.');
      } elseif (!preg_match('/^[a-f0-9]{30,128}$/iD',$secret)) throw new InvalidArgumentException('Enter the Plaid secret from your dashboard.');
      $new=['environment'=>$env,'client_id'=>$client,'secret'=>$secret!==''?rumble_plaid_crypt($secret):$s['secret'],'connection'=>null];
      rumble_plaid_api('/institutions/search',['query'=>'Chase','products'=>['transactions'],'country_codes'=>['US']],$new);
      rumble_plaid_store($new);delete_transient($session_key);
      return ['message'=>'Plaid credentials verified. You can now open Connect Chase. Chase access is confirmed during sign-in.'];
    }
    if ($op==='link' || $op==='resume') {
      if (!rumble_plaid_ready($s)) throw new RuntimeException('Complete Plaid setup before connecting Chase.');
      if ($op==='resume') {
        $session=get_transient($session_key);
        if (!$session || $session['fingerprint']!==hash('sha256',$s['secret'])) throw new RuntimeException('The connection session expired. Open Connect Chase again.');
        return ['link_token'=>rumble_plaid_crypt($session['token'],true),'mode'=>$session['mode']];
      }
      $mode=$s['connection']?'update':'new';
      $body=['client_name'=>'Rumble Accounting','user'=>['client_user_id'=>'rumble-'.get_current_user_id()],'country_codes'=>['US'],'language'=>'en','redirect_uri'=>home_url('/rumble/accounting/')];
      if ($mode==='update') $body['access_token']=rumble_plaid_crypt($s['connection']['access_token'],true);
      else { $body['products']=['transactions'];$body['transactions']=['days_requested'=>90]; }
      $result=rumble_plaid_api('/link/token/create',$body);
      if (empty($result['link_token'])) throw new RuntimeException('Plaid did not provide a sign-in session.');
      set_transient($session_key,['token'=>rumble_plaid_crypt($result['link_token']),'mode'=>$mode,'fingerprint'=>hash('sha256',$s['secret'])],30*MINUTE_IN_SECONDS);
      return ['link_token'=>$result['link_token'],'mode'=>$mode];
    }
    if ($op==='complete') {
      $session=get_transient($session_key);
      if (!$session || $session['fingerprint']!==hash('sha256',$s['secret'])) throw new RuntimeException('The connection session expired. Open Connect Chase again.');
      if ($session['mode']==='update') {
        if (!$s['connection']) throw new RuntimeException('The previous bank connection is unavailable.');
        rumble_plaid_api('/item/get',['access_token'=>rumble_plaid_crypt($s['connection']['access_token'],true)]);
        $s['connection']['error']='';rumble_plaid_store($s);
      } else {
        if ($s['connection']) throw new RuntimeException('A bank is already connected. Use Reconnect Chase.');
        $public=(string)($p['public_token'] ?? '');
        if (!preg_match('/^public-(sandbox|production)-[a-zA-Z0-9-]{20,100}$/D',$public)) throw new InvalidArgumentException('Invalid bank authorization. Please connect again.');
        $result=rumble_plaid_api('/item/public_token/exchange',['public_token'=>$public]);
        if (empty($result['access_token']) || empty($result['item_id'])) throw new RuntimeException('The bank authorization was incomplete.');
        try {
          $item=rumble_plaid_api('/item/get',['access_token'=>$result['access_token']])['item'];
          $institution=rumble_plaid_api('/institutions/get_by_id',['institution_id'=>$item['institution_id'],'country_codes'=>['US']])['institution'];
          if ($s['environment']==='production' && stripos($institution['name'],'chase')===false) throw new InvalidArgumentException('Please select Chase in the bank connection window.');
          $s['connection']=['id'=>wp_generate_uuid4(),'item_id'=>$result['item_id'],'access_token'=>rumble_plaid_crypt($result['access_token']),'name'=>sanitize_text_field($institution['name']),'environment'=>$s['environment'],'accounts'=>[],'last_sync'=>'','error'=>''];
          rumble_plaid_store($s);
        } catch(Throwable $e) { try {rumble_plaid_api('/item/remove',['access_token'=>$result['access_token']]);}catch(Throwable $cleanup){} throw $e; }
      }
      delete_transient($session_key);rumble_plaid_schedule();
      return ['message'=>'Chase authorized. Checking for transactions now.'];
    }
    if ($op==='disconnect') {
      if ($s['connection']) {
        try { rumble_plaid_api('/item/remove',['access_token'=>rumble_plaid_crypt($s['connection']['access_token'],true)]); }
        catch (Throwable $e) { if (strpos($e->getMessage(),'INVALID_ACCESS_TOKEN')===false && strpos($e->getMessage(),'ITEM_NOT_FOUND')===false) throw $e; }
      }
      $s['connection']=null;rumble_plaid_store($s);delete_transient($session_key);wp_clear_scheduled_hook('rumble_plaid_sync');
      return ['message'=>'Disconnected. Imported transactions and accounting entries have been retained.'];
    }
    throw new InvalidArgumentException('Unknown bank operation.');
  } finally { delete_option('rumble_plaid_operation_lock'); }
}
add_action('wp_ajax_rumble_accounting_plaid',function(){
  if (!rumble_accounting_can_access()) wp_send_json_error(['message'=>'Accounting is available to Eric only.'],403);
  check_ajax_referer('rumble_accounting_plaid','nonce');
  try { $p=wp_unslash($_POST);$result=rumble_plaid_action((string)($p['operation'] ?? ''),$p); }
  catch(Throwable $e) { wp_send_json_error(['message'=>$e->getMessage()],400); }
  wp_send_json_success($result);
});
add_action('template_redirect',function(){
  if (trim((string)wp_parse_url($_SERVER['REQUEST_URI'] ?? '',PHP_URL_PATH),'/')==='rumble/accounting') {
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
    nocache_headers();
  }
},0);
add_action('wp_enqueue_scripts',function(){
  $path=trim((string)wp_parse_url($_SERVER['REQUEST_URI'] ?? '',PHP_URL_PATH),'/');
  if ($path!=='rumble/accounting' || !rumble_accounting_can_access()) return;
  rumble_enqueue_busy_assets();
  wp_enqueue_script('rumble-accounting-plaid',RUMBLE_URL.'assets/accounting-plaid.js',['rumble-busy'],filemtime(RUMBLE_PATH.'assets/accounting-plaid.js'),true);
  wp_localize_script('rumble-accounting-plaid','RumblePlaid',['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('rumble_accounting_plaid'),'returnUrl'=>home_url('/rumble/accounting/')]);
});
function rumble_plaid_render(): void {
  $s=rumble_plaid_settings();$ready=rumble_plaid_ready($s);$c=$s['connection']; ?>
  <div class="rumble-plaid" data-plaid>
    <h3>Automatic Chase connection</h3>
    <?php if (!$ready): ?><p>Automatic syncing requires Plaid setup below. You can import Chase CSV files above right now without Plaid.</p><?php endif; ?>
    <p>Use your usual Chase login in Chase’s secure window, select your business account, and authorize transaction access. Rumble never receives your Chase password. Chase determines which accounts your login can share.</p>
    <?php if ($s['environment']==='sandbox'): ?><p><strong>Sandbox mode · test data only. Do not enter real Chase credentials.</strong></p><?php endif; ?>
    <p><strong><?php echo esc_html($c?'Connected: '.$c['name']:($ready?'Ready to connect · '.$s['environment']:'One-time Plaid setup needed')); ?></strong></p>
    <?php if ($c): ?>
      <?php foreach($c['accounts'] as $a): ?><p><?php echo esc_html($a['name'].($a['mask']?' · ending '.$a['mask']:'')); ?></p><?php endforeach; ?>
      <p><?php echo esc_html($c['last_sync']?'Last checked: '.$c['last_sync']:'Waiting for the first transaction check.'); ?> · Automatic checks run hourly when the site receives traffic. New bank activity may take time to arrive.</p>
      <?php if ($c['error']): ?><p role="alert"><?php echo esc_html($c['error']); ?></p><?php endif; ?>
    <?php else: ?><p>Once connected, new transactions arrive in the review queue below. You approve how they affect your books.</p><?php endif; ?>
    <div class="rumble-plaid-actions">
      <button type="button" class="rumble-panel-action" data-plaid-op="link" <?php disabled(!$ready); ?>><?php echo $c?'Reconnect Chase':($s['environment']==='sandbox'?'Connect test bank':'Connect Chase'); ?></button>
      <?php if ($c): ?><button type="button" class="rumble-panel-action" data-plaid-op="sync">Check for transactions</button><details><summary>Disconnect bank</summary><p>Stops automatic checks and revokes this Plaid connection. Imported transactions and accounting entries stay in Rumble.</p><button type="button" class="rumble-panel-action" data-plaid-op="disconnect">Disconnect Chase</button></details><?php endif; ?>
    </div>
    <p data-plaid-status role="status" aria-live="polite"></p>
    <?php if (!$c): ?><details <?php echo !$ready?'open':''; ?>><summary>Plaid setup</summary>
      <p>Create a <a href="https://dashboard.plaid.com/signup" target="_blank" rel="noopener">Plaid account</a> and enable Transactions and Chase OAuth access. A <a href="https://support.plaid.com/hc/en-us/articles/39994173227159-What-is-the-Plaid-Trial-plan" target="_blank" rel="noopener">Plaid trial</a> currently includes Chase; availability and pricing depend on your plan. Trial/live credentials use Production. Sandbox is only for testing.</p>
      <p>In Plaid’s API settings, register this exact redirect URL: <code><?php echo esc_html(home_url('/rumble/accounting/')); ?></code></p>
      <form class="rumble-accounting-form" data-plaid-setup autocomplete="off">
        <label>Environment<select name="environment" class="rumble-filter-input"><option value="production" <?php selected($s['environment'],'production'); ?>>Production · real Chase account / trial</option><option value="sandbox" <?php selected($s['environment'],'sandbox'); ?>>Sandbox · test data</option></select></label>
        <label>Plaid client ID<input class="rumble-filter-input" name="client_id" type="password" autocomplete="off" required value="<?php echo esc_attr($s['client_id']); ?>"></label>
        <label>Plaid secret<?php echo $ready?' (leave blank to keep saved secret)':''; ?><input class="rumble-filter-input" name="secret" type="password" autocomplete="new-password" <?php echo !$ready?'required':''; ?>></label>
        <button type="submit" class="rumble-panel-action">Verify and save Plaid setup</button>
      </form><p>Only Eric can use this setup. The Plaid secret and bank access token are encrypted on the server. Enter Plaid API credentials here; your Chase credentials belong only in Chase’s sign-in window.</p>
    </details><?php endif; ?>
  </div>
<?php }
