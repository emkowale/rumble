<?php
if (!defined('ABSPATH')) exit;

function rumble_ravage_error($message) { return new WP_Error('ravage', $message); }
function rumble_ravage_input($key, $default = '') { return isset($_POST[$key]) ? wp_unslash($_POST[$key]) : $default; }
function rumble_ravage_id($id): string { return is_string($id) && preg_match('/^[a-zA-Z0-9_-]{10,160}$/D', $id) ? $id : ''; }

function rumble_ravage_drive($path, array $query = [], bool $binary = false) {
  $token = rumble_workorders_google_drive_access_token();
  if (!$token && function_exists('swhub_drive_access_token')) {
    $shared_token = swhub_drive_access_token();
    if (!is_wp_error($shared_token)) $token = $shared_token;
  }
  if (!$token) return rumble_ravage_error('Rumble could not connect to Google Drive. Existing Design links are still available.');
  $query['supportsAllDrives'] = 'true';
  $response = wp_remote_get(add_query_arg($query, 'https://www.googleapis.com/drive/v3/files'.$path), [
    'headers' => ['Authorization' => 'Bearer '.$token], 'timeout' => 25, 'redirection' => 0,
    'limit_response_size' => $binary ? 20 * 1024 * 1024 + 1 : 2 * 1024 * 1024,
  ]);
  if (is_wp_error($response)) return rumble_ravage_error('Google Drive is unavailable. Please try again.');
  if (wp_remote_retrieve_response_code($response) !== 200) return rumble_ravage_error('Google Drive could not read this folder or file. Check its sharing with the site’s service account.');
  $body = wp_remote_retrieve_body($response);
  if ($binary) return $body;
  $data = json_decode($body, true);
  return is_array($data) ? $data : rumble_ravage_error('Google Drive returned an invalid response.');
}
function rumble_ravage_drive_meta($id) {
  if (!rumble_ravage_id($id)) return rumble_ravage_error('Invalid Google Drive ID.');
  return rumble_ravage_drive('/'.rawurlencode($id), ['fields' => 'id,name,mimeType,parents,modifiedTime,md5Checksum,size,trashed']);
}
function rumble_ravage_in_folder(array $meta, string $root): bool {
  for ($i = 0; $i < 16; $i++) {
    if (!empty($meta['trashed'])) return false;
    if (($meta['id'] ?? '') === $root) return true;
    $parents = $meta['parents'] ?? [];
    if (in_array($root, $parents, true)) return true;
    if (!$parents) return false;
    $meta = rumble_ravage_drive_meta($parents[0]);
    if (is_wp_error($meta)) return false;
  }
  return false;
}
function rumble_ravage_library() {
  $id = rumble_ravage_id(rumble_ravage_input('folder', '11H5_au9fKrnZIUKYm_BNCCUbOcGL_M7R'));
  $root = '11H5_au9fKrnZIUKYm_BNCCUbOcGL_M7R';
  $meta = $id === $root ? ['id' => $root, 'name' => '~Resources', 'mimeType' => 'application/vnd.google-apps.folder'] : rumble_ravage_drive_meta($id);
  if (is_wp_error($meta)) return $meta;
  if (($meta['mimeType'] ?? '') !== 'application/vnd.google-apps.folder' || ($id !== $root && !rumble_ravage_in_folder($meta, $root))) return rumble_ravage_error('Choose a folder within ~Resources.');
  $key = 'rumble_ravage_library_'.md5($id);
  $cached = get_transient($key);
  if (rumble_ravage_input('refresh') !== '1' && is_array($cached)) return $cached;
  $files = []; $next = ''; $pages = 0;
  do {
    $data = rumble_ravage_drive('', [
      'q' => "'".$id."' in parents and trashed = false",
      'fields' => 'nextPageToken,incompleteSearch,files(id,name,mimeType,modifiedTime,size)', 'pageSize' => 1000,
      'pageToken' => $next, 'includeItemsFromAllDrives' => 'true', 'orderBy' => 'folder,name_natural',
    ]);
    if (is_wp_error($data)) return $data;
    if (!empty($data['incompleteSearch'])) return rumble_ravage_error('Drive returned an incomplete library. Please refresh.');
    $files = array_merge($files, $data['files'] ?? []);
    $next = $data['nextPageToken'] ?? '';
  } while ($next && ++$pages < 20);
  if ($next) return rumble_ravage_error('This folder is too large. Split templates into smaller folders.');
  $result = ['folder' => $id, 'name' => $meta['name'], 'files' => $files];
  set_transient($key, $result, 300);
  return $result;
}
function rumble_ravage_storage() {
  $upload = wp_upload_dir();
  if (!empty($upload['error'])) return rumble_ravage_error('The uploads directory is unavailable.');
  $dir = $upload['basedir'].'/rumble-ravage';
  if (!wp_mkdir_p($dir)) return rumble_ravage_error('Could not create the mockup directory.');
  return ['dir' => $dir, 'url' => $upload['baseurl'].'/rumble-ravage'];
}
function rumble_ravage_store_image(string $bytes) {
  if (strlen($bytes) > 20 * 1024 * 1024) return rumble_ravage_error('Images must be smaller than 20 MB.');
  $info = @getimagesizefromstring($bytes);
  if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) return rumble_ravage_error('Use a PNG, JPG, or WebP image.');
  if ($info[0] > 10000 || $info[1] > 10000 || $info[0] * $info[1] > 25000000) return rumble_ravage_error('Image dimensions are too large. Use an image under 25 megapixels.');
  $storage = rumble_ravage_storage();
  if (is_wp_error($storage)) return $storage;
  // Re-encode to strip embedded metadata and non-image payloads.
  if (!function_exists('wp_tempnam')) require_once ABSPATH.'wp-admin/includes/file.php';
  $temp = wp_tempnam('ravage');
  if (!$temp || file_put_contents($temp, $bytes) === false) return rumble_ravage_error('Could not prepare the image.');
  $editor = wp_get_image_editor($temp);
  if (is_wp_error($editor)) { @unlink($temp); return rumble_ravage_error('The server could not read this image.'); }
  if ($info[0] > 2000 || $info[1] > 2000) {
    $resize = $editor->resize(2000, 2000, false);
    if (is_wp_error($resize)) { @unlink($temp); return $resize; }
  }
  $id = hash('sha256', $bytes);
  $path = $storage['dir'].'/asset-'.$id.'.png';
  $pending = $path.'.'.wp_generate_password(12, false, false).'.png';
  $saved = $editor->save($pending, 'image/png');
  @unlink($temp);
  if (is_wp_error($saved)) { @unlink($pending); return rumble_ravage_error('The image could not be saved.'); }
  if (!rename($pending, $path)) { @unlink($pending); return rumble_ravage_error('The image could not be finalized.'); }
  return ['id' => $id, 'url' => $storage['url'].'/asset-'.$id.'.png', 'width' => $saved['width'], 'height' => $saved['height']];
}
function rumble_ravage_asset() {
  $id = rumble_ravage_id(rumble_ravage_input('id'));
  $role = rumble_ravage_input('role') === 'template' ? 'template' : 'art';
  $meta = rumble_ravage_drive_meta($id);
  if (is_wp_error($meta)) return $meta;
  $root = $role === 'template' ? '11H5_au9fKrnZIUKYm_BNCCUbOcGL_M7R' : '1XyNKeyDnZnKE4idlzqF-d-dIFGhELGkz';
  if (!rumble_ravage_in_folder($meta, $root)) return rumble_ravage_error('Choose a file within '.($role === 'template' ? '~Resources.' : 'the customer designs folder.'));
  if (!in_array($meta['mimeType'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)) return rumble_ravage_error('Use a PNG, JPG, or WebP image. Export layered Photoshop/TIFF design as PNG first.');
  if (($meta['size'] ?? 0) > 20 * 1024 * 1024) return rumble_ravage_error('Images must be smaller than 20 MB.');
  $key = 'rumble_ravage_asset_'.md5($id.'|'.($meta['modifiedTime'] ?? '').'|'.($meta['md5Checksum'] ?? ''));
  $saved = get_transient($key);
  if (is_array($saved) && rumble_ravage_asset_exists($saved['id'] ?? '')) return $saved;
  $bytes = rumble_ravage_drive('/'.rawurlencode($id), ['alt' => 'media'], true);
  if (is_wp_error($bytes)) return $bytes;
  $saved = rumble_ravage_store_image($bytes);
  if (is_wp_error($saved)) return $saved;
  $saved['name'] = sanitize_text_field($meta['name']);
  $saved['driveId'] = $id;
  $saved['modifiedTime'] = $meta['modifiedTime'] ?? '';
  set_transient($key, $saved, DAY_IN_SECONDS);
  return $saved;
}
function rumble_ravage_upload() {
  $file = $_FILES['image'] ?? [];
  if (in_array($file['error'] ?? UPLOAD_ERR_NO_FILE, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) return rumble_ravage_error('This image exceeds the server upload limit. Use a smaller PNG or a Drive file link.');
  if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) return rumble_ravage_error('Choose an image to upload.');
  if (($file['size'] ?? 0) > 20 * 1024 * 1024) return rumble_ravage_error('Images must be smaller than 20 MB.');
  $result = rumble_ravage_store_image((string) file_get_contents($file['tmp_name']));
  if (!is_wp_error($result)) $result['name'] = sanitize_file_name($file['name']);
  return $result;
}
function rumble_ravage_asset_exists($id): bool {
  if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/D', $id)) return false;
  $storage = rumble_ravage_storage();
  return !is_wp_error($storage) && is_file($storage['dir'].'/asset-'.$id.'.png');
}
function rumble_ravage_asset_ref($asset) {
  if (!is_array($asset) || !rumble_ravage_asset_exists($asset['id'] ?? '')) return rumble_ravage_error('A saved image is missing. Please choose it again.');
  $storage = rumble_ravage_storage();
  $size = getimagesize($storage['dir'].'/asset-'.$asset['id'].'.png');
  return ['id' => $asset['id'], 'url' => $storage['url'].'/asset-'.$asset['id'].'.png', 'width' => $size[0], 'height' => $size[1],
    'name' => sanitize_text_field($asset['name'] ?? ''), 'driveId' => rumble_ravage_id($asset['driveId'] ?? ''),
    'modifiedTime' => sanitize_text_field($asset['modifiedTime'] ?? '')];
}
function rumble_ravage_clean_project($project) {
  if (!is_array($project)) return rumble_ravage_error('Invalid mockup.');
  $template = rumble_ravage_asset_ref($project['template'] ?? null);
  if (is_wp_error($template)) return $template;
  $layers = $project['layers'] ?? [];
  if (!is_array($layers) || count($layers) > 20) return rumble_ravage_error('Use no more than 20 layers per mockup.');
  $clean = ['version' => 1, 'template' => $template, 'layers' => []];
  foreach ($layers as $layer) {
    if (!is_array($layer) || !in_array($layer['type'] ?? '', ['logo', 'name', 'number'], true)) return rumble_ravage_error('Invalid design layer.');
    $rect = [];
    foreach (['x', 'y', 'w', 'h'] as $key) {
      $value = $layer['rect'][$key] ?? null;
      if (!is_numeric($value) || !is_finite((float) $value)) return rumble_ravage_error('Invalid design placement.');
      $rect[$key] = (float) $value;
    }
    $rect['w'] = max(.05, min(1, $rect['w'])); $rect['h'] = max(.05, min(1, $rect['h']));
    $rect['x'] = max(0, min(1 - $rect['w'], $rect['x'])); $rect['y'] = max(0, min(1 - $rect['h'], $rect['y']));
    $next = ['type' => $layer['type'], 'rect' => $rect];
    if ($layer['type'] === 'logo') {
      $next['asset'] = rumble_ravage_asset_ref($layer['asset'] ?? null);
      if (is_wp_error($next['asset'])) return $next['asset'];
    } else {
      $next['text'] = mb_substr(sanitize_text_field($layer['text'] ?? ''), 0, 100);
      $next['color'] = sanitize_hex_color($layer['color'] ?? '') ?: '#ffffff';
      $next['font'] = in_array($layer['font'] ?? '', ['Arial', 'Arial Black', 'Georgia', 'Impact'], true) ? $layer['font'] : 'Arial Black';
    }
    $clean['layers'][] = $next;
  }
  return $clean;
}
function rumble_ravage_save() {
  $raw = rumble_ravage_input('project');
  if (!is_string($raw) || strlen($raw) > 100000) return rumble_ravage_error('Mockup data is too large.');
  $project = rumble_ravage_clean_project(json_decode($raw, true));
  if (is_wp_error($project)) return $project;
  $png = rumble_ravage_input('png');
  if (!is_string($png) || strlen($png) > 16 * 1024 * 1024 || strpos($png, 'data:image/png;base64,') !== 0) return rumble_ravage_error('Invalid mockup preview.');
  $bytes = base64_decode(substr($png, 22), true);
  $info = $bytes === false ? false : @getimagesizefromstring($bytes);
  if (!$info || $info['mime'] !== 'image/png' || $info[0] !== $project['template']['width'] || $info[1] !== $project['template']['height']) return rumble_ravage_error('Preview dimensions do not match the garment.');
  // Client supplies a stable request ID: retrying a completed save returns the same proof.
  $token = rumble_ravage_input('token');
  if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) return rumble_ravage_error('Invalid save request.');
  $storage = rumble_ravage_storage();
  if (is_wp_error($storage)) return $storage;
  $lock = fopen($storage['dir'].'/save-'.$token.'.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); return rumble_ravage_error('This mockup is already saving. Please retry in a moment.'); }
  try {
    $existing = get_posts(['post_type' => 'rumble_ravage', 'post_status' => 'private', 'name' => $token, 'numberposts' => 1]);
    $url = $storage['url'].'/ravage-mockup-'.$token.'.png';
    if ($existing) {
      if ($existing[0]->post_content !== wp_json_encode($project)) return rumble_ravage_error('This save request has already been used. Change the mockup and save again.');
      return ['url' => $url, 'token' => $token];
    }
    $image = rumble_ravage_store_image($bytes);
    if (is_wp_error($image)) return $image;
    $dest = $storage['dir'].'/ravage-mockup-'.$token.'.png';
    if (!copy($storage['dir'].'/asset-'.$image['id'].'.png', $dest)) return rumble_ravage_error('Could not save the mockup preview.');
    $post = wp_insert_post(wp_slash(['post_type' => 'rumble_ravage', 'post_status' => 'private', 'post_name' => $token,
      'post_title' => 'Ravage mockup '.$token, 'post_author' => get_current_user_id(), 'post_content' => wp_json_encode($project)]), true);
    if (is_wp_error($post) || !$post) { @unlink($dest); return rumble_ravage_error('Could not save the editable mockup.'); }
    return ['url' => $url, 'token' => $token];
  } finally { flock($lock, LOCK_UN); fclose($lock); }
}
function rumble_ravage_project() {
  $token = rumble_ravage_input('token');
  if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) return rumble_ravage_error('Invalid mockup.');
  $posts = get_posts(['post_type' => 'rumble_ravage', 'post_status' => 'private', 'name' => $token, 'numberposts' => 1]);
  if (!$posts) return rumble_ravage_error('The editable mockup was not found. Its existing image link has not changed.');
  return rumble_ravage_clean_project(json_decode($posts[0]->post_content, true));
}
