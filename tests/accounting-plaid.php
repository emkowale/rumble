<?php
require __DIR__.'/accounting-bank.php';
function wp_salt($scheme){return 'test-only-key';}
function get_option($key,$default=false){return $GLOBALS['options'][$key] ?? $default;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;return true;}
function add_option($key,$value,...$args){if(isset($GLOBALS['options'][$key]))return false;$GLOBALS['options'][$key]=$value;return true;}
function delete_option($key){unset($GLOBALS['options'][$key]);return true;}
function wp_cache_delete($key,$group){$GLOBALS['cache_deleted'][]=$key;return true;}
function wp_json_encode($v){return json_encode($v);}
function wp_remote_retrieve_body($r){return $r['body'];}
function wp_remote_retrieve_response_code($r){return $r['code'];}
function is_wp_error($r){return false;}
function wp_get_session_token(){return 'test-session';}
function home_url($p){return 'https://example.test'.$p;}
function set_transient($key,$v,$ttl){$GLOBALS['transients'][$key]=$v;}
function get_transient($key){return $GLOBALS['transients'][$key] ?? false;}
function delete_transient($key){unset($GLOBALS['transients'][$key]);}
function wp_next_scheduled($hook){return !empty($GLOBALS['scheduled']);}
function wp_schedule_event(...$args){$GLOBALS['scheduled']=true;}
function wp_clear_scheduled_hook($hook){$GLOBALS['scheduled']=false;}
define('MINUTE_IN_SECONDS',60);
function wp_remote_post($url,$args){
  $path=parse_url($url,PHP_URL_PATH);$body=json_decode($args['body'],true);$GLOBALS['calls'][]=['path'=>$path,'body'=>$body];
  check($args['redirection']===0);check($args['headers']['Plaid-Version']==='2020-09-14');
  if (!empty($GLOBALS['hook'])) { $hook=$GLOBALS['hook'];$GLOBALS['hook']=null;$hook($path); }
  $queue=&$GLOBALS['responses'][$path];
  if (!$queue) throw new RuntimeException('Unexpected API call: '.$path);
  $r=array_shift($queue);return ['code'=>$r['code'] ?? 200,'body'=>json_encode($r['body'] ?? $r)];
}
function response($path,$body,$code=200){$GLOBALS['responses'][$path][]=['code'=>$code,'body'=>$body];}
function fails($fn,$text){try{$fn();}catch(Throwable $e){check(strpos($e->getMessage(),$text)!==false);return;}check(false);}
$GLOBALS['login']='eric';$GLOBALS['options']=[];
$encrypted=rumble_plaid_crypt('private-test-value');check($encrypted!=='private-test-value');check(rumble_plaid_crypt($encrypted,true)==='private-test-value');
fails(fn()=>rumble_plaid_crypt(substr($encrypted,0,-5).'AAAAA',true),'unlocked');
fails(fn()=>rumble_plaid_api('/transfer/create'),'Unsupported');
fails(fn()=>rumble_plaid_api('/item/get'),'Complete Plaid setup');
$client=str_repeat('a',24);$secret=str_repeat('b',30);
response('/institutions/search',['institutions'=>[['name'=>'Chase']]]);
rumble_plaid_action('configure',['environment'=>'sandbox','client_id'=>$client,'secret'=>$secret]);
check(rumble_plaid_settings()['secret']!==$secret);check(rumble_plaid_ready(rumble_plaid_settings()));
response('/link/token/create',['link_token'=>'link-sandbox-test']);
$link=rumble_plaid_action('link',[]);check($link['link_token']==='link-sandbox-test');
check(rumble_plaid_action('resume',[])['link_token']===$link['link_token']);
$last=end($GLOBALS['calls']);check($last['body']['products']===['transactions']);check($last['body']['redirect_uri']==='https://example.test/rumble/accounting/');
response('/item/public_token/exchange',['access_token'=>'access-sandbox-private','item_id'=>'item-1']);
response('/item/get',['item'=>['institution_id'=>'ins-1']]);
response('/institutions/get_by_id',['institution'=>['name'=>'Chase']]);
rumble_plaid_action('complete',['public_token'=>'public-sandbox-'.str_repeat('a',36)]);
$s=rumble_plaid_settings();check($s['connection']['access_token']!=='access-sandbox-private');check($GLOBALS['scheduled']);
fails(fn()=>rumble_plaid_action('complete',[]),'expired');
fails(fn()=>rumble_plaid_action('configure',[]),'Disconnect');
$c=$s['connection'];$accounts=[['account_id'=>'acct-1','name'=>'Checking','mask'=>'1234']];
$t=['transaction_id'=>'tx1','account_id'=>'acct-1','date'=>'2026-10-25','amount'=>2200.00,'name'=>'Carl payment','pending'=>false,'iso_currency_code'=>'USD'];
$pending=array_merge($t,['transaction_id'=>'pending1','pending'=>true,'amount'=>10]);
$initial=rumble_accounting_seed();$GLOBALS['options']['rumble_accounting_v1']=$initial;
response('/accounts/get',['accounts'=>$accounts]);
response('/transactions/sync',['added'=>[$t,$pending],'modified'=>[],'removed'=>[],'next_cursor'=>'cursor1','has_more'=>true]);
response('/transactions/sync',['added'=>[],'modified'=>[],'removed'=>[],'next_cursor'=>'cursor2','has_more'=>false]);
$result=rumble_plaid_action('sync',[]);check($result['added']===2);
$state=rumble_accounting_data();check($state['plaid_cursors'][$c['id']]==='cursor2');check($state['entries']===$initial['entries']);
$key=hash('sha256','plaid|sandbox|item-1|tx1');check($state['bank'][$key]['amount']===-220000);check(in_array('rumble_accounting_v1',$GLOBALS['cache_deleted']));
// Polling the same provider ID updates the same row, not another payment.
response('/accounts/get',['accounts'=>$accounts]);response('/transactions/sync',['added'=>[$t],'modified'=>[],'removed'=>[],'next_cursor'=>'cursor3','has_more'=>false]);
check(rumble_plaid_action('sync',[])['added']===0);check(count(rumble_accounting_data()['bank'])===2);
// A concurrent manual save must survive syncing.
$GLOBALS['hook']=function(){ $d=rumble_accounting_data();$d['manual_note']='preserve this';$GLOBALS['options']['rumble_accounting_v1']=$d; };
response('/accounts/get',['accounts'=>$accounts]);response('/transactions/sync',['added'=>[],'modified'=>[],'removed'=>[],'next_cursor'=>'cursor4','has_more'=>false]);
rumble_plaid_action('sync',[]);check(rumble_accounting_data()['manual_note']==='preserve this');
// Bank changes flag linked transactions; never silently alter the ledger.
$state=rumble_accounting_data();$state=rumble_accounting_apply($state,['version'=>$state['version'],'operation'=>'bank_match','id'=>$key,'entry_id'=>'import-10']);
$changed=array_merge($t,['amount'=>2000]);$state=rumble_plaid_merge($state,$c,$accounts,[['added'=>[],'modified'=>[$changed],'removed'=>[]]]);
check($state['bank'][$key]['bank_review']);check($state['entries']['import-10']['amount']===100000);
fails(fn()=>rumble_accounting_apply($state,['version'=>$state['version'],'operation'=>'bank_record','id'=>$key,'account'=>'business','amount'=>'1']),'correction');
$removed=rumble_plaid_merge($state,$c,$accounts,[['added'=>[],'modified'=>[],'removed'=>[['transaction_id'=>'tx1']]]]);check($removed['bank'][$key]['removed']);check($removed['bank'][$key]['bank_review']);
$gone=rumble_plaid_merge($state,$c,[],[]);check($gone['bank'][$key]['removed']);
fails(fn()=>rumble_plaid_merge($state,$c,$accounts,[['added'=>[array_merge($t,['iso_currency_code'=>'EUR'])],'modified'=>[],'removed'=>[]]]),'Only USD');
$pkey=hash('sha256','plaid|sandbox|item-1|pending1');fails(fn()=>rumble_accounting_apply($state,['version'=>$state['version'],'operation'=>'bank_record','id'=>$pkey,'account'=>'business','amount'=>'1']),'posted');
// Pagination failure must not advance the cursor or write a partial batch.
$before=rumble_accounting_data();response('/accounts/get',['accounts'=>$accounts]);
response('/transactions/sync',['added'=>[],'modified'=>[],'removed'=>[],'next_cursor'=>'not-committed','has_more'=>true]);
response('/transactions/sync',['error_code'=>'INVALID_ACCESS_TOKEN','error_message'=>'private-secret-never-echo'],400);
fails(fn()=>rumble_plaid_action('sync',[]),'INVALID_ACCESS_TOKEN');check(rumble_accounting_data()===$before);
// Mutation retries restart from the original cursor, then commit all pages together.
response('/accounts/get',['accounts'=>$accounts]);response('/transactions/sync',['error_code'=>'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION'],400);
response('/transactions/sync',['added'=>[],'modified'=>[],'removed'=>[],'next_cursor'=>'cursor5','has_more'=>false]);
rumble_plaid_action('sync',[]);check(rumble_accounting_data()['plaid_cursors'][$c['id']]==='cursor5');
response('/link/token/create',['link_token'=>'link-sandbox-update']);rumble_plaid_action('link',[]);$last=end($GLOBALS['calls']);check(!isset($last['body']['products']));check($last['body']['access_token']==='access-sandbox-private');
response('/item/get',['item'=>['institution_id'=>'ins-1']]);rumble_plaid_action('complete',[]);check(rumble_plaid_settings()['connection']['id']===$c['id']);
response('/item/remove',['removed'=>true]);rumble_plaid_action('disconnect',[]);check(!rumble_plaid_settings()['connection']);check(!$GLOBALS['scheduled']);check(rumble_accounting_data()['bank']);
check(!isset($GLOBALS['options']['rumble_plaid_operation_lock']));check(!isset($GLOBALS['options']['rumble_accounting_write_lock']));
echo "Accounting / bank / Plaid: $n checks passed.\n";
