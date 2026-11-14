<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH',__DIR__);
function add_action(...$args){}
function sanitize_key($s){return preg_replace('/[^a-z0-9_-]/','',strtolower($s));}
function sanitize_text_field($s){return strip_tags($s);}
function sanitize_textarea_field($s){return strip_tags($s);}
function wp_generate_uuid4(){static $i=0;return 'test-'.++$i;}
function current_time($f){return $f==='Y-m-d'?'2026-10-26':'2026-10-26 12:00:00';}
function get_current_user_id(){return 2;}
function rumble_current_user_can_access(){return true;}
function wp_get_current_user(){return new class {public $user_login;function __construct(){$this->user_login=$GLOBALS['login']??'eric';}function exists(){return true;}};}
require __DIR__.'/../includes/accounting.php';
$n=0;
function check($ok){global $n;$n++;if(!$ok)throw new RuntimeException("Check $n failed");}
function rejects($fn){try{$fn();}catch(InvalidArgumentException $e){check(true);return;}check(false);}
$d=rumble_accounting_seed();
check(count($d['accounts'])===22);
check(rumble_accounting_balance($d,'business','2026-10-26')===9400000);
check(rumble_accounting_balance($d,'business','2026-11-30')===9400000);
check(rumble_accounting_balance($d,'dtg','2026-10-26')===1900000);
$sum=0;foreach($d['accounts'] as $id=>$a)if($a['type']==='receivable')$sum+=$a['opening'];check($sum===1459792);
check(rumble_accounting_balance($d,'carl-10','2026-10-26')===null);
check(rumble_accounting_cents('0.01')===1);check(rumble_accounting_cents('12.3')===1230);check(rumble_accounting_cents('',true)===null);
foreach(['-1','1e4','0.001','NaN','1,000',''] as $bad)rejects(fn()=>rumble_accounting_cents($bad));
$p=['version'=>1,'operation'=>'entry','account'=>'dtg','kind'=>'payment','amount'=>'298','date'=>'2026-10-26','notes'=>'Test'];
$next=rumble_accounting_apply($d,$p);check(rumble_accounting_balance($next,'dtg','2026-10-26')===1870200);
rejects(fn()=>rumble_accounting_apply($next,$p));
foreach([['date'=>'2026-11-01'],['date'=>'2026-02-30'],['amount'=>'19001'],['amount'=>'0'],['account'=>'carl-10'],['account'=>'missing'],['account'=>'expense-0','kind'=>'charge']] as $bad)rejects(fn()=>rumble_accounting_apply($d,array_merge($p,$bad)));
$id=array_key_last($next['entries']);$void=rumble_accounting_apply($next,['version'=>2,'operation'=>'void','id'=>$id,'reason'=>'Test correction']);
check(rumble_accounting_balance($void,'dtg','2026-10-26')===1900000);check($void['entries'][$id]['void_reason']==='Test correction');
rejects(fn()=>rumble_accounting_apply($void,['version'=>3,'operation'=>'void','id'=>$id,'reason'=>'again']));
check(rumble_accounting_can_access());$GLOBALS['login']='juan';check(!rumble_accounting_can_access());$GLOBALS['login']='admin';check(!rumble_accounting_can_access());
echo "Accounting: $n checks passed.\n";
