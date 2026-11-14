<?php
if (!defined('ABSPATH')) exit;

// Optional, administrator-only. No order/status/payment hooks or migrations.
function rumble_ravage_enabled(): bool {
  return function_exists('rumble_admin_setting') && (bool) rumble_admin_setting('ravage_enabled', false);
}
function rumble_ravage_allowed(): bool {
  return rumble_ravage_enabled() && current_user_can('manage_options') && rumble_current_user_can_access();
}
add_action('wp_enqueue_scripts', function () {
  if (!rumble_is_kiosk_page() || !rumble_ravage_allowed()) return;
  rumble_enqueue_busy_assets();
  foreach (['engine', 'editor'] as $file) {
    wp_enqueue_script('rumble-ravage-'.$file, RUMBLE_URL.'assets/ravage/'.$file.'.js', $file === 'engine' ? ['rumble-busy', 'rumble-front'] : ['rumble-ravage-engine'], filemtime(RUMBLE_PATH.'assets/ravage/'.$file.'.js'), true);
  }
  wp_enqueue_style('rumble-ravage', RUMBLE_URL.'assets/ravage/editor.css', [], filemtime(RUMBLE_PATH.'assets/ravage/editor.css'));
  wp_localize_script('rumble-ravage-editor', 'rumbleRavage', [
    'ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('rumble_ravage'),
    'root' => '11H5_au9fKrnZIUKYm_BNCCUbOcGL_M7R',
    'maxUploadBytes' => min(20 * 1024 * 1024, wp_max_upload_size()),
    'maxPostBytes' => wp_convert_hr_to_bytes(ini_get('post_max_size')),
  ]);
}, 20);
add_action('init', function () {
  // Registered even when disabled so saved projects stay recognizable; no UI or rewrites.
  register_post_type('rumble_ravage', ['public' => false, 'show_ui' => false, 'rewrite' => false, 'query_var' => false, 'supports' => []]);
});
foreach (['library', 'asset', 'upload', 'save', 'project'] as $action) {
  add_action('wp_ajax_rumble_ravage_'.$action, function () use ($action) {
    if (!rumble_ravage_allowed()) wp_send_json_error(['message' => 'Ravage is disabled or you do not have access.'], 403);
    check_ajax_referer('rumble_ravage', 'nonce');
    require_once __DIR__.'/ravage/service.php';
    $result = call_user_func('rumble_ravage_'.$action);
    if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message()], 400);
    wp_send_json_success($result);
  });
}
