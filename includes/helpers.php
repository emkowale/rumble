<?php
if (!defined('ABSPATH')) exit;

/** Render mobile contact actions while preserving the displayed customer number. */
function rumble_customer_phone_html($phone): string {
  $phone = trim((string) $phone);
  if ($phone === '') return '-';

  $parts = preg_split('/\s*(?:ext\.?|extension|x|#)\s*(\d+)\s*$/i', $phone, 2, PREG_SPLIT_DELIM_CAPTURE);
  $number = preg_replace('/[^0-9]/', '', $parts[0]);
  if ($number === '') return esc_html($phone);
  if (strpos(ltrim($parts[0]), '+') === 0) $number = '+'.$number;
  $call_number = $number . (!empty($parts[1]) ? ';ext='.$parts[1] : '');

  return '<span class="rumble-customer-phone-desktop">'.esc_html($phone).'</span>'
    . '<span class="rumble-customer-phone-mobile"><span>'.esc_html($phone).'</span>'
    . '<span class="rumble-customer-phone-actions"><a href="'.esc_url('tel:'.$call_number, ['tel']).'">Call</a>'
    . '<button type="button" data-rumble-customer-text="'.esc_attr($number).'">Text</button></span></span>';
}

function rumble_order_note_actor_label(array $comment_data): string {
  $user_id = absint($comment_data['user_id'] ?? 0);
  if ($user_id) {
    $user = get_user_by('id', $user_id);
    if ($user instanceof WP_User) return $user->display_name ?: $user->user_login;
  }

  $current_user_id = get_current_user_id();
  if ($current_user_id) {
    $user = get_user_by('id', $current_user_id);
    if ($user instanceof WP_User) return $user->display_name ?: $user->user_login;
  }

  $author = trim(wp_strip_all_tags((string) ($comment_data['comment_author'] ?? '')));
  if ($author !== '' && !in_array(strtolower($author), ['woocommerce', 'rumble'], true)) return $author;

  return 'Rumble automation';
}

add_filter('wp_insert_comment_data', function (array $comment_data): array {
  if (($comment_data['comment_type'] ?? '') !== 'order_note') return $comment_data;

  $content = rtrim((string) ($comment_data['comment_content'] ?? ''));
  if ($content === '' || stripos($content, 'Action by:') !== false) return $comment_data;

  $comment_data['comment_content'] = $content."\n\nAction by: ".rumble_order_note_actor_label($comment_data);
  return $comment_data;
}, 20);

function rumble_clean($text){
  return trim(wp_strip_all_tags((string)$text));
}

function rumble_parse_pairs($text){
  $pairs = [];
  foreach (explode(',', (string)$text) as $chunk){
    if(strpos($chunk, ':')===false) continue;
    [$k,$v] = array_map('trim', explode(':', $chunk, 2));
    if($k==='') continue;
    $pairs[$k] = is_numeric($v) ? (int)$v : $v;
  }
  return $pairs;
}

function rumble_is_accept_page(){
  return isset($_GET['rumble_accept']) || isset($_GET['rumble_accept_order_quote']) || isset($_GET['rumble_art_approval']);
}

function rumble_is_kiosk_page(){
  if ((bool) get_query_var('rumble')) return true;
  $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
  return in_array($path, ['rumble', 'rumble/repeats', 'rumble/new-order', 'rumble/job-details', 'rumble/order-details', 'rumble/status-details', 'rumble/work-orders', 'rumble/invoice', 'rumble/invoice-reporting', 'rumble/reporting', 'rumble/purchasing', 'rumble/logs', 'rumble/text-opt-ins', 'rumble/accounting'], true);
}

function rumble_current_user_first_name(){
  $user = wp_get_current_user();
  if (!$user || !$user->exists()) return '';
  $first_name = rumble_clean(get_user_meta($user->ID, 'first_name', true));
  return $first_name ?: rumble_clean($user->display_name ?: $user->user_login);
}

function rumble_employee_options(){
  static $options = null;
  if (is_array($options)) return $options;

  $users_by_id = [];
  foreach (get_users([
    'orderby' => 'display_name',
    'order' => 'ASC',
    'fields' => ['ID', 'display_name', 'user_login'],
    'capability' => 'rumble_access',
  ]) as $user) {
    $users_by_id[$user->ID] = $user;
  }
  foreach (get_users([
    'orderby' => 'display_name',
    'order' => 'ASC',
    'fields' => ['ID', 'display_name', 'user_login'],
    'meta_key' => '_rumble_employee',
    'meta_value' => '1',
  ]) as $user) {
    $users_by_id[$user->ID] = $user;
  }

  $options = [];
  foreach ($users_by_id as $user) {
    $name = trim((string) ($user->display_name ?: $user->user_login));
    if ($name === '') continue;
    $options[$name] = $name;
  }
  return array_values($options);
}

function rumble_employee_canonical_name($name){
  $name = rumble_clean($name);
  if ($name === '' || strcasecmp($name, 'Unassigned') === 0) return $name;

  static $exact = null;
  static $first_name_matches = null;
  if (!is_array($exact) || !is_array($first_name_matches)) {
    $exact = [];
    $first_name_matches = [];
    foreach (rumble_employee_options() as $employee) {
      $employee = rumble_clean($employee);
      if ($employee === '') continue;

      $exact[strtolower($employee)] = $employee;
      if (strpos($employee, ' ') === false) continue;

      $first = strtok($employee, ' ');
      if (!$first) continue;
      $key = strtolower($first);
      $first_name_matches[$key][$employee] = $employee;
    }
  }

  $key = strtolower($name);
  if (isset($first_name_matches[$key]) && count($first_name_matches[$key]) === 1) {
    return reset($first_name_matches[$key]);
  }

  return $exact[$key] ?? $name;
}

function rumble_current_user_can_access(){
  if (!is_user_logged_in()) return false;
  if (current_user_can('rumble_access')) return true;
  $user = wp_get_current_user();
  $roles = $user && $user->exists() ? (array) $user->roles : [];
  foreach ($roles as $role) {
    if (strpos((string) $role, 'employee') !== false) return true;
  }
  return $user && $user->exists() && get_user_meta($user->ID, '_rumble_employee', true) === '1';
}

function rumble_user_matches_name_aliases(WP_User $user, array $aliases){
  if (!$user->exists()) return false;

  $first_name = strtolower(trim((string) get_user_meta($user->ID, 'first_name', true)));
  $login = strtolower(trim((string) $user->user_login));
  $display = strtolower(trim((string) $user->display_name));
  $email_local = strtolower(trim((string) strtok((string) $user->user_email, '@')));

  foreach ($aliases as $alias) {
    $alias = strtolower(trim((string) $alias));
    if ($alias === '') continue;
    if ($login === $alias || $email_local === $alias || $first_name === $alias || preg_match('/^'.preg_quote($alias, '/').'\b/', $display) === 1) return true;
  }

  return false;
}

function rumble_current_user_can_reporting(){
  return rumble_current_user_can_access();
}

function rumble_logo_url(){
  if (defined('RUMBLE_LOGO_URL') && RUMBLE_LOGO_URL) return RUMBLE_LOGO_URL;
  return content_url('uploads/2025/05/The-Bear-Traxs-Logo.png');
}

function rumble_wc_base_tax_rates(){
  if (!class_exists('WC_Tax')) return [];
  return WC_Tax::get_base_tax_rates();
}

function rumble_wc_base_tax_total($amount){
  $amount = (float) $amount;
  if ($amount <= 0 || !class_exists('WC_Tax')) return 0.0;
  return array_sum(WC_Tax::calc_tax($amount, rumble_wc_base_tax_rates(), false));
}

function rumble_wc_base_tax_rate(){
  if (!class_exists('WC_Tax')) return 0.0;
  $tax = rumble_wc_base_tax_total(100);
  return $tax > 0 ? $tax / 100 : 0.0;
}
