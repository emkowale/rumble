<?php
if (!defined('ABSPATH')) exit;

function rumble_email_designs(array $items): array {
  $designs = [];
  foreach ($items as $index => $item) {
    $raw = $item['art_links'] ?? ($item['artwork'] ?? []);
    if (is_numeric($raw)) $raw = [wp_get_attachment_url((int) $raw)];
    foreach (rumble_new_order_art_links($raw) as $link) {
      $key = $link['drive_id'] ?: $link['url'];
      if (!isset($designs[$key])) $designs[$key] = ['link' => $link, 'items' => []];
      $label = 'Line ' . ($index + 1) . ': ' . ($item['name'] ?? $item['description'] ?? $item['title'] ?? 'Item');
      $designs[$key]['items'][] = $label;
    }
  }
  return array_values($designs);
}

function rumble_order_email_designs(WC_Order $order): array {
  $payload = json_decode((string) $order->get_meta('_rumble_new_order_payload'), true);
  return rumble_email_designs(rumble_job_detail_items($order, is_array($payload) ? $payload : []));
}

function rumble_email_design_gallery(array $designs): string {
  $html = '<h2 style="font-size:20px;margin:20px 0 12px">Line-item designs</h2>';
  foreach ($designs as $index => $design) {
    $link = $design['link'];
    $title = 'Design ' . ($index + 1);
    $image = $link['drive_id'] ? 'https://drive.google.com/thumbnail?id=' . rawurlencode($link['drive_id']) . '&sz=w600' : $link['url'];
    $html .= '<div style="margin:16px 0;padding:16px;border:1px solid #d9e0e8;border-radius:8px"><h3 style="margin:0 0 8px">' . esc_html($title) . '</h3><p>' . esc_html(implode('; ', $design['items'])) . '</p><a href="' . esc_url($link['url']) . '"><img data-rumble-design="' . $index . '" src="' . esc_url($image) . '" alt="' . esc_attr($title) . '" width="560" style="display:block;width:100%;max-width:560px;height:auto"></a><p><a href="' . esc_url($link['url']) . '">Open original design</a></p></div>';
  }
  return $html;
}

/** Download and embed every design so private Drive thumbnails are not required by the recipient. */
function rumble_send_design_email($to, string $subject, string $html, array $designs): bool {
  $files = [];
  $embedded = [];
  $hook = null;
  try {
    if (!$designs) throw new RuntimeException('Add a design image to a line item before sending this quote or design approval.');
    $size = 0;
    foreach ($designs as $index => $design) {
      $image = rumble_workorders_fetch_art_image_result($design['link']);
      $path = $image['path'] ?? '';
      if ($path === '' || !is_file($path)) throw new RuntimeException('Design ' . ($index + 1) . ' could not be loaded. Check its image link and sharing permissions. Email was not sent.');
      $files[] = $path;
      $mime = wp_get_image_mime($path);
      if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif'], true)) {
        $editor = wp_get_image_editor($path);
        $converted = is_wp_error($editor) ? $editor : $editor->save($path . '.png', 'image/png');
        if (is_wp_error($converted)) throw new RuntimeException('Design ' . ($index + 1) . ' needs a PNG, JPG, or GIF preview before it can be emailed.');
        $path = $converted['path'];
        $files[] = $path;
        $mime = 'image/png';
      }
      $size += filesize($path);
      if ($size > 15 * 1024 * 1024) throw new RuntimeException('Design images exceed the 15 MB email limit. Reduce the image sizes before sending.');
      $cid = 'rumble-design-' . $index . '-' . wp_generate_uuid4();
      $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'][$mime];
      $embedded[] = [$path, $cid, 'design-' . ($index + 1) . '.' . $extension, $mime];
      $html = preg_replace('/data-rumble-design="' . $index . '" src="[^"]*"/', 'src="cid:' . $cid . '"', $html);
    }
    $hook = function($mailer) use ($embedded, $html){
      if ($mailer->Body !== $html) return;
      foreach ($embedded as [$path, $cid, $name, $mime]) {
        if (!$mailer->addEmbeddedImage($path, $cid, $name, 'base64', $mime)) throw new RuntimeException('A design image could not be included in the email.');
      }
    };
    add_action('phpmailer_init', $hook);
    return (bool) rumble_wp_mail($to, $subject, $html, ['Content-Type: text/html; charset=UTF-8']);
  } catch (Throwable $error) {
    do_action('wp_mail_failed', new WP_Error('rumble_design_email', $error->getMessage()));
    return false;
  } finally {
    if ($hook) remove_action('phpmailer_init', $hook);
    foreach (array_unique($files) as $file) wp_delete_file($file);
  }
}
