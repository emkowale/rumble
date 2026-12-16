<?php
if (!defined('ABSPATH')) exit;

// Shared by the kiosk, admin, purchasing and standalone customer pages.
function rumble_enqueue_busy_assets(){
  wp_enqueue_style('rumble-busy', RUMBLE_URL.'assets/busy.css', [], filemtime(RUMBLE_PATH.'assets/busy.css'));
  wp_enqueue_script('rumble-busy', RUMBLE_URL.'assets/busy.js', [], filemtime(RUMBLE_PATH.'assets/busy.js'), true);
}

function rumble_print_busy_assets(){
  rumble_enqueue_busy_assets();
  wp_print_styles(['rumble-busy']);
  wp_print_scripts(['rumble-busy']);
}

add_action('admin_enqueue_scripts', function($hook){
  if ($hook !== 'toplevel_page_rumble') return;
  rumble_enqueue_busy_assets();
  $ver = file_exists(RUMBLE_PATH.'assets/admin.css') ? filemtime(RUMBLE_PATH.'assets/admin.css') : '0.1.1';
  wp_enqueue_style('rumble-admin', RUMBLE_URL.'assets/admin.css', [], $ver);
  wp_enqueue_script('rumble-admin', RUMBLE_URL.'assets/admin.js', ['jquery', 'rumble-busy'], filemtime(RUMBLE_PATH.'assets/admin.js'), true);
  wp_enqueue_style('rumble-pricing', RUMBLE_URL.'assets/pricing.css', [], filemtime(RUMBLE_PATH.'assets/pricing.css'));
  wp_enqueue_script('rumble-pricing', RUMBLE_URL.'assets/pricing.js', ['rumble-admin'], filemtime(RUMBLE_PATH.'assets/pricing.js'), true);
  if (function_exists('bumblebee_enqueue_create_assets')) {
    $bb_ver = file_exists(RUMBLE_PATH.'assets/bridge-bb.js') ? filemtime(RUMBLE_PATH.'assets/bridge-bb.js') : $ver;
    wp_enqueue_script('rumble-bb-bridge', RUMBLE_URL.'assets/bridge-bb.js', ['jquery', 'rumble-busy'], $bb_ver, true);
  }
  wp_localize_script('rumble-admin', 'rumbleData', [
    'ajax' => admin_url('admin-ajax.php'),
    'nonce' => wp_create_nonce('rumble'),
    'bumblebee' => function_exists('bumblebee_enqueue_create_assets'),
  ]);
});

add_action('wp_enqueue_scripts', function(){
  if (rumble_is_kiosk_page()){
    rumble_enqueue_busy_assets();
    $ver = file_exists(RUMBLE_PATH.'assets/front.css') ? filemtime(RUMBLE_PATH.'assets/front.css') : '0.1.1';
    $ver_js = file_exists(RUMBLE_PATH.'assets/front.js') ? filemtime(RUMBLE_PATH.'assets/front.js') : $ver;
    wp_enqueue_style('rumble-front', RUMBLE_URL.'assets/front.css', [], $ver);
    wp_enqueue_script('rumble-front', RUMBLE_URL.'assets/front.js', ['rumble-busy'], $ver_js, true);
    wp_enqueue_style('rumble-pricing', RUMBLE_URL.'assets/pricing.css', ['rumble-front'], filemtime(RUMBLE_PATH.'assets/pricing.css'));
    wp_enqueue_script('rumble-pricing', RUMBLE_URL.'assets/pricing.js', ['rumble-front'], filemtime(RUMBLE_PATH.'assets/pricing.js'), true);
    wp_localize_script('rumble-front', 'rumbleData', [
      'ajax' => admin_url('admin-ajax.php'),
      'nonce' => wp_create_nonce('rumble'),
      'taxRate' => rumble_wc_base_tax_rate(),
      'storeAddress' => rumble_store_address_lines(),
      'largeSizeMarkups' => function_exists('bumblebee_soundwave_large_size_markups') ? bumblebee_soundwave_large_size_markups() : new stdClass(),
    ]);
  }
  if (rumble_is_accept_page()){
    $ver = file_exists(RUMBLE_PATH.'assets/front.css') ? filemtime(RUMBLE_PATH.'assets/front.css') : '0.1.1';
    wp_enqueue_style('rumble-front', RUMBLE_URL.'assets/front.css', [], $ver);
  }
});

// The kiosk supplies its own controls; do not load the storefront button skin.
add_action('wp_print_styles', function(){
  if (rumble_is_kiosk_page()) wp_dequeue_style('bear-traxs-buttons');
}, 1);
