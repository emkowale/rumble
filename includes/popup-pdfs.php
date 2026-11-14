<?php
if (!defined('ABSPATH')) exit;
function rumble_popup_pdf_items(TCPDF $pdf, array $items){
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $cols = [
    'qty'=>$available*.045,
    'vendor'=>$available*.08,
    'item_code'=>$available*.085,
    'description'=>$available*.285,
    'design'=>$available*.075,
    'color'=>$available*.06,
    'xs'=>$available*.04,
    's'=>$available*.04,
    'm'=>$available*.04,
    'l'=>$available*.04,
    'xl'=>$available*.045,
    'other'=>$available*.06,
    'decor'=>$available*.11,
  ];
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Line Items', 0, 1, 'L');
  $pdf->SetFont('helvetica', 'B', 8);
  $headers = [
    'qty' => 'Qty',
    'vendor' => 'Vendor',
    'item_code' => 'Item Code',
    'description' => 'Description',
    'design' => 'Design',
    'color' => 'Color',
    'xs' => 'XS',
    's' => 'S',
    'm' => 'M',
    'l' => 'L',
    'xl' => 'XL',
    'other' => 'Other',
    'decor' => 'Decor Method',
  ];
  $last_key = array_key_last($headers);
  foreach ($headers as $key => $label) {
    $align = $key === 'description' ? 'L' : 'C';
    $pdf->MultiCell($cols[$key], 7, $label, 1, $align, false, $key === $last_key ? 1 : 0, '', '', true, 0, false, true, 7, 'M');
  }
  $pdf->SetFont('helvetica', '', 7);
  foreach ($items as $item) {
    rumble_workorders_ensure_space($pdf, 10);
    $description = rumble_workorders_pdf_text(rumble_workorders_description_label($item));
    if (!empty($item['instructions'])) $description .= "\nSpecial instructions: ".rumble_workorders_pdf_text((string) $item['instructions']);
    $decor = rumble_workorders_pdf_text((string) ($item['production'] ?? ''));
    $h = max(
      9,
      $pdf->getStringHeight($cols['description'], $description) + 2,
      $pdf->getStringHeight($cols['decor'], $decor) + 2
    );
    $size_qty = rumble_workorders_packing_size_qty($item);
    $pdf->MultiCell($cols['qty'], $h, (string) ($item['qty'] ?? ''), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['vendor'], $h, rumble_workorders_pdf_text((string) ($item['vendor'] ?? ($item['vendor_code'] ?? ''))), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['item_code'], $h, rumble_workorders_pdf_text((string) ($item['item_code'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['description'], $h, $description, 1, 'L', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['design'], $h, rumble_workorders_pdf_text((string) ($item['design_ref'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['color'], $h, rumble_workorders_pdf_text((string) ($item['color'] ?? '')), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['xs'], $h, $size_qty['xs'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['s'], $h, $size_qty['s'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['m'], $h, $size_qty['m'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['l'], $h, $size_qty['l'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['xl'], $h, $size_qty['xl'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['other'], $h, $size_qty['other'], 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['decor'], $h, $decor, 1, 'C', false, 1, '', '', true, 0, false, true, $h, 'M');
  }
  rumble_workorders_ensure_space($pdf, 8);
  $pdf->SetFont('helvetica','B',8);
  $pdf->Cell($available,8,'Pieces in this table: '.rumble_workorders_total_pieces($items),1,1,'C');
  $pdf->Ln(6);
}

function rumble_popup_render_packing(TCPDF $pdf, WC_Order $order, int $page_number, int $total_pages){
  $pdf->AddPage();
  $m = $pdf->getMargins();
  $order_number = (string) ($order->get_meta('_affiliate_meta_id') ?: $order->get_order_number());
  $created = $order->get_date_created();
  $date = $created ? $created->date_i18n(get_option('date_format')) : '';
  $in_hands_date = rumble_workorders_order_in_hands_date($order);
  $job_name = rumble_workorders_order_job_name($order);

  $pdf->SetFont('helvetica', 'B', 12);
  $pdf->SetXY($m['left'], $m['top']);
  $pdf->MultiCell(0, 5, "The Bear Traxs\nPacking Slip #".$order_number, 0, 'L', false, 1);
  $pdf->SetFont('helvetica', '', 10);
  if ($date !== '') $pdf->MultiCell(0, 5, 'Order Date: '.rumble_workorders_pdf_text($date), 0, 'L', false, 1);
  if ($job_name !== '') $pdf->MultiCell(0, 5, 'Job Name: '.rumble_workorders_pdf_text($job_name), 0, 'L', false, 1);

  $logo = function_exists('rumble_logo_url') ? rumble_logo_url() : '';
  if ($logo) {
    try {
      @$pdf->Image($logo, ($pdf->getPageWidth() - 25.4) / 2, $m['top'], 25.4, 25.4);
    } catch (Throwable $e) {
      error_log('[Rumble packing slips] Logo failed to render: '.$e->getMessage());
    }
  }
  $master_order_id = absint($order->get_meta('_rumble_popup_master_order_id'));
  $qr = add_query_arg('order_id', $master_order_id ?: $order->get_id(), home_url('/rumble/order-details/'));
  $pdf->write2DBarcode($qr, 'QRCODE,H', $pdf->getPageWidth() - $m['right'] - 25.4, $m['top'], 25.4, 25.4, ['border'=>0,'padding'=>0,'fgcolor'=>[0,0,0],'bgcolor'=>false], 'N');

  $pdf->SetY(max($pdf->GetY() + 4, $m['top'] + 31));
  rumble_workorders_render_packing_slip_addresses($pdf, $order);
  rumble_popup_pdf_packing_items($pdf, $order);

  $pdf->SetY(-10);
  $pdf->SetFont('helvetica', '', 9);
  $pdf->Cell(0, 6, 'Work Order #'.$order->get_meta('_rumble_popup_master_order_id').' | Packing Slip #'.$order_number.' | Page '.$page_number.' of '.$total_pages, 0, 0, 'C');
}

function rumble_popup_pdf_packing_items(TCPDF $pdf, WC_Order $order){
  $master=wc_get_order(absint($order->get_meta('_rumble_popup_master_order_id')));
  $data=rumble_popup_data($master);
  $m = $pdf->getMargins();
  $available = $pdf->getPageWidth() - $m['left'] - $m['right'];
  $cols = ['qty'=>$available*.1, 'item'=>$available*.44, 'design'=>$available*.10, 'color'=>$available*.18, 'size'=>$available*.18];
  $total_pieces = 0;
  $pdf->SetFont('helvetica', 'B', 11);
  $pdf->Cell(0, 7, 'Items', 0, 1, 'L');
  $pdf->SetFont('helvetica', 'B', 8);
  $pdf->Cell($cols['qty'], 7, 'Qty', 1, 0, 'C');
  $pdf->Cell($cols['item'], 7, 'Item', 1, 0, 'L');
  $pdf->Cell($cols['design'], 7, 'Design', 1, 0, 'C');
  $pdf->Cell($cols['color'], 7, 'Color', 1, 0, 'C');
  $pdf->Cell($cols['size'], 7, 'Size', 1, 1, 'C');
  $pdf->SetFont('helvetica', '', 8);
  foreach ($order->get_items('line_item') as $item) {
    if (!$item instanceof WC_Order_Item_Product) continue;
    $qty = max(1, (int) $item->get_quantity());
    $total_pieces += $qty;
    $raw_color = (string) ($item->get_meta('Color', true) ?: $item->get_meta('pa_color', true));
    $raw_size = (string) ($item->get_meta('Size', true) ?: $item->get_meta('pa_size', true) ?: $item->get_meta('Sizes', true));
    $name = rumble_workorders_pdf_text(rumble_workorders_packing_item_name((string) $item->get_name(), $raw_color, $raw_size));
    $color = rumble_workorders_pdf_text($raw_color);
    $size = rumble_workorders_pdf_text($raw_size);
    $h = max(9, $pdf->getStringHeight($cols['item'], $name) + 2);
    rumble_workorders_ensure_space($pdf, $h + 16);
    $pdf->MultiCell($cols['qty'], $h, (string) $qty, 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['item'], $h, $name, 1, 'L', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['design'], $h, implode(', ', $data['refs'][$item->get_id()] ?? ['REVIEW']), 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['color'], $h, $color ?: '-', 1, 'C', false, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($cols['size'], $h, $size ?: '-', 1, 'C', false, 1, '', '', true, 0, false, true, $h, 'M');
  }
  rumble_workorders_render_total_pieces_row($pdf, $available, $total_pieces);
}


function rumble_popup_pdf_header(TCPDF $pdf,array $job): void {
  $pdf->AddPage();rumble_workorders_render_header($pdf,$job);$y=$pdf->GetY();
  $pdf->SetFillColor(255,255,255);$pdf->Rect(157,6,53,29,'F');$pdf->SetXY(157,7);$pdf->SetFont('helvetica','B',10);$pdf->Cell(52,6,'WORK ORDER NUMBER',0,1,'R');$pdf->SetX(157);$pdf->SetFont('helvetica','B',22);$pdf->Cell(52,10,(string)$job['number'],0,1,'R');$pdf->SetY($y);
}

function rumble_popup_pdf_row_height(TCPDF $pdf,array $item): float {
  $pdf->SetFont('helvetica','',7);
  $text=rumble_workorders_pdf_text(rumble_workorders_description_label($item));
  if(!empty($item['instructions']))$text.="\nSpecial instructions: ".rumble_workorders_pdf_text($item['instructions']);
  return max(9,$pdf->getStringHeight(203.2*.285,$text)+2,$pdf->getStringHeight(203.2*.11,$item['production']??'')+2);
}

function rumble_popup_render_pdf(TCPDF $pdf,array $job): void {
  $master=wc_get_order($job['popup_master_id']);$data=rumble_popup_data($master);$start=$pdf->getNumPages()+1;
  $job['billing']=($job['job_name']?:'Popup Store')."\n".count($data['sources']).' customer orders | '.$data['qty'].' garments';
  $job['shipping']='Closing date: '.$master->get_meta('_rumble_popup_master_closing_date');
  rumble_popup_pdf_header($pdf,$job);
  $pdf->SetFont('helvetica','',9);$pdf->MultiCell(0,5,'Production groups: design / print location / decor method. References match design pages and customer packing slips.',0,'L');$pdf->Ln(2);
  foreach($data['groups'] as $group){
    $design=$data['designs'][$group['design_key']];$rows=rumble_workorders_group_lines($group['lines']);
    foreach($rows as &$r){$r['design_ref']=$group['ref'];}unset($r);$first=true;
    while($rows){
      if($pdf->GetY()>195)rumble_popup_pdf_header($pdf,$job);
      $budget=260-$pdf->GetY()-43;$chunk=[];$height=0;
      while($rows){$h=rumble_popup_pdf_row_height($pdf,$rows[0]);if($chunk&&$height+$h>$budget)break;if(!$chunk&&$h>$budget){rumble_popup_pdf_header($pdf,$job);$budget=260-$pdf->GetY()-43;}$chunk[]=array_shift($rows);$height+=$h;}
      $pdf->SetFont('helvetica','B',10);$pdf->SetFillColor(232,232,232);$pdf->MultiCell(0,7,rumble_workorders_pdf_text($group['ref'].' — '.$design['location'].' — '.$group['method'].' | '.$group['qty'].' garments'.($first?'':' (continued)')),1,'L',true,1);
      rumble_popup_pdf_items($pdf,$chunk);$first=false;if($rows)rumble_popup_pdf_header($pdf,$job);
    }
  }
  foreach($data['designs'] as $key=>$design){
    if($design['none'])continue;
    $pdf->AddPage();$pdf->SetFont('helvetica','B',18);$pdf->Cell(145,9,rumble_workorders_pdf_text('Design '.$design['ref']),0,1);
    $pdf->SetFont('helvetica','B',11);$pdf->MultiCell(140,6,rumble_workorders_pdf_text('Print location: '.$design['location']),0,'L');$pdf->SetFont('helvetica','',10);$pdf->MultiCell(140,5,rumble_workorders_pdf_text($design['label']),0,'L');
    foreach($data['groups'] as $g)if($g['design_key']===$key)$pdf->MultiCell(140,5,rumble_workorders_pdf_text($g['ref'].' — '.$g['method'].' — '.$g['qty'].' garments'),0,'L');
    $top=max(58,$pdf->GetY()+6);$pdf->SetXY(157,8);$pdf->SetFont('helvetica','B',10);$pdf->Cell(52,6,'WORK ORDER NUMBER',0,1,'R');$pdf->SetX(157);$pdf->SetFont('helvetica','B',22);$pdf->Cell(52,10,(string)$job['number'],0,1,'R');
    if($design['review']){$pdf->SetXY(13,$top);$pdf->SetFont('helvetica','B',12);$pdf->MultiCell(190,7,'Design and print location are not recorded. Review the original customer order before production. No design has been guessed.',0,'L');continue;}
    $result=rumble_workorders_local_art_image_result(['url'=>$design['url']]);$path=$result['path']??'';
    if($path){$pdf->SetFillColor(224,224,224);$pdf->Rect(13,$top,190,230-$top,'F');try{if(preg_match('/\.svg$/i',$path))$pdf->ImageSVG($path,18,$top+5,180,220-$top);else $pdf->Image($path,18,$top+5,180,220-$top,'','','',true,200,'',false,false,0,true,false,true);}catch(Throwable $e){$pdf->SetXY(13,$top+5);$pdf->MultiCell(190,6,'Design preview unavailable. Open the design link on the order screen.',0,'L');}if(strpos($path,sys_get_temp_dir().'/')===0)@unlink($path);}
    else{$pdf->SetXY(13,$top+5);$pdf->MultiCell(190,6,'Design preview unavailable. Open the design link on the order screen.',0,'L');}
    $pdf->SetXY(13,240);$pdf->SetFont('helvetica','',9);$pdf->MultiCell(190,5,'Actual selected design. Gray background is for visibility only; it is not part of the design.',0,'L');
  }
  rumble_workorders_add_page_footer($pdf,$start,'Work Order #'.$job['number']);
}
