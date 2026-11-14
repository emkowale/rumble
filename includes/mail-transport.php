<?php
if (!defined('ABSPATH')) exit;

/**
 * Mark Rumble mail for the dedicated Postfix Google Workspace relay transport.
 * Postfix preserves the existing sender headers, DKIM signing and retry queue.
 * Infrastructure: /etc/postfix/header_checks, master.cf and rumble_generic.
 * No credentials are needed: Google authorizes the server IP over required TLS.
 */
function rumble_wp_mail($to, $subject, $message, $headers = [], $attachments = []) {
  $marker = 'X-Rumble-Relay: google-workspace';
  if (is_array($headers)) {
    $headers[] = $marker;
  } else {
    $headers = rtrim((string) $headers, "\r\n");
    $headers = ($headers === '' ? '' : $headers . "\r\n") . $marker;
  }
  return wp_mail($to, $subject, $message, $headers, $attachments);
}
