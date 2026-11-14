<?php
if (!defined('ABSPATH')) exit;

add_action('template_redirect', 'rumble_handle_accept_page');

function rumble_handle_accept_page(){
  if (!rumble_is_accept_page()) return;
  rumble_accept_disable_cache();
  if (isset($_GET['rumble_art_approval'])) {
    rumble_handle_art_approval_page();
    return;
  }
  if (isset($_GET['rumble_accept_order_quote'])) {
    rumble_handle_accept_order_quote_page();
    return;
  }
  $token = sanitize_text_field($_GET['rumble_accept']);
  $post = rumble_quote_by_token($token);
  if (!$post) wp_die('Quote not found.');
  $data = get_post_meta($post->ID, '_rumble', true);
  if (!is_array($data)) wp_die('Invalid quote.');
  if (!empty($data['accepted'])) wp_die('Quote already accepted.');
  if (!empty($data['expires']) && $data['expires'] < time()) wp_die('Quote expired.');
  if ($_SERVER['REQUEST_METHOD']==='POST'){
    check_admin_referer('rumble_accept');
    $msg = rumble_accept_quote($post->ID, $data);
    rumble_render_legacy_quote_accepted_page($msg);
    exit;
  }
  rumble_render_accept_page($data);
  exit;
}

function rumble_handle_art_approval_page(){
  $token = sanitize_text_field(wp_unslash($_GET['rumble_art_approval'] ?? ''));
  $order = rumble_art_approval_order_by_token($token);
  if (!$order) wp_die('Design approval request not found.');
  rumble_accept_record_art_approval_checked($order);
  $decision = sanitize_key((string)$order->get_meta('_rumble_art_approval_decision'));
  if ($decision === 'approved') { rumble_render_art_approval_result($order, true); exit; }
  if ($decision === 'not-approved') { rumble_render_art_approval_result($order, false); exit; }
  if ($order->get_status() !== 'art-approval') wp_die('This design approval request is no longer available.');

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_admin_referer('rumble_art_approval_'.$order->get_id());
    if (!empty($_POST['rumble_email_consent'])) {
      $result = rumble_record_order_email_consent($order, wp_unslash($_POST['rumble_updates_email'] ?? ''));
      if (is_wp_error($result)) { rumble_render_art_approval_form($order, $token, $result->get_error_message()); exit; }
    }
    if (!empty($_POST['rumble_sms_consent'])) {
      $result = rumble_record_order_sms_consent($order, wp_unslash($_POST['rumble_sms_phone'] ?? ''));
      if (is_wp_error($result)) { rumble_render_art_approval_form($order, $token, $result->get_error_message()); exit; }
    }
    $choice = sanitize_key(wp_unslash($_POST['decision'] ?? ''));
    $notes = function_exists('rumble_clean_multiline_note') ? rumble_clean_multiline_note(wp_unslash($_POST['notes'] ?? '')) : rumble_clean(wp_unslash($_POST['notes'] ?? ''));
    if (!in_array($choice, ['approve', 'reject'], true)) wp_die('Choose Approve or Not Approved.');
    if ($choice === 'reject' && $notes === '') { rumble_render_art_approval_form($order, $token, 'Please explain what needs to change.'); exit; }
    rumble_record_art_approval_decision($order, $choice, $notes);
    rumble_render_art_approval_result($order, $choice === 'approve');
    exit;
  }
  rumble_render_art_approval_form($order, $token);
  exit;
}

function rumble_art_approval_order_by_token(string $token){
  if ($token === '' || !function_exists('wc_get_orders')) return false;
  $orders = wc_get_orders(['limit'=>1, 'meta_key'=>'_rumble_art_approval_token', 'meta_value'=>$token, 'return'=>'objects']);
  return $orders ? $orders[0] : false;
}

function rumble_art_approval_assignee(WC_Order $order): string {
  $employee = rumble_clean($order->get_meta('_rumble_designer')) ?: rumble_clean($order->get_meta('_rumble_entered_by'));
  return function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name($employee) : $employee;
}

function rumble_record_art_approval_decision(WC_Order $order, string $choice, string $notes){
  $approved = $choice === 'approve';
  $decided_at = current_time('mysql');
  $assignee = rumble_art_approval_assignee($order);
  $task_text = $approved ? 'Finalize quote, send it to the client, and put the approved designs in Google Drive.' : 'Update the design and resend it to the client for approval.';
  $task = rumble_accept_create_todo($order, $assignee, $task_text, $notes);
  $private = trim((string)$order->get_meta('_rumble_private_notes'));
  $entry = '['.$decided_at.'] Client '.($approved ? 'approved the design.' : 'did not approve the design.');
  if ($notes !== '') $entry .= "\nClient notes: ".$notes;
  $private = trim($private."\n\n".$entry);
  $order->update_meta_data('_rumble_private_notes', $private);
  $payload = json_decode((string)$order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) { $payload['private_notes'] = $private; $payload['art_approval'] = ''; $payload['is_quote'] = $approved ? '1' : ''; $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload)); }
  $order->update_meta_data('_rumble_art_approval_decision', $approved ? 'approved' : 'not-approved');
  $order->update_meta_data('_rumble_art_approval_decided_at', $decided_at);
  if ($approved) { $order->set_status('quote'); $order->update_meta_data('_rumble_is_quote', '1'); $order->update_meta_data('_rumble_intake_state', 'quote'); }
  $order->save();
  $summary = 'Client '.($approved ? 'approved' : 'did not approve').' the design through Rumble.';
  if ($notes !== '') $summary .= ' Client notes: '.$notes;
  $summary .= ' To Do created'.($assignee !== '' ? ' for '.$assignee : '').': '.$task_text;
  if ($approved) $summary .= ' Status changed to Quote.';
  $order->add_order_note($summary, false, true);
  if (function_exists('rumble_log_event')) rumble_log_event($approved ? 'approve_art' : 'reject_art', $summary, [
    'object_type'=>'order', 'object_id'=>$order->get_id(), 'allow_system'=>true,
    'details'=>['decision'=>$approved ? 'approved' : 'not-approved', 'notes'=>$notes, 'todo_task_id'=>$task['id'] ?? '', 'todo_employee'=>$assignee, 'status'=>$order->get_status()],
  ]);
}

function rumble_render_art_approval_form(WC_Order $order, string $token, string $error = ''){
  $payload = json_decode((string)$order->get_meta('_rumble_new_order_payload'), true);
  $items = function_exists('rumble_job_detail_items') ? rumble_job_detail_items($order, is_array($payload) ? $payload : []) : [];
  $submitted_notes = isset($_POST['notes']) ? wp_unslash((string)$_POST['notes']) : '';
  status_header(200); rumble_accept_page_open('Design Approval'); ?>
  <div class="rumble-accept"><header class="rumble-accept-header"><span>Order #<?php echo esc_html((string)$order->get_order_number()); ?></span><h1>Design Approval</h1></header><div class="rumble-accept-body">
    <p class="rumble-meta">Please record your decision here so the whole Bear Traxs team can move your order forward.</p>
    <p class="rumble-alert">By approving, you authorize The Bear Traxs to create products using this design.</p>
    <section aria-labelledby="rumble-art-review-heading">
      <h2 id="rumble-art-review-heading" style="margin:0 0 12px;font-size:20px">Designs to review</h2>
      <?php $art_found = false; ?>
      <?php foreach ($items as $item): ?>
    <?php if (rumble_is_separator($item)): ?><h3 style="padding:10px 0;border-bottom:1px solid #d9e0e8"><?php echo esc_html($item['name']); ?></h3><?php continue; endif; ?>
        <?php foreach ((array)($item['art_links'] ?? []) as $art_index => $link): ?>
          <?php
            if (!is_array($link) || empty($link['url'])) continue;
            $art_found = true;
            $title = function_exists('rumble_art_approval_filename') ? rumble_art_approval_filename($link, $item, $art_index) : 'Design '.($art_index + 1);
          ?>
          <article style="margin:0 0 16px;padding:16px;border:1px solid #d9e0e8;border-radius:8px;background:#fff">
            <h3 style="margin:0 0 10px;font-size:17px"><?php echo esc_html($title); ?></h3>
            <?php if (function_exists('rumble_art_approval_preview_html')) echo rumble_art_approval_preview_html($link, $title); ?>
          </article>
        <?php endforeach; ?>
      <?php endforeach; ?>
      <?php if (!$art_found): ?><p class="rumble-alert">No design is currently attached to this request.</p><?php endif; ?>
    </section>
    <?php if ($error): ?><p style="color:#b42318;font-weight:800"><?php echo esc_html($error); ?></p><?php endif; ?>
    <form method="post" action="<?php echo esc_url(add_query_arg('rumble_art_approval', rawurlencode($token), home_url('/'))); ?>">
      <?php wp_nonce_field('rumble_art_approval_'.$order->get_id()); ?>
      <?php rumble_render_order_sms_consent_field($order); ?>
      <div style="display:grid;gap:18px">
        <div><button name="decision" value="approve" type="submit">Approve Designs</button></div>
        <div style="padding:16px;border:1px solid #fecaca;border-radius:8px;background:#fff7f7">
          <button name="decision" value="reject" type="submit" style="background:#fff;color:#9b1c1c;border-color:#c2413b;box-shadow:none">Not Approved</button>
          <label for="rumble-art-rejection-notes" style="display:block;margin:14px 0 8px;font-weight:800">Please explain what needs to change</label>
          <textarea id="rumble-art-rejection-notes" name="notes" rows="5" style="width:100%;padding:10px;border:1px solid #d9e0e8;border-radius:6px" placeholder="Describe the changes you would like our designer to make."><?php echo esc_textarea($submitted_notes); ?></textarea>
        </div>
      </div>
    </form>
  </div></div><?php rumble_accept_page_close();
}

function rumble_render_art_approval_result(WC_Order $order, bool $approved){
  status_header(200); rumble_accept_page_open($approved ? 'Designs Approved' : 'Changes Requested'); ?>
  <div class="rumble-accept"><header class="rumble-accept-header"><span>Order #<?php echo esc_html((string)$order->get_order_number()); ?></span><h1><?php echo esc_html($approved ? 'Designs Approved' : 'Changes Requested'); ?></h1></header><div class="rumble-accept-body"><p class="rumble-meta"><?php echo esc_html($approved ? 'Thank you. Your approval is recorded in Rumble and our team has been asked to finalize your quote.' : 'Thank you. Your feedback is recorded in Rumble and the designer has been asked to update and resend the design.'); ?></p><p class="rumble-alert">You may close this page. Please do not reply to the email; your response is already available to the Bear Traxs team.</p></div></div><?php rumble_accept_page_close();
}

function rumble_accept_disable_cache(){
  if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
  if (!defined('DONOTCACHEOBJECT')) define('DONOTCACHEOBJECT', true);
  if (!defined('DONOTCACHEDB')) define('DONOTCACHEDB', true);
  if (function_exists('nocache_headers')) nocache_headers();
  header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
  header('Pragma: no-cache');
  header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
}

function rumble_accept_page_open($title){
  ?>
  <!doctype html>
  <html <?php language_attributes(); ?>>
  <head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset') ?: 'UTF-8'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?php echo esc_html($title); ?></title>
    <?php rumble_print_busy_assets(); ?>
    <style>
      :root{--rumble-ink:#18212f;--rumble-muted:#657386;--rumble-line:#d9e0e8;--rumble-navy:#0e243c;--rumble-action:#174ea6;--rumble-action-dark:#0e2f66;--rumble-action-soft:#e8f0ff}
      *{box-sizing:border-box}
      body{margin:0;min-height:100vh;background:#eef2f6;color:var(--rumble-ink);font-family:Inter,Roboto,"Helvetica Neue",Arial,sans-serif;display:grid;align-items:start;padding:clamp(12px,4vw,56px)}
      .rumble-accept{width:min(720px,100%);margin:0 auto;padding:0;border:1px solid var(--rumble-line);background:#fff;color:var(--rumble-ink);box-shadow:0 18px 42px rgba(15,23,42,.14);border-radius:8px;overflow:hidden}
      .rumble-accept-header{padding:20px 24px;background:var(--rumble-navy);color:#fff}
      .rumble-accept-header span{display:block;margin-bottom:6px;color:#d1d5db;font-size:12px;font-weight:900;text-transform:uppercase;letter-spacing:.06em}
      .rumble-accept h1{margin:0;color:#fff;font-size:28px;line-height:1.15;letter-spacing:0}
      .rumble-accept-body{display:grid;gap:16px;padding:24px}
      .rumble-accept .rumble-meta{margin:0;color:#334155;font-size:16px;font-weight:800;line-height:1.5}
      .rumble-accept ul{margin:0;padding-left:18px;color:#334155;font-size:15px;line-height:1.5}
      .rumble-accept form{margin:0}
      .rumble-accept button{min-height:44px;padding:0 20px;border:1px solid var(--rumble-action);border-radius:8px;background:linear-gradient(180deg,var(--rumble-action),var(--rumble-action-dark));color:#fff;font-size:15px;font-weight:900;box-shadow:0 8px 18px rgba(23,78,166,.22);cursor:pointer}
      .rumble-accept button:hover{transform:translateY(-1px);box-shadow:0 12px 24px rgba(23,78,166,.26);filter:saturate(1.08)}
      .rumble-accept button:focus{box-shadow:0 0 0 3px rgba(23,78,166,.18),0 10px 22px rgba(23,78,166,.24);outline:0}
      .rumble-accept .rumble-alert{margin:0;padding:14px 16px;border:1px solid #bfdbfe;border-left:4px solid var(--rumble-action);background:var(--rumble-action-soft);border-radius:8px;color:#1e3a5f;font-size:14px;font-weight:800;line-height:1.5}
      @media(max-width:600px){body{padding:12px}.rumble-accept-header{padding:18px 16px}.rumble-accept h1{font-size:24px}.rumble-accept-body{gap:14px;padding:16px}.rumble-accept .rumble-meta{font-size:15px}.rumble-accept button{width:100%;min-height:48px}}
    </style>
  </head>
  <body>
  <?php
}

function rumble_accept_page_close(){
  rumble_print_busy_assets();
  ?>
  </body>
  </html>
  <?php
}

function rumble_handle_accept_order_quote_page(){
  $token = sanitize_text_field(wp_unslash($_GET['rumble_accept_order_quote'] ?? ''));
  $order = rumble_order_quote_by_token($token);
  if (!$order) wp_die('Quote not found.');
  if ($order->get_status() !== 'quote') {
    if ((string) $order->get_meta('_rumble_quote_accepted_at') !== '') {
      rumble_render_order_quote_accepted_page($order);
      exit;
    }
    wp_die('This quote is no longer available.');
  }

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_admin_referer('rumble_accept_order_quote');
    if (!empty($_POST['rumble_email_consent'])) {
      $result = rumble_record_order_email_consent($order, wp_unslash($_POST['rumble_updates_email'] ?? ''));
      if (is_wp_error($result)) { rumble_render_accept_order_quote_page($order, $token, $result->get_error_message()); exit; }
    }
    if (!empty($_POST['rumble_sms_consent'])) {
      $result = rumble_record_order_sms_consent($order, wp_unslash($_POST['rumble_sms_phone'] ?? ''));
      if (is_wp_error($result)) { rumble_render_accept_order_quote_page($order, $token, $result->get_error_message()); exit; }
    }
    $result = rumble_accept_order_quote($order->get_id());
    if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()));
    $order = wc_get_order($order->get_id());
    rumble_render_order_quote_accepted_page($order);
    exit;
  }

  rumble_accept_record_quote_checked($order);
  rumble_render_accept_order_quote_page($order, $token);
  exit;
}

/** Called only after the quote token and POST nonce have been verified. */
function rumble_accept_order_quote(int $order_id, bool $legacy = false) {
  return rumble_invoice_with_lock('accept-' . $order_id, function() use ($order_id, $legacy) {
    // Reload after taking the lock; another request may already have accepted it.
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) return new WP_Error('quote_missing', 'Quote not found.');
    if ($order->get_meta('_rumble_quote_accepted_at')) return true;
    if (!$legacy && $order->get_status() !== 'quote') return new WP_Error('quote_status', 'This quote is no longer available.');
    $accepted_at = current_time('mysql');
    $order->set_status('waiting-payment');
    $order->update_meta_data('_rumble_is_quote', '');
    $order->update_meta_data('_rumble_intake_state', 'created');
    $order->update_meta_data('_rumble_quote_accepted_at', $accepted_at);
    rumble_accept_create_jay_approved_designs_todo($order);
    $summary = 'Client accepted the quote. Status changed to Waiting for Payment.';
    rumble_accept_append_private_note($order, '[' . $accepted_at . '] ' . $summary);
    $order->save();
    $order->add_order_note($summary, false, false);
    rumble_log_event('accept_quote', $summary, [
      'object_type' => 'order', 'object_id' => $order_id, 'allow_system' => true,
      'details' => ['status' => 'waiting-payment', 'accepted_at' => $accepted_at],
    ]);
    $invoice_id = 0;
    try {
      $result = rumble_invoice_ensure_for_order($order);
      if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
      $invoice_id = (int) $result;
      $order->update_meta_data('_rumble_invoice_id', $invoice_id);
      $order->save();
      rumble_invoice_add_system_note($invoice_id, 'Customer accepted quote for order #' . $order->get_order_number() . '. Order is Waiting for Payment.');
      // A pre-existing sent invoice must not be sent again on acceptance.
      if (!rumble_invoice_meta($invoice_id, 'sent_at')) {
        $result = rumble_invoice_send($invoice_id);
        if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
      }
    } catch (Throwable $error) {
      $message = 'Quote accepted, but automatic invoicing needs attention: ' . $error->getMessage();
      $order->update_meta_data('_rumble_quote_invoice_error', $message);
      rumble_accept_append_private_note($order, '[' . current_time('mysql') . '] ' . $message);
      $order->add_order_note($message, false, false);
      rumble_accept_create_todo($order, rumble_setting_employee_name('invoice_assignee', 'Eric'), 'Resolve invoice for accepted quote #' . $order->get_order_number(), $message);
      $order->save();
      if ($invoice_id) rumble_invoice_add_system_note($invoice_id, $message);
      rumble_log_event('quote_invoice_failed', $message, ['object_type' => 'order', 'object_id' => $order_id, 'allow_system' => true, 'details' => ['invoice_id' => $invoice_id]]);
    }
    return true;
  });
}

function rumble_accept_append_private_note(WC_Order $order, string $entry){
  $entry = function_exists('rumble_clean_multiline_note') ? rumble_clean_multiline_note($entry) : trim(wp_strip_all_tags($entry));
  if ($entry === '') return;

  $private = trim((string) $order->get_meta('_rumble_private_notes'));
  $private = trim($private === '' ? $entry : $private."\n\n".$entry);
  $order->update_meta_data('_rumble_private_notes', $private);

  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  if (is_array($payload)) {
    $payload['private_notes'] = $private;
    $order->update_meta_data('_rumble_new_order_payload', wp_json_encode($payload));
  }

  if (function_exists('rumble_sync_saved_order_note')) {
    rumble_sync_saved_order_note($order, $private, false, '_rumble_private_notes_comment_id');
  }
}

function rumble_accept_record_quote_checked(WC_Order $order){
  $checked_at = trim((string) $order->get_meta('_rumble_quote_checked_at'));
  if ($checked_at !== '') return;

  $checked_at = current_time('mysql');
  $order->update_meta_data('_rumble_quote_checked_at', $checked_at);
  rumble_accept_append_private_note($order, '['.$checked_at.'] Client checked the quote in Rumble.');
  $order->save();

  $summary = 'Client checked quote for order #'.$order->get_order_number().' in Rumble.';
  $order->add_order_note($summary, false, true);
  if (function_exists('rumble_log_event')) {
    rumble_log_event('check_quote', $summary, [
      'object_type' => 'order',
      'object_id' => $order->get_id(),
      'allow_system' => true,
      'details' => [
        'checked_at' => $checked_at,
        'status' => $order->get_status(),
      ],
    ]);
  }
}

function rumble_accept_record_art_approval_checked(WC_Order $order){
  $checked_at = trim((string) $order->get_meta('_rumble_art_approval_checked_at'));
  if ($checked_at !== '') return;

  $checked_at = current_time('mysql');
  $order->update_meta_data('_rumble_art_approval_checked_at', $checked_at);
  rumble_accept_append_private_note($order, '['.$checked_at.'] Client opened the design approval request in Rumble.');
  $order->save();

  $summary = 'Client opened design approval for order #'.$order->get_order_number().' in Rumble.';
  $order->add_order_note($summary, false, true);
  if (function_exists('rumble_log_event')) {
    rumble_log_event('check_art_approval', $summary, [
      'object_type' => 'order',
      'object_id' => $order->get_id(),
      'allow_system' => true,
      'details' => [
        'checked_at' => $checked_at,
        'status' => $order->get_status(),
      ],
    ]);
  }
}

function rumble_accept_create_invoice_todo(WC_Order $order){
  $employee = function_exists('rumble_setting_employee_name') ? rumble_setting_employee_name('invoice_assignee', 'Eric') : 'Eric';
  $task_text = 'Invoice client for accepted quote #'.$order->get_order_number().'.';
  return rumble_accept_create_todo($order, $employee, $task_text);
}

function rumble_accept_create_quote_sender_review_approved_quote_todo(WC_Order $order){
  // Retained for compatibility; accepted quotes no longer need a review task.
  return null;
}

function rumble_accept_create_jay_review_approved_quote_todo(WC_Order $order){
  return rumble_accept_create_quote_sender_review_approved_quote_todo($order);
}

function rumble_accept_quote_sender_employee(WC_Order $order){
  $employee = rumble_clean($order->get_meta('_rumble_quote_sent_by'));
  if ($employee === '') {
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    $employee = is_array($payload) ? rumble_clean($payload['quote_sent_by'] ?? '') : '';
  }
  if ($employee === '') {
    $employee = rumble_accept_quote_sender_from_order_notes($order);
  }
  if ($employee === '') {
    $employee = rumble_clean($order->get_meta('_rumble_entered_by'));
  }
  if ($employee === '') {
    $employee = rumble_clean($order->get_meta('_rumble_inside_sales'));
  }
  if ($employee === '') {
    $employee = function_exists('rumble_setting_employee_name') ? rumble_setting_employee_name('quote_sender_fallback', 'Jay') : 'Jay';
  }

  $employee = function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name($employee) : $employee;
  return $employee;
}

function rumble_accept_quote_sender_from_order_notes(WC_Order $order){
  if (!function_exists('wc_get_order_notes')) return '';

  $notes = wc_get_order_notes([
    'order_id' => $order->get_id(),
    'type' => 'internal',
    'limit' => 20,
    'orderby' => 'date_created',
    'order' => 'DESC',
  ]);
  foreach ($notes as $note) {
    $content = isset($note->content) ? (string) $note->content : '';
    if (stripos($content, 'Quote sent to client') === false) continue;
    $comment_id = method_exists($note, 'get_id') ? absint($note->get_id()) : absint($note->id ?? 0);
    if (!$comment_id) continue;
    $entered_by = rumble_clean(get_comment_meta($comment_id, 'rumble_entered_by', true));
    if ($entered_by !== '') return $entered_by;
  }

  return '';
}

function rumble_accept_create_jay_approved_designs_todo(WC_Order $order){
  if (!rumble_accept_order_outside_sales_is_jay($order)) return null;

  $employee = function_exists('rumble_setting_employee_name') ? rumble_setting_employee_name('design_assignee', 'Jay') : 'Jay';
  return rumble_accept_create_todo($order, $employee, 'Other', 'Add the approved designs to the Google Drive.');
}

function rumble_accept_order_outside_sales_is_jay(WC_Order $order){
  $outside_sales = rumble_clean($order->get_meta('_rumble_outside_sales'));
  if ($outside_sales === '') {
    $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
    $outside_sales = is_array($payload) ? rumble_clean($payload['outside_sales'] ?? '') : '';
  }

  $outside_sales = function_exists('rumble_employee_canonical_name') ? rumble_employee_canonical_name($outside_sales) : $outside_sales;
  $configured = function_exists('rumble_setting_employee_name') ? rumble_setting_employee_name('design_outside_sales', 'Jay') : 'Jay';
  return $configured !== '' && strcasecmp($outside_sales, $configured) === 0;
}

function rumble_accept_create_todo(WC_Order $order, $employee, $task_text, $notes = ''){
  $task_id = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('todo_', true);
  $task = [
    'id' => $task_id,
    'employee' => rumble_clean($employee),
    'task' => trim(wp_strip_all_tags((string) $task_text)),
    'notes' => trim(wp_strip_all_tags((string) $notes)),
    'created_at' => current_time('mysql'),
    'created_by' => 'Client Accept',
    'completed_at' => '',
    'completed_by' => '',
  ];

  $tasks = function_exists('rumble_order_todo_tasks') ? rumble_order_todo_tasks($order) : [];
  $tasks[] = $task;
  $order->update_meta_data('_rumble_todo_tasks', wp_json_encode($tasks));
  return $task;
}

function rumble_order_quote_by_token(string $token){
  if ($token === '' || !function_exists('wc_get_orders')) return false;
  $orders = wc_get_orders([
    'limit' => 1,
    'meta_key' => '_rumble_quote_accept_token',
    'meta_value' => $token,
    'return' => 'objects',
  ]);
  return $orders ? $orders[0] : false;
}

function rumble_render_accept_order_quote_page(WC_Order $order, string $token, string $error = ''){
  status_header(200);
  $first = trim((string) $order->get_billing_first_name());
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  $payload = is_array($payload) ? $payload : [];
  $items = function_exists('rumble_job_detail_items') ? rumble_job_detail_items($order, $payload) : [];
  $currency = $order->get_currency();
  $subtotal = max(0, (float) $order->get_total() - (float) $order->get_total_tax());
  rumble_accept_page_open('Accept Quote');
  ?>
  <div class="rumble-accept">
    <header class="rumble-accept-header">
      <span>Quote #<?php echo esc_html((string) $order->get_order_number()); ?></span>
      <h1>Accept Quote</h1>
    </header>
    <div class="rumble-accept-body">
      <p class="rumble-meta">Hello <?php echo esc_html($first ?: 'there'); ?>, this quote is from The Bear Traxs.</p>
      <section aria-labelledby="rumble-quote-summary-heading" style="display:grid;gap:14px">
        <div style="padding:16px;border:1px solid #d9e0e8;border-radius:8px;background:#f8fafc">
          <p style="margin:0;color:#657386;font-size:12px;font-weight:800;letter-spacing:.06em;text-transform:uppercase">Quote total</p>
          <p style="margin:8px 0 0;color:#18212f;font-size:28px;font-weight:900;line-height:1.1"><?php echo wp_kses_post(wc_price((float) $order->get_total(), ['currency' => $currency])); ?></p>
        </div>
        <div>
          <h2 id="rumble-quote-summary-heading" style="margin:0 0 12px;font-size:20px">Quote details</h2>
          <?php if (!$items): ?>
            <p class="rumble-alert">No quote items are currently available.</p>
          <?php endif; ?>
          <?php foreach ($items as $item): ?>
    <?php if (rumble_is_separator($item)): ?><h3 style="padding:10px 0;border-bottom:1px solid #d9e0e8"><?php echo esc_html($item['name']); ?></h3><?php continue; endif; ?>
            <?php
              $size_parts = [];
              foreach (['s' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', 'other' => 'Other'] as $key => $label) {
                $qty = absint($item[$key] ?? 0);
                if ($qty > 0) $size_parts[] = $label . ': ' . $qty;
              }
              $detail_parts = [];
              if (!empty($item['color'])) $detail_parts[] = ['Color', $item['color']];
              if ($size_parts) $detail_parts[] = ['Sizes', implode(', ', $size_parts)];
              if (!empty($item['method'])) $detail_parts[] = ['Decor', preg_replace('/\s*,\s*/', "\n", $item['method'])];
              if (!empty($item['price_each'])) $detail_parts[] = ['Price each', $item['price_each']];
              if (!empty($item['sales_tax'])) $detail_parts[] = ['Sales tax', $item['sales_tax']];
            ?>
            <article style="margin:0 0 14px;padding:16px;border:1px solid #d9e0e8;border-radius:8px;background:#fff">
              <div style="display:flex;gap:12px;justify-content:space-between;align-items:flex-start;flex-wrap:wrap">
                <h3 style="margin:0;font-size:17px;line-height:1.3"><?php echo nl2br(esc_html($item['name'] ?: 'Quoted item')); ?></h3>
                <strong style="font-size:18px;line-height:1.2"><?php echo wp_kses_post($item['total'] ?: wc_price(0, ['currency' => $currency])); ?></strong>
              </div>
              <?php foreach ((array) ($item['art_links'] ?? []) as $art_index => $link): ?>
                <?php
                  if (!is_array($link) || empty($link['url'])) continue;
                  $title = rumble_art_approval_filename($link, $item, $art_index);
                ?>
                <div style="margin-top:14px">
                  <?php echo rumble_art_approval_preview_html($link, $title); ?>
                </div>
              <?php endforeach; ?>
              <?php if ($detail_parts): ?>
                <div style="display:grid;gap:8px;margin-top:14px">
                  <?php foreach ($detail_parts as $part): ?>
                    <div style="display:grid;grid-template-columns:96px 1fr;gap:10px;padding-top:8px;border-top:1px solid #edf2f7">
                      <span style="color:#657386;font-size:12px;font-weight:900;letter-spacing:.04em;text-transform:uppercase"><?php echo esc_html($part[0]); ?></span>
                      <span style="color:#334155;font-size:14px;font-weight:800;line-height:1.35"><?php echo nl2br(esc_html((string) $part[1])); ?></span>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
          <div style="padding:0;border:1px solid #d9e0e8;border-radius:8px;background:#f8fafc;overflow:hidden">
            <div style="display:flex;justify-content:space-between;gap:12px;padding:10px 14px"><span style="color:#657386;font-size:13px;font-weight:900;text-transform:uppercase">Sub Total</span><strong style="color:#18212f;font-size:14px"><?php echo wp_kses_post(wc_price($subtotal, ['currency' => $currency])); ?></strong></div>
            <div style="display:flex;justify-content:space-between;gap:12px;padding:10px 14px;border-top:1px solid #d9e0e8"><span style="color:#657386;font-size:13px;font-weight:900;text-transform:uppercase">Tax</span><strong style="color:#18212f;font-size:14px"><?php echo wp_kses_post(wc_price((float) $order->get_total_tax(), ['currency' => $currency])); ?></strong></div>
            <div style="display:flex;justify-content:space-between;gap:12px;padding:12px 14px;border-top:1px solid #d9e0e8"><span style="color:#18212f;font-size:15px;font-weight:900;text-transform:uppercase">Total</span><strong style="color:#18212f;font-size:18px"><?php echo wp_kses_post(wc_price((float) $order->get_total(), ['currency' => $currency])); ?></strong></div>
          </div>
        </div>
      </section>
      <?php if ($error !== ''): ?><p style="margin:0;color:#b42318;font-weight:800"><?php echo esc_html($error); ?></p><?php endif; ?>
      <p class="rumble-alert">By clicking Accept Quote you are saying "Invoice me and get started. I like what I see".</p>
      <form method="post" action="<?php echo esc_url(add_query_arg('rumble_accept_order_quote', rawurlencode($token), home_url('/'))); ?>">
        <?php wp_nonce_field('rumble_accept_order_quote'); ?>
        <?php rumble_render_order_sms_consent_field($order); ?>
        <button type="submit">Accept Quote</button>
      </form>
    </div>
  </div>
  <?php
  rumble_accept_page_close();
}

function rumble_render_order_quote_accepted_page(WC_Order $order){
  status_header(200);
  rumble_accept_page_open('Quote Accepted');
  ?>
  <div class="rumble-accept">
    <header class="rumble-accept-header">
      <span>Quote #<?php echo esc_html((string) $order->get_order_number()); ?></span>
      <h1>Quote Accepted</h1>
    </header>
    <div class="rumble-accept-body">
      <p class="rumble-meta"><?php $invoice_id = rumble_invoice_for_order($order->get_id()); echo esc_html($invoice_id && rumble_invoice_meta($invoice_id, 'sent_at') ? 'Thank you. Your quote is accepted and your invoice has been emailed to you. Your order is waiting for payment.' : 'Thank you. Your quote is accepted. Our team will follow up with your invoice for payment.'); ?></p>
    </div>
  </div>
  <?php
  rumble_accept_page_close();
}

function rumble_render_legacy_quote_accepted_page($message){
  status_header(200);
  rumble_accept_page_open('Quote Accepted');
  ?>
  <div class="rumble-accept">
    <header class="rumble-accept-header">
      <span>Quote</span>
      <h1>Quote Accepted</h1>
    </header>
    <div class="rumble-accept-body">
      <p class="rumble-meta"><?php echo esc_html(wp_strip_all_tags((string) $message)); ?></p>
    </div>
  </div>
  <?php
  rumble_accept_page_close();
}

function rumble_quote_by_token($token){
  $q = new WP_Query([
    'post_type' => 'rumble_quote',
    'post_status' => 'publish',
    'meta_key' => '_rumble_token',
    'meta_value' => $token,
    'fields' => 'ids',
    'posts_per_page' => 1,
  ]);
  if (empty($q->posts)) return null;
  return get_post($q->posts[0]);
}

function rumble_render_accept_page($data){
  status_header(200);
  rumble_accept_page_open('Review Quote');
  ?>
  <div class="rumble-accept">
    <header class="rumble-accept-header">
      <span>Quote</span>
      <h1>Review Quote</h1>
    </header>
    <div class="rumble-accept-body">
      <p class="rumble-meta">Customer: <?php echo esc_html($data['customer']['first_name'].' '.$data['customer']['last_name']); ?> - Expires in 30 days</p>
      <ul>
        <?php foreach ($data['items'] as $item): ?>
          <li><?php echo esc_html($item['title']); ?> - $<?php echo number_format($item['price'],2); ?></li>
        <?php endforeach; ?>
      </ul>
      <p class="rumble-alert">By accepting you agree this quote expires in 30 days.</p>
      <form method="post">
        <?php wp_nonce_field('rumble_accept'); ?>
        <button type="submit">Accept Quote</button>
      </form>
    </div>
  </div>
  <?php
  rumble_accept_page_close();
}
