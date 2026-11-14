<?php
if (!defined('ABSPATH')) exit;

define('RUMBLE_PURCHASING_DIR', RUMBLE_PATH . 'includes/purchasing/');
define('RUMBLE_PURCHASING_URL', RUMBLE_URL . 'assets/purchasing/');
define('RUMBLE_PURCHASING_VERSION', RUMBLE_VERSION . '.purchasing');

function rumble_purchasing_current_user_is_eric(): bool {
  return function_exists('rumble_current_user_has_setting')
    ? rumble_current_user_has_setting('purchasing_users', ['eric'])
    : false;
}

function rumble_purchasing_load_legacy(): void {
  $files = [
    'class-eject-cpt.php' => 'Eject_CPT',
    'class-eject-service.php' => 'Eject_Service',
    'class-eject-admin.php' => 'Eject_Admin',
    'class-eject-ajax.php' => 'Eject_Ajax',
  ];

  foreach ($files as $file => $class) {
    if (!class_exists($class)) {
      require_once RUMBLE_PURCHASING_DIR . $file;
    }
  }
}

function rumble_purchasing_register_post_type(): void {
  rumble_purchasing_load_legacy();
  if (class_exists('Eject_CPT')) {
    Eject_CPT::register();
  }
}

function rumble_purchasing_register_ajax(): void {
  rumble_purchasing_load_legacy();
  if (class_exists('Eject_Ajax')) {
    Eject_Ajax::register();
  }
}

function rumble_purchasing_hide_traxs_menu(): void {
  remove_menu_page('eject');
}

require_once __DIR__.'/purchasing/vendor-ordering.php';

function rumble_purchasing_render_content(): void {
  rumble_vendor_render_page();
}

function rumble_purchasing_is_frontend_page(): bool {
  $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
  return $path === 'rumble/purchasing' || ((bool) get_query_var('rumble') && get_query_var('rumble_screen') === 'purchasing');
}

function rumble_purchasing_enqueue_frontend_assets(): void {
  if (!rumble_is_kiosk_page() || !rumble_current_user_can_access()) return;
  rumble_enqueue_busy_assets();
  wp_enqueue_style('rumble-vendor-ordering', RUMBLE_PURCHASING_URL.'vendor-ordering.css', ['rumble-front'], filemtime(RUMBLE_PURCHASING_DIR.'../../assets/purchasing/vendor-ordering.css'));
  wp_enqueue_script('rumble-vendor-ordering', RUMBLE_PURCHASING_URL.'vendor-ordering.js', ['rumble-front', 'rumble-busy'], filemtime(RUMBLE_PURCHASING_DIR.'../../assets/purchasing/vendor-ordering.js'), true);
}

add_action('init', 'rumble_purchasing_register_post_type');
add_action('init', 'rumble_purchasing_register_ajax');
add_action('admin_menu', 'rumble_purchasing_hide_traxs_menu', 999);
add_action('wp_enqueue_scripts', 'rumble_purchasing_enqueue_frontend_assets');
