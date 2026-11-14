<?php
if (!defined('ABSPATH')) exit;

// Brand the shared WordPress login, including password recovery and reset forms.
add_action('login_enqueue_scripts', function(){
  wp_dequeue_style('starscream-login');
  wp_enqueue_style('rumble-login', RUMBLE_URL.'assets/login.css', ['login'], filemtime(RUMBLE_PATH.'assets/login.css'));
  $logo = wp_json_encode(esc_url_raw(rumble_logo_url()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
  wp_add_inline_style('rumble-login', 'body.login #login h1 a{background-image:url('.$logo.');}');
}, 100);

add_filter('login_headerurl', function(){ return home_url('/rumble/'); }, 100);
add_filter('login_headertext', function(){ return 'The Bear Traxs — Rumble'; }, 100);
