<?php
// Isolated service/gate regression tests: no WordPress bootstrap, database, orders, or mail.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__); define('DAY_IN_SECONDS', 86400);
$actions = []; $enabled = false; $admin = false; $access = true;
function add_action($name, $callback, ...$rest) { $GLOBALS['actions'][$name] = $callback; }
function rumble_admin_setting($key, $fallback) { return $GLOBALS['enabled']; }
function current_user_can($cap) { return $GLOBALS['admin']; }
function rumble_current_user_can_access() { return $GLOBALS['access']; }
function check_ajax_referer($action, $key) { if (($_POST[$key] ?? '') !== 'valid') throw new RuntimeException('nonce'); }
function wp_send_json_error($data, $status) { throw new RuntimeException('denied:'.$status); }
function wp_send_json_success($data) { throw new RuntimeException('success'); }
class WP_Error { function __construct(public $code, public $message) {} function get_error_message() { return $this->message; } }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_unslash($v) { return $v; }
function sanitize_text_field($v) { return trim(strip_tags((string)$v)); }
function sanitize_hex_color($v) { return preg_match('/^#[0-9a-f]{6}$/i', $v) ? $v : null; }
function wp_upload_dir() { return ['basedir' => $GLOBALS['temp'], 'baseurl' => 'https://example.test/uploads']; }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0700, true); }
require __DIR__.'/../includes/ravage.php';
require __DIR__.'/../includes/ravage/service.php';
$checks = 0;
function check($condition, $message) { $GLOBALS['checks']++; if (!$condition) throw new RuntimeException($message); }
foreach (['library','asset','upload','save','project'] as $action) {
  foreach ([[false,true,'valid','denied:403'],[true,false,'valid','denied:403'],[true,true,'bad','nonce']] as [$enabled,$admin,$nonce,$expected]) {
    $_POST = ['nonce'=>$nonce];
    try { $actions['wp_ajax_rumble_ravage_'.$action](); throw new RuntimeException('not rejected'); }
    catch (RuntimeException $e) { check($e->getMessage() === $expected, $action.' must reject disabled, unauthorized, and invalid nonce requests'); }
  }
}
$enabled = true; $admin = true; $access = false;
check(!rumble_ravage_allowed(), 'Rumble access also required');
$temp = sys_get_temp_dir().'/rumble-ravage-test-'.bin2hex(random_bytes(8));
wp_mkdir_p($temp.'/rumble-ravage');
$id = str_repeat('a', 64);
file_put_contents($temp.'/rumble-ravage/asset-'.$id.'.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
$project = ['template'=>['id'=>$id,'url'=>'https://evil.test/a','name'=>'Test'], 'layers'=>[['type'=>'name','text'=>'<b>NAME</b>','font'=>'malicious','color'=>'javascript:x','rect'=>['x'=>2,'y'=>-5,'w'=>.3,'h'=>.1]]]];
$clean = rumble_ravage_clean_project($project);
check(!is_wp_error($clean), 'Valid project accepted');
check($clean['template']['url'] === 'https://example.test/uploads/rumble-ravage/asset-'.$id.'.png', 'Asset URL derived by server');
check($clean['layers'][0]['rect'] === ['x'=>.7,'y'=>0,'w'=>.3,'h'=>.1], 'Placement constrained to image');
check($clean['layers'][0]['text'] === 'NAME', 'Text sanitized');
check($clean['layers'][0]['font'] === 'Arial Black' && $clean['layers'][0]['color'] === '#ffffff', 'Style allowlist');
$bad = $project; $bad['layers'][0]['rect']['w'] = 'NaN'; check(is_wp_error(rumble_ravage_clean_project($bad)), 'Invalid geometry rejected');
$bad = $project; $bad['template']['id'] = '../../wp-config'; check(is_wp_error(rumble_ravage_clean_project($bad)), 'Path traversal rejected');
$bad = $project; $bad['layers'] = array_fill(0, 21, $project['layers'][0]); check(is_wp_error(rumble_ravage_clean_project($bad)), 'Layer bound enforced');
check(is_wp_error(rumble_ravage_store_image('<?php phpinfo();')), 'Non-image rejected');
$_POST = ['project'=>json_encode($project),'png'=>'data:image/png;base64,bad']; check(is_wp_error(rumble_ravage_save()), 'Invalid preview rejected before any insert');
$_POST = ['token'=>'../../test']; check(is_wp_error(rumble_ravage_project()), 'Project token validated');
unlink($temp.'/rumble-ravage/asset-'.$id.'.png'); rmdir($temp.'/rumble-ravage'); rmdir($temp);
echo "Passed $checks Ravage permission and validation checks; no live data used.\n";
