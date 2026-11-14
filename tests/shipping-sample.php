<?php
// Exercise the real PDF renderer without WordPress, network calls, or customer data.
require __DIR__ . '/shipping.php';
function rumble_workorders_load_pdf() {
  if (!defined('K_PATH_CACHE')) define('K_PATH_CACHE', sys_get_temp_dir() . '/');
  require_once __DIR__ . '/../includes/lib/tcpdf.php';
  return class_exists('TCPDF');
}
$record = [
  'from' => ['name'=>'Sample Sender', 'street1'=>'123 Example Street', 'city'=>'Detroit', 'state'=>'MI', 'zip'=>'48201', 'country'=>'US'],
  'to' => ['name'=>'Sample Recipient', 'company'=>'Example Company', 'street1'=>'456 Sample Avenue', 'street2'=>'Suite 200', 'city'=>'Detroit', 'state'=>'MI', 'zip'=>'48201', 'country'=>'US'],
  'parcel' => ['length'=>10, 'width'=>8, 'height'=>4, 'weight'=>16],
  'reference' => 'Demonstration package - fictional addresses',
  'rates' => [['id'=>'sample_rate', 'carrier'=>'USPS', 'service'=>'GroundAdvantage', 'rate'=>'6.53']],
  'selected_rate'=>'sample_rate',
];
$pdf = rumble_shipping_sample_pdf_bytes($record);
check(str_starts_with($pdf, '%PDF-'));
check(strlen($pdf) > 1000);
$empty = rumble_shipping_sample_pdf_bytes([]);
check(str_starts_with($empty, '%PDF-'));
if (!empty($argv[1])) file_put_contents($argv[1], $pdf);
echo "Sample label: PDF rendering passed.\n";
