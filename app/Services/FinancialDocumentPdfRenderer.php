<?php

namespace App\Services;

/** One authoritative layout for newly approved quotations and issued invoices. */
final class FinancialDocumentPdfRenderer
{
    private static function label(string $value,int $limit=200): string
    {
        $value=mb_substr(trim($value),0,$limit);
        $converted=iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$value);
        return preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/',' ',(string)$converted)??'';
    }

    public function render(array $s, callable $photoFile): string
    {
        // Match the approved quotation PDF visual family. Only the layout is
        // revised; every value comes from the same verified immutable snapshot.
        abort_unless(class_exists(\FPDF::class),503,'PDF rendering library unavailable.');
        $lang=\App\Support\AppLocale::normalize($s['locale']??'en');
        $t=static fn(string $source):string => self::label(\App\Support\AppLocale::text($source,$lang));
        $isQuote=($s['document_kind']??'invoice')==='quote';
        $themeId=\App\Support\CompanyPdfStyle::normalize($s['pdf_style']??null);
        $theme=\App\Support\CompanyPdfStyle::palette($themeId);
        $custom=$themeId!=='default';
        $title=$isQuote?'Quote':'Invoice';
        $currency=(string)$s['currency'];
        $money=static fn(int $minor):string=>$currency.' '.number_format($minor/100,2,'.',',');
        $due=(int)($isQuote?$s['deposit_minor']:$s['amount_due_at_issue_minor']);
        $paymentQr=\App\Support\SwissPaymentQr::payload($s['payment_details']??null,$currency,$due,$s['number']);
        $raast=$isQuote?\App\Support\PakistanPaymentQr::payload($s['payment_details']??null,$currency,$due):null;
        $compact=$paymentQr!==null || $raast!==null;
        $sectionGap=$isQuote?($compact?3:8):7;
        $headingGap=$isQuote?0:3;

        $pdf=new Sign2DigitalInvoicePdfCanvas('P','mm','A4');
        $pdf->SetTitle(self::label('Sign2Digital '.$title.' '.$s['number']));
        $pdf->SetAuthor(self::label((string)$s['company_name']));
        $pdf->SetAutoPageBreak(true,13.4056);
        // Flutter quotation: 38pt outer margins, 20pt inner card padding.
        $pageInset=FinancialDocumentPdfStyle::MARGIN;
        $cardInset=$compact?17:20.4611;
        $cardWidth=FinancialDocumentPdfStyle::WIDTH;
        $cardRight=$pageInset+$cardWidth;
        $innerRight=$cardRight-7.0555;
        $pdf->SetMargins($pageInset,$pageInset,$pageInset);
        $pdf->AddPage();
        $sectionStart=static function(float $required)use($pdf,$pageInset):void {
            if($pdf->GetY()+$required>$pdf->GetPageHeight()-$pageInset)$pdf->AddPage();
        };

        // Sign2Digital quotation palette: primary #166282, ink #122536,
        // placeholder #8A9AA8 and light border #E4EAF0.
        $ink=$theme['ink'];
        $grey=$theme['muted'];
        $blue=$theme['accent'];
        if($custom){
            // Keep the brand logo on white. Decorations stay outside all text,
            // signature and official payment-slip areas.
            $pdf->SetFillColor(...$blue);
            if($themeId==='modern')$pdf->Rect($pageInset,$pageInset,$cardWidth,2.2,'F');
            elseif($themeId==='minimal')$pdf->Rect($pageInset,$pageInset,1.1,20,'F');
            else {$pdf->Rect($pageInset,$pageInset,$cardWidth,1.3,'F');$pdf->Rect($pageInset,$pageInset+2.2,$cardWidth,.45,'F');}
        }
        $pdf->SetDrawColor(228,234,240);
        $pdf->SetLineWidth(.3);

        FinancialDocumentPdfStyle::font($pdf,$custom?($themeId==='executive'?24:22):FinancialDocumentPdfStyle::TITLE,true);
        $pdf->SetTextColor(...($custom?$blue:$ink));
        // Keep the issuer's own logo inside the existing header without
        // stretching or cropping. Compact QR layouts have less vertical room.
        $logo=\App\Support\CompanyDocumentLogo::decode($s['company_logo']??null);
        $logoY=$compact?($custom?17:13.5):$cardInset;
        $logoHeight=$compact?15:20;
        $drawn=false;
        if($logo){
            $scale=min(45/$logo['width'],$logoHeight/$logo['height']);
            $w=$logo['width']*$scale;$h=$logo['height']*$scale;
            $tmp=tempnam(sys_get_temp_dir(),'s2d-logo-');
            if($tmp!==false){
                try{
                    if(file_put_contents($tmp,$logo['bytes'])===strlen($logo['bytes'])){
                        $pdf->Image($tmp,$cardInset,$logoY,$w,$h,$logo['mime']==='image/png'?'PNG':'JPG');
                        $drawn=true;
                    }
                }catch(\Throwable $e){report($e);}
                finally{@unlink($tmp);}
            }
        }
        if(!$drawn){
            FinancialDocumentPdfStyle::font($pdf,14,true);
            $name=self::label((string)$s['company_name']);
            while(strlen($name)>1&&$pdf->GetStringWidth($name)>82)$name=substr($name,0,-1);
            $pdf->SetXY($cardInset,$logoY);
            $pdf->Cell(84,9,$name,0,0,'L');
        }
        FinancialDocumentPdfStyle::font($pdf,$custom?($themeId==='executive'?24:22):FinancialDocumentPdfStyle::TITLE,true);
        $pdf->SetXY(129,$cardInset);
        $pdf->Cell($innerRight-129,8,$t($title),0,1,'R');
        $pdf->SetTextColor(...$grey);
        FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::NUMBER);
        $pdf->SetXY(125,$cardInset+11);
        $pdf->Cell($innerRight-125,6,self::label($s['number']),0,1,'R');

        $pdf->SetTextColor(...$ink);
        $pdf->SetXY($cardInset,$compact?($custom?35:30):42);
        FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::CONTACT,true);
        $pdf->MultiCell(88,$compact?4.5:6,self::label($s['company_name']));
        FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::CONTACT);
        $pdf->SetTextColor(...$grey);
        if($s['company_address']) {
            $pdf->SetX($cardInset);
            $pdf->MultiCell(88,$compact?4:5,self::label($s['company_address'],450));
        }
        if($s['company_vat']) {
            $pdf->SetX($cardInset);
            $pdf->MultiCell(88,$compact?4:5,$t('VAT').': '.self::label($s['company_vat']));
        }
        $companyEnd=$pdf->GetY();
        $billY=max($compact?42:57,$companyEnd+($compact?1:4));
        $pdf->SetXY($cardInset,$billY);
        $pdf->SetTextColor(...$ink);
        FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::BILL_TO,true);
        $pdf->Cell(85,$compact?6:7,$t('Bill To:'),0,1);
        $pdf->SetTextColor(...$grey);
        FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::CONTACT);
        $pdf->SetX($cardInset);
        $pdf->MultiCell(85,$compact?4.5:6,self::label($s['client_name']));
        if($s['billing_address']) {
            $pdf->SetX($cardInset);
            $pdf->MultiCell(85,$compact?4.5:5,self::label($s['billing_address'],400));
        }
        foreach([$s['client_email']??'',$s['client_phone']??'',$s['job']??''] as $value){
            if(trim((string)$value)==='')continue;
            $pdf->SetX($cardInset);
            $pdf->MultiCell(85,$compact?4.5:5,self::label((string)$value,400));
        }
        $billEnd=$pdf->GetY();

        // Same date labels, date format and billed-party fields as the browser.
        $metaY=$billY;
        $dateGroupLeft=$innerRight-68;
        $date=static fn($value):string=>$value?self::label(\Carbon\CarbonImmutable::parse($value)->locale($lang)->translatedFormat('j F Y')):$t('Not specified');
        foreach([
            [$t($isQuote?'Date:':'Invoice date'),$date($s['invoice_date'])],
            [$t($isQuote?'Valid Until:':'Due date'),$date($s['due_date'])],
        ] as [$label,$value]) {
            $pdf->SetXY($dateGroupLeft,$metaY);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::CONTACT,true);
            $pdf->SetTextColor(...$ink);
            $pdf->MultiCell(30,$compact?4.5:6,$label,0,'R');
            $labelEnd=$pdf->GetY();
            $pdf->SetXY($dateGroupLeft+32.1167,$metaY);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::CONTACT);
            $pdf->SetTextColor(...$grey);
            $pdf->MultiCell(35.8833,$compact?4.5:6,$value,0,'R');
            $metaY=max($labelEnd,$pdf->GetY())+($compact?1:2.822);
        }
        $headerBottom=max($billEnd,$metaY)+($compact?($isQuote?2:5):8.4667);
        $pdf->SetDrawColor(228,234,240);
        $pdf->SetLineWidth(.247);
        if(!$custom)$pdf->quotationCard($pageInset,$pageInset,$cardWidth,$headerBottom-$pageInset);
        elseif($themeId==='modern'){
            $pdf->SetDrawColor(...$theme['rule']);
            $pdf->Rect($pageInset,$pageInset,$cardWidth,$headerBottom-$pageInset);
        }else{
            $pdf->SetDrawColor(...$blue);$pdf->SetLineWidth($themeId==='executive'?.55:.3);
            $pdf->Line($pageInset,$headerBottom,$cardRight,$headerBottom);
        }
        $pdf->SetY($headerBottom+($compact?($isQuote?2:5):4.2333));

        // Quotation 4:1:2.2:2.2 table proportions across 38pt margins.
        $tableWidths=[$cardWidth*18/42,$cardWidth*4/42,$cardWidth*10/42,$cardWidth*10/42];
        $tableHeader=function()use($pdf,$blue,$pageInset,$tableWidths,$t,$compact,$theme,$custom):void {
            $pdf->SetX($pageInset);
            $pdf->SetFillColor(...$theme['header']);
            $pdf->SetTextColor(...$theme['headerText']);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::TABLE_HEADER,$custom);
            $pdf->Cell($tableWidths[0],$compact?7:10,$t('Description'),0,0,'L',true);
            $pdf->Cell($tableWidths[1],$compact?7:10,$t('Qty'),0,0,'C',true);
            $pdf->Cell($tableWidths[2],$compact?7:10,$t('Unit Price'),0,0,'R',true);
            $pdf->Cell($tableWidths[3],$compact?7:10,$t('Total'),0,1,'R',true);
        };
        $tableHeader();
        $pdf->SetTextColor(...$ink);
        FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::TABLE_BODY);
        foreach($s['items'] as $rowIndex=>$item) {
            $pdf->SetTextColor(...$ink);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::TABLE_BODY);
            $description=self::label((string)$item['description'],max(1000,mb_strlen((string)$item['description'])));
            $lines=$pdf->wrappedLines($description,$tableWidths[0]-2);
            $height=max($compact?6.5:9,count($lines)*4.5+($compact?2:4));
            if($pdf->GetY()+$height>270){$pdf->AddPage();$tableHeader();$pdf->SetTextColor(...$ink);FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::TABLE_BODY);}
            $pdf->SetX($pageInset);
            $x=$pdf->GetX();$y=$pdf->GetY();
            if($custom){
                $pdf->SetDrawColor(...$theme['rule']);
                if($themeId!=='minimal' && $rowIndex%2===0){
                    $pdf->SetFillColor(...$theme['pale']);$pdf->Rect($pageInset,$y,$cardWidth,$height,'F');
                }
            }
            $pdf->Cell($tableWidths[0],$height,'','B');
            $pdf->SetXY($x+2,$y+($compact?1:2));
            foreach($lines as $line){
                $pdf->Cell($tableWidths[0]-4,4.5,$line,0,2,'L');
            }
            $pdf->SetXY($x+$tableWidths[0],$y);
            $pdf->Cell($tableWidths[1],$height,(string)$item['quantity'],'B',0,'C');
            $pdf->Cell($tableWidths[2],$height,$money((int)$item['unit_price_minor']),'B',0,'R');
            $pdf->Cell($tableWidths[3],$height,$money((int)$item['total_minor']),'B',1,'R');
        }

        if($pdf->GetY()>267)$pdf->AddPage();
        $pdf->Ln($compact?($isQuote?2:5):9);
        $lines=[
            'Subtotal'=>$money((int)$s['subtotal_minor']),
            'VAT ('.rtrim(rtrim(number_format($s['vat_basis_points']/100,2,'.',''),'0'),'.').'%)'=>$money((int)$s['vat_minor']),
            'Total'=>$money((int)$s['total_minor']),
        ];
        if($isQuote && $due>0){
            $label='Deposit due';
            if(($s['deposit_fixed_minor']??null)===null){
                $label.=' ('.rtrim(rtrim(number_format($s['deposit_basis_points']/100,2,'.',''),'0'),'.').'%)';
            }
            $lines[$label]=$money($due);
            $lines['Remaining after deposit']=$money((int)$s['total_minor']-$due);
        }elseif(!$isQuote){
            $lines['Deposit Paid']=$money((int)$s['deposit_paid_minor']);
            if(!empty($s['received_minor']))$lines['Amount Received']=$money((int)$s['received_minor']);
            $lines['Amount Due']=$money($due);
        }
        foreach($lines as $name=>$value) {
            $isTotal=in_array($name,['Total','Amount Due'],true);
            $displayName=str_starts_with($name,'VAT (')?$t('VAT').substr($name,3):(str_starts_with($name,'Deposit due (')?$t('Deposit due').substr($name,11):$t($name));
            FinancialDocumentPdfStyle::totalRow($pdf,$displayName,$value,$isTotal,$compact?($isQuote?5.2:6):9,
                $custom?($theme+['totalFill'=>$themeId==='minimal'?$theme['pale']:($themeId==='executive'?$theme['ink']:$blue),'totalText'=>$themeId==='minimal'?$theme['ink']:[255,255,255]]):null);
        }

        // Reserve signature ink and date above the payment strip, keeping
        // the original issue immutable and signing only a derivative.
        if($pdf->GetY()+($isQuote?24:29)>283)$pdf->AddPage();
        $x=$pageInset;$w=48.6833;$dateX=$cardRight-$w;
        $y=max(28,$pdf->GetY()+($isQuote?19:23));
        $pdf->SetDrawColor(138,154,168);$pdf->SetLineWidth(.4);
        $pdf->Line($x,$y,$x+$w,$y);$pdf->Line($dateX,$y,$dateX+$w,$y);
        FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::CAPTION);$pdf->SetTextColor(...$grey);
        $pdf->SetXY($x,$y+1);$pdf->Cell($w,4,$t($isQuote ? 'Signature' : (($s['customer_signature_required']??true) ? 'Customer Signature' : 'Business Signature')));
        $pdf->SetXY($dateX,$y+1);$pdf->Cell($w,4,$t('Date'));
        $pdf->SetSubject(sprintf('S2D-SIG-V1:%d:%.3f:%.3f:%.3f:%.3f',$pdf->PageNo(),$x,$y,$dateX,$w));
        $pdf->SetY($y+5);

        $heading=static function(string $title)use($pdf,$pageInset,$cardWidth,$themeId,$theme,$custom):void {
            if(!$custom){FinancialDocumentPdfStyle::heading($pdf,$title,$pageInset,$cardWidth);return;}
            $y=$pdf->GetY();
            $pdf->SetFillColor(...$theme['accent']);
            if($themeId==='modern')$pdf->Rect($pageInset,$y+1,1.3,5,'F');
            elseif($themeId==='executive')$pdf->Rect($pageInset,$y+6,$cardWidth,.3,'F');
            $pdf->SetXY($pageInset+($themeId==='modern'?3:0),$y);
            $pdf->SetTextColor(...$theme['accent']);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::SECTION,true);
            $pdf->Cell($cardWidth-($themeId==='modern'?3:0),7,$title,0,1);
        };

        // Photos follow the signature, in three columns as on the customer page.
        $photos=$s['photos']??[];
        if($photos!==[]){
            $pdf->Ln($sectionGap);
            $sectionStart(7+$headingGap+33.51);
            $pdf->SetX($cardInset);
            $pdf->SetTextColor(...$ink);
            $heading($t('Attached Photos'));
            if($headingGap>0)$pdf->Ln($headingGap);
            $gap=$isQuote?2.82:4; $width=($cardWidth-14.1111-2*$gap)/3; $height=33.51;
            foreach(array_chunk($photos,3) as $row){
                if($pdf->GetY()+$height>$pdf->GetPageHeight()-$pageInset){
                    $pdf->AddPage();
                    $heading($t('Attached Photos'));
                    if($headingGap>0)$pdf->Ln($headingGap);
                }
                $y=$pdf->GetY();
                foreach($row as $index=>$photo){
                    $file=$photoFile($photo);
                    abort_unless(hash_equals($photo['sha256'],hash('sha256',$file['bytes'])),409,'Invoice photo changed.');
                    $size=@getimagesizefromstring($file['bytes']);
                    abort_unless(is_array($size)&&$size[0]>0&&$size[1]>0,422,'Invalid invoice image.');
                    $scale=min($width/$size[0],$height/$size[1]);
                    $w=$size[0]*$scale; $h=$size[1]*$scale;
                    $tmp=tempnam(sys_get_temp_dir(),'s2d-inv-');
                    abort_unless($tmp!==false,503,'Unable to render invoice photo.');
                    try {
                        abort_unless(file_put_contents($tmp,$file['bytes'])===strlen($file['bytes']),503,'Unable to render invoice photo.');
                        $pdf->Image($tmp,($isQuote?$cardInset:$pageInset+7.05555)+$index*($width+$gap)+($width-$w)/2,$y+($height-$h)/2,$w,$h,$file['mime']==='image/png'?'PNG':'JPG');
                    } finally { @unlink($tmp); }
                }
                $pdf->SetY($y+$height+$gap);
            }
        }
        $pdf->Ln($isQuote?($compact?2:7.0556):$sectionGap);

        // Invoice notes and terms remain above the official detachable payment part.
        if($s['notes']) {
            $sectionStart(7+$headingGap+10);
            $pdf->SetTextColor(...$ink);
            $heading($t('Notes'));
            if($headingGap>0)$pdf->Ln($headingGap);
            $pdf->SetX($pageInset);
            $pdf->SetTextColor(...$ink);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::BODY);
            $pdf->MultiCell($cardWidth,5,self::label($s['notes'],max(650,mb_strlen($s['notes']))));
            $pdf->Ln($isQuote?($compact?2:8):$sectionGap);
        }
        if($raast!==null){
            $fields=\App\Support\PakistanPaymentQr::fields($raast);
            if($pdf->GetY()+85>283)$pdf->AddPage();
            FinancialDocumentPdfStyle::heading($pdf,'Raast payment details',$pageInset,$cardWidth);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::BODY);
            $pdf->SetX($pageInset);
            $pdf->MultiCell($cardWidth,5,self::label('Merchant: '.$fields['59']."\nAmount to enter: ".$money($due)."\nConfirm the recipient and enter the amount manually. This reusable QR does not contain the document amount or reference."));
            $matrix=\App\Support\SwissPaymentQr::matrix($raast);$n=count($matrix);$unit=46/$n;
            $x=$pageInset+5;$y=$pdf->GetY()+5;
            $pdf->SetFillColor(255,255,255);$pdf->Rect($x-4*$unit,$y-4*$unit,46+8*$unit,46+8*$unit,'F');
            $pdf->SetFillColor(0,0,0);
            foreach($matrix as $row=>$line)foreach($line as $col=>$dark)if($dark)$pdf->Rect($x+$col*$unit,$y+$row*$unit,$unit,$unit,'F');
            $pdf->SetY($y+51);
        }
        {
            $sectionStart(7+$headingGap+10);
            $pdf->SetTextColor(...$ink);
            $heading($t('General Terms & Conditions'));
            if($headingGap>0)$pdf->Ln($headingGap);
            $pdf->SetX($pageInset);
            $pdf->SetTextColor(...$ink);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::BODY);
            $terms=trim((string)$s['terms'])===''?\App\Support\AppLocale::text('No terms and conditions have been provided.',$lang):(string)$s['terms'];
            $pdf->MultiCell($cardWidth,5,self::label($terms,max(650,mb_strlen($terms))));
        }

        // Only instructions explicitly copied or written into this document
        // are public. Private client notes are never looked up by the renderer.
        $instructions=trim((string)($s['special_instructions']??''));
        if($instructions!==''){
            $pdf->Ln($sectionGap);
            $sectionStart(7+$headingGap+10);
            $heading($t('Special Instructions'));
            if($headingGap>0)$pdf->Ln($headingGap);
            $pdf->SetX($pageInset);
            $pdf->SetTextColor(...$ink);
            FinancialDocumentPdfStyle::font($pdf,FinancialDocumentPdfStyle::BODY);
            $pdf->MultiCell($cardWidth,5,self::label($instructions,max(650,mb_strlen($instructions))));
        }

        // Brand credit belongs to the document, not the detachable Swiss
        // payment strip. Use existing bottom whitespace without adding a
        // footer-only page or changing the body margins.
        $credit=$t($isQuote?'Quotation created by':'Invoice created by');
        $brandLogo=public_path('admin-assets/logo.png');
        if($paymentQr!==null && $pdf->GetY()<=174){
            // Keep 1 mm above the 6 mm credit, then the existing 7 mm
            // payment heading within the QR integration limit (182 mm).
            $pdf->brandCredit($credit,$brandLogo,175);
            $pdf->SetY(182);
        }else{
            $pdf->brandCredit($credit,$brandLogo,$pdf->GetPageHeight()-11);
            // If the content and credit won't fit above the QR cut line,
            // preserve the credit on the document page and move only the
            // payment part to the next page, as in the existing QR layout.
            if($paymentQr!==null)$pdf->SetY(max(183,$pdf->GetY()));
        }
        // Official full-width 210 x 105 mm payment part must remain last.
        if($paymentQr!==null){
            \App\Support\SwissPaymentQr::appendPaymentPart($pdf,$paymentQr,$lang,true);
        }
        $bytes=$pdf->Output('S');
        abort_unless(is_string($bytes)&&str_starts_with($bytes,'%PDF-')
            &&str_contains(substr($bytes,-4096),'%%EOF'),503,
            'Financial PDF generation failed.');
        return $bytes;
    }

}
