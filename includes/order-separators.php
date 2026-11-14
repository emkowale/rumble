<?php
if (!defined('ABSPATH')) exit;

/** Explicit type only: never infer headings from names or missing product data. */
function rumble_is_separator($item): bool {
  if (is_array($item)) return ($item['row_type'] ?? '') === 'separator';
  return is_object($item) && method_exists($item, 'get_meta') && $item->get_meta('_rumble_row_type', true) === 'separator';
}

/** Whitelist fields so stale or forged product values cannot affect totals. */
function rumble_separator_payload(array $raw): array {
  return ['row_type' => 'separator', 'description' => rumble_clean($raw['description'] ?? ''),
    'qty' => 0, 'price_each' => '', 'total' => '', 'art_links' => '[]'];
}
