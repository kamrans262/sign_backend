<?php

namespace App\Services;

use App\Models\Company;
use App\Support\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * M17.2: frozen, revision-bound invoice issuance. Never issue from Flutter
 * bytes or from unverified quote PDFs. No payment-gateway side effects.
 */
final class InvoiceDocumentService
{
    public function __construct(private readonly InvoiceService $invoices) {}

    private function manager(Request $request, Company $company): void
    {
        $actor=$request->user();
        if ($actor?->is_platform_admin) return;
        $member=$actor?->id ? $company->users()->where('users.id',$actor->id)
            ->wherePivot('status','active')->first() : null;
        abort_unless(in_array($member?->pivot?->role,['owner','admin'],true),403);
    }

    private static function label(string $value, int $limit=200): string
    {
        $value=mb_substr(trim($value),0,$limit);
        $converted=iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$value);
        return preg_replace('/[\x00-\x1F\x7F]/',' ',(string)$converted)??'';
    }

    private static function money(int $minor): string
    {
        return 'CHF '.number_format($minor/100,2,'.',',');
    }

    private function snapshot(object $invoice, Company $company): array
    {
        $detail=$this->invoices->detail((int)$company->id,(int)$invoice->id);
        $record=$detail['invoice'];
        abort_unless((int)$record['total_minor']>0 && $invoice->currency==='CHF',409);
        $items=$detail['items'];
        $subtotal=0;
        foreach ($items as $item) {
            $computed=(int)$item['quantity']*(int)$item['unit_price_minor'];
            abort_unless($computed===(int)$item['total_minor'],409,'Invoice item reconciliation failed.');
            $subtotal+=$computed;
        }
        abort_unless($subtotal===(int)$record['subtotal_minor']
            && $subtotal+(int)$record['vat_minor']===(int)$record['total_minor'],409,
            'Invoice financial reconciliation failed.');
        $deposits=DB::table('service_invoice_deposit_allocations as a')
            ->join('job_deposits as d','d.id','=','a.job_deposit_id')
            ->where('a.company_id',$company->id)
            ->where('a.service_invoice_id',$invoice->id)
            ->whereColumn('a.company_id','d.company_id')
            ->where('d.status','received')->orderBy('a.id')
            ->get(['a.job_deposit_id','a.amount_minor'])->map(fn($r)=>[
                'deposit_id'=>(int)$r->job_deposit_id,'amount_minor'=>(int)$r->amount_minor,
            ])->all();
        abort_unless(array_sum(array_column($deposits,'amount_minor'))===
            (int)$record['deposit_paid_minor'],409,'Deposit reconciliation failed.');
        // Snapshot source references; source content remains protected by M7/M10.
        return [
            'version'=>1,'company_id'=>(int)$company->id,
            'company_name'=>$company->name,'company_address'=>$company->address??'',
            'locale'=>\App\Support\AppLocale::current(),
            'company_vat'=>$company->vat_number??'',
            'invoice_id'=>(int)$invoice->id,'revision'=>(int)$invoice->revision,
            'number'=>$record['number'],'type'=>$record['type'],
            'job'=>$record['job'],'job_reference'=>$record['job_reference'],
            'client_name'=>$record['client_name'],
            'client_email'=>$record['client_email'],
            'billing_address'=>$record['billing_address'],
            'invoice_date'=>$record['invoice_date'],'due_date'=>$record['due_date'],
            'currency'=>'CHF','iban'=>$record['iban'],
            'payment_details'=>\App\Support\SwissPaymentQr::withFrozenDebtor($record['payment_details']??null,
                (string)($record['client_name']??''),(string)($record['billing_address']??'')),
            'vat_basis_points'=>(int)$record['vat_basis_points'],
            'subtotal_minor'=>$subtotal,'vat_minor'=>(int)$record['vat_minor'],
            'total_minor'=>(int)$record['total_minor'],
            'deposit_paid_minor'=>(int)$record['deposit_paid_minor'],
            'received_minor'=>(int)$record['received_minor'],
            'amount_due_at_issue_minor'=>(int)$record['amount_due_minor'],
            'source_quote_id'=>$record['quote_id'],
            'customer_signature_required'=>true,
            'source_addenda_ids'=>$record['source_addenda_ids'],
            'items'=>$items,'deposits'=>$deposits,
            'email_context'=>InvoiceEmailContent::sourceContext($invoice,$items),
            'photos'=>array_values(array_filter($detail['attachments'],fn($a)=>in_array($a['mime_type'],['image/jpeg','image/png'],true))),
            'notes'=>$record['notes'],'terms'=>$record['terms'],
            'approved_at'=>$invoice->approved_at,
        ];
    }

    private function pdf(array $s): string
    {
        // Match the approved quotation PDF visual family. Only the layout is
        // revised; every value comes from the same verified immutable snapshot.
        abort_unless(class_exists(\FPDF::class),503,'PDF rendering library unavailable.');
        $lang=\App\Support\AppLocale::normalize($s['locale']??'en');
        $t=static fn(string $source):string => self::label(\App\Support\AppLocale::text($source,$lang));
        $paymentQr=\App\Support\SwissPaymentQr::payload($s['payment_details']??null,$s['currency'],(int)$s['amount_due_at_issue_minor'],$s['number']);
        $compact=$paymentQr!==null;
        $pdf=new Sign2DigitalInvoicePdfCanvas('P','mm','A4');
        $pdf->SetTitle(self::label('Sign2Digital Invoice '.$s['number']));
        $pdf->SetAuthor('Sign2Digital');
        $pdf->SetAutoPageBreak(true,13.4056);
        // Flutter quotation: 38pt outer margins, 20pt inner card padding.
        $pageInset=13.4056;
        $cardInset=$compact?17:20.4611;
        $cardWidth=183.1888;
        $cardRight=$pageInset+$cardWidth;
        $innerRight=$cardRight-7.0555;
        $pdf->SetMargins($pageInset,$pageInset,$pageInset);
        $pdf->AddPage();

        // Sign2Digital quotation palette: primary #166282, ink #122536,
        // placeholder #8A9AA8 and light border #E4EAF0.
        $ink=[18,37,54];
        $grey=[138,154,168];
        $blue=[22,98,130];
        $pdf->SetDrawColor(228,234,240);
        $pdf->SetLineWidth(.3);

        $pdf->SetFont('Arial','B',18);
        $pdf->SetTextColor(...$ink);
        $logo=public_path('admin-assets/logo.png');
        if(is_file($logo)) {
            // Same PNG and 132x43pt box as Flutter's Quote PDF.
            $pdf->Image($logo,$cardInset,$compact?13.5:$cardInset,46.5667,15.1694,'PNG');
        } else {
            $pdf->SetXY($cardInset,$cardInset);
            $pdf->Cell(62,12,'Sign2Digital',0,0,'L');
        }
        $pdf->SetXY(129,$cardInset);
        $pdf->Cell($innerRight-129,8,$t('Invoice'),0,1,'R');
        $pdf->SetTextColor(...$grey);
        $pdf->SetFont('Arial','',12);
        $pdf->SetXY(125,$cardInset+11);
        $pdf->Cell($innerRight-125,6,self::label($s['number']),0,1,'R');

        $pdf->SetTextColor(...$ink);
        $pdf->SetXY($cardInset,$compact?30:40);
        $pdf->SetFont('Arial','B',10);
        $pdf->MultiCell(88,$compact?4.5:6,self::label($s['company_name']));
        $pdf->SetFont('Arial','',9);
        $pdf->SetTextColor(...$grey);
        if($s['company_address']) {
            $pdf->SetX($cardInset);
            $pdf->MultiCell(88,$compact?4:5,self::label($s['company_address'],450));
        }
        if($s['company_vat']) {
            $pdf->SetX($cardInset);
            $pdf->MultiCell(88,$compact?4:5,'VAT: '.self::label($s['company_vat']));
        }
        $companyEnd=$pdf->GetY();
        $billY=max($compact?42:57,$companyEnd+($compact?1:4));
        $pdf->SetXY($cardInset,$billY);
        $pdf->SetTextColor(...$ink);
        $pdf->SetFont('Arial','B',14);
        $pdf->Cell(85,$compact?6:7,$t('Bill To:'),0,1);
        $pdf->SetTextColor(...$grey);
        $pdf->SetFont('Arial','',11);
        $pdf->SetX($cardInset);
        $pdf->MultiCell(85,$compact?4.5:6,self::label($s['client_name']));
        if($s['billing_address']) {
            $pdf->SetX($cardInset);
            $pdf->MultiCell(85,$compact?4.5:5,self::label($s['billing_address'],400));
        }
        foreach([$s['client_email']??'',$s['job']??''] as $value){
            if(trim((string)$value)==='')continue;
            $pdf->SetX($cardInset);
            $pdf->MultiCell(85,$compact?4.5:5,self::label((string)$value,400));
        }
        $billEnd=$pdf->GetY();

        // Same date labels, date format and billed-party fields as the browser.
        $metaY=$billY;
        $dateGroupLeft=$innerRight-68;
        $date=static fn($value):string=>self::label(\Carbon\CarbonImmutable::parse($value)->locale($lang)->translatedFormat('j F Y'));
        foreach([
            [$t('Invoice date'),$date($s['invoice_date'])],
            [$t('Due date'),$date($s['due_date'])],
        ] as [$label,$value]) {
            $pdf->SetXY($dateGroupLeft,$metaY);
            $pdf->SetFont('Arial','B',10);
            $pdf->SetTextColor(...$ink);
            $pdf->Cell(30,$compact?4.5:6,$label,0,0,'R');
            $pdf->Cell(2.1167,$compact?4.5:6,'',0,0);
            $pdf->SetFont('Arial','',10);
            $pdf->SetTextColor(...$grey);
            $pdf->MultiCell(35.8833,$compact?4.5:6,$value,0,'R');
            $metaY=$pdf->GetY()+($compact?1:2.822);
        }
        $headerBottom=max($billEnd,$metaY)+($compact?2:8.4667);
        $pdf->SetDrawColor(228,234,240);
        $pdf->SetLineWidth(.247);
        $pdf->quotationCard($pageInset,$pageInset,$cardWidth,
            $headerBottom-$pageInset);
        $pdf->SetY($headerBottom+($compact?2:4.2333));

        // Quotation 4:1:2.2:2.2 table proportions across 38pt margins.
        $tableWidths=[77.95,19.49,42.87,42.8788];
        $tableHeader=function()use($pdf,$blue,$pageInset,$tableWidths,$t,$compact):void {
            $pdf->SetX($pageInset);
            $pdf->SetFillColor(...$blue);
            $pdf->SetTextColor(255,255,255);
            $pdf->SetFont('Arial','B',11);
            $pdf->Cell($tableWidths[0],$compact?7:10,$t('Description'),0,0,'L',true);
            $pdf->Cell($tableWidths[1],$compact?7:10,$t('Qty'),0,0,'R',true);
            $pdf->Cell($tableWidths[2],$compact?7:10,$t('Unit Price'),0,0,'R',true);
            $pdf->Cell($tableWidths[3],$compact?7:10,$t('Total'),0,1,'R',true);
        };
        $tableHeader();
        $pdf->SetTextColor(...$ink);
        $pdf->SetFont('Arial','',10);
        foreach($s['items'] as $item) {
            $pdf->SetTextColor(...$ink);
            $pdf->SetFont('Arial','',10);
            $description=self::label((string)$item['description'],1000);
            // FPDF Cell() does not wrap text. Measure each word to keep
            // every description inside its quotation-style Description column.
            $lines=[''];
            foreach(preg_split('/\s+/u',$description)?:[] as $word) {
                if($word==='')continue;
                $last=count($lines)-1;
                $candidate=$lines[$last]===''?$word:$lines[$last].' '.$word;
                if($pdf->GetStringWidth($candidate)<=$tableWidths[0]-4){
                    $lines[$last]=$candidate;
                }elseif($lines[$last]===''){
                    // A single long unbroken token must still fit its cell.
                    $chunk='';
                    foreach(str_split($word) as $char){
                        if($chunk!=='' && $pdf->GetStringWidth($chunk.$char)>$tableWidths[0]-4){
                            $lines[$last]=$chunk;
                            $lines[]='';
                            $last=count($lines)-1;
                            $chunk='';
                        }
                        $chunk.=$char;
                    }
                    $lines[$last]=$chunk;
                }else{
                    $lines[]=$word;
                }
            }
            $height=max($compact?7:9,count($lines)*5+($compact?2:4));
            if($pdf->GetY()+$height>270){$pdf->AddPage();$tableHeader();}
            $pdf->SetX($pageInset);
            $x=$pdf->GetX();$y=$pdf->GetY();
            $pdf->Cell($tableWidths[0],$height,'','B');
            $pdf->SetXY($x+2,$y+($compact?1:2));
            foreach($lines as $line){
                $pdf->Cell($tableWidths[0]-4,5,$line,0,2,'L');
            }
            $pdf->SetXY($x+$tableWidths[0],$y);
            $pdf->Cell($tableWidths[1],$height,(string)$item['quantity'],'B',0,'R');
            $pdf->Cell($tableWidths[2],$height,self::money((int)$item['unit_price_minor']),'B',0,'R');
            $pdf->Cell($tableWidths[3],$height,self::money((int)$item['total_minor']),'B',1,'R');
        }

        if($pdf->GetY()>220)$pdf->AddPage();
        $pdf->Ln($compact?2:9);
        $lines=[
            'Subtotal'=>self::money($s['subtotal_minor']),
            'VAT ('.rtrim(rtrim(number_format($s['vat_basis_points']/100,2,'.',''),'0'),'.').'%)'=>self::money($s['vat_minor']),
            'Total'=>self::money($s['total_minor']),
            'Deposit Paid'=>self::money($s['deposit_paid_minor']),
            ...(!empty($s['received_minor'])?['Amount Received'=>self::money($s['received_minor'])]:[]),
            'Amount Due'=>self::money($s['amount_due_at_issue_minor']),
        ];
        foreach($lines as $name=>$value) {
            $isTotal=in_array($name,['Total','Amount Due'],true);
            $rowHeight=$compact?5.2:9;
            if($pdf->GetY()+$rowHeight>275)$pdf->AddPage();
            $y=$pdf->GetY();
            if($isTotal){
                $pdf->SetFillColor(...$blue);
                $pdf->Rect($innerRight-77.0833,$y,80.0833,$rowHeight,'F');
            }
            $pdf->SetXY($innerRight-74.0833,$y);
            $pdf->SetTextColor(...($isTotal?[255,255,255]:$grey));
            $displayName=str_starts_with($name,'VAT (') ? $t('VAT').substr($name,3) : $t($name);
            // Fit translated labels within the existing row width.
            $fontSize=$isTotal?12:10;
            $pdf->SetFont('Arial',$isTotal?'B':'',$fontSize);
            while($pdf->GetStringWidth($displayName)>43 && $fontSize>7){
                --$fontSize;
                $pdf->SetFont('Arial',$isTotal?'B':'',$fontSize);
            }
            $pdf->Cell(43,$rowHeight,$displayName,0,0,'R');
            $pdf->SetTextColor(...($isTotal?[255,255,255]:$ink));
            $pdf->SetFont('Arial',$isTotal?'B':'',$isTotal?12:10);
            $pdf->Cell(31.0833,$rowHeight,$value,0,1,'R');
        }

        // Reserve signature ink and date above the payment strip, keeping
        // the original issue immutable and signing only a derivative.
        if($pdf->GetY()+24>275)$pdf->AddPage();
        $x=$pageInset;$w=48.6833;$dateX=$cardRight-$w;
        $y=max(28,$pdf->GetY()+19);
        $pdf->SetDrawColor(138,154,168);$pdf->SetLineWidth(.4);
        $pdf->Line($x,$y,$x+$w,$y);$pdf->Line($dateX,$y,$dateX+$w,$y);
        $pdf->SetFont('Arial','',10);$pdf->SetTextColor(...$grey);
        $pdf->SetXY($x,$y+1);$pdf->Cell($w,4,$t('Customer Signature'));
        $pdf->SetXY($dateX,$y+1);$pdf->Cell($w,4,$t('Date'));
        $pdf->SetSubject(sprintf('S2D-SIG-V1:%d:%.3f:%.3f:%.3f:%.3f',$pdf->PageNo(),$x,$y,$dateX,$w));
        $pdf->SetY($y+5);

        // Photos follow the signature, in three columns as on the customer page.
        $photos=$s['photos']??[];
        if($photos!==[]){
            $pdf->Ln(8);
            if($pdf->GetY()>235)$pdf->AddPage();
            $pdf->SetX($cardInset);
            $pdf->SetTextColor(...$ink);
            $pdf->SetFont('Arial','B',12);
            $pdf->Cell($cardWidth-14.1111,7,$t('Attached Photos'),0,1);
            $gap=2.82; $width=($cardWidth-14.1111-2*$gap)/3; $height=33.51;
            foreach(array_chunk($photos,3) as $row){
                if($pdf->GetY()+$height>270)$pdf->AddPage();
                $y=$pdf->GetY();
                foreach($row as $index=>$photo){
                    $file=$this->invoices->attachmentFile((int)$s['company_id'],(int)$s['invoice_id'],(int)$photo['id']);
                    abort_unless(hash_equals($photo['sha256'],hash('sha256',$file['bytes'])),409,'Invoice photo changed.');
                    $size=@getimagesizefromstring($file['bytes']);
                    abort_unless(is_array($size)&&$size[0]>0&&$size[1]>0,422,'Invalid invoice image.');
                    $scale=min($width/$size[0],$height/$size[1]);
                    $w=$size[0]*$scale; $h=$size[1]*$scale;
                    $tmp=tempnam(sys_get_temp_dir(),'s2d-inv-');
                    abort_unless($tmp!==false,503,'Unable to render invoice photo.');
                    try {
                        abort_unless(file_put_contents($tmp,$file['bytes'])===strlen($file['bytes']),503,'Unable to render invoice photo.');
                        $pdf->Image($tmp,$cardInset+$index*($width+$gap)+($width-$w)/2,$y+($height-$h)/2,$w,$h,$file['mime']==='image/png'?'PNG':'JPG');
                    } finally { @unlink($tmp); }
                }
                $pdf->SetY($y+$height+$gap);
            }
        }
        $pdf->Ln($compact?2:7.0556);

        // Same customer-facing order: notes, payment details, terms. The
        // bank-format detachable slip remains available separately.
        if($s['notes']) {
            $pdf->SetTextColor(...$ink);
            $pdf->SetX($pageInset);$pdf->SetFont('Arial','B',12);
            $pdf->Cell(172,7,$t('Notes'),0,1);
            $pdf->SetTextColor(...$grey);
            $pdf->SetFont('Arial','',10);
            $pdf->MultiCell(172,6,self::label($s['notes'],max(650,mb_strlen($s['notes']))));
            $pdf->Ln($compact?2:8);
        }
        if($paymentQr!==null)\App\Support\SwissPaymentQr::appendInlinePaymentDetails($pdf,$paymentQr,$lang,$pageInset,$cardWidth);
        {
            $pdf->SetTextColor(...$ink);
            $pdf->SetX($pageInset);$pdf->SetFont('Arial','B',12);
            $pdf->Cell($cardWidth,7,$t('General Terms & Conditions'),0,1);
            $pdf->SetTextColor(...$grey);
            $pdf->SetFont('Arial','',12);
            $terms=trim((string)$s['terms'])===''?\App\Support\AppLocale::text('No terms and conditions have been provided.',$lang):(string)$s['terms'];
            $pdf->MultiCell($cardWidth,5,self::label($terms,max(650,mb_strlen($terms))));
        }

        $bytes=$pdf->Output('S');
        abort_unless(is_string($bytes)&&str_starts_with($bytes,'%PDF-')
            &&str_contains(substr($bytes,-4096),'%%EOF'),503,
            'Issued invoice PDF generation failed.');
        return $bytes;
    }

    public function issue(Request $request, Company $company, int $invoice): array
    {
        $this->manager($request,$company);
        $request->validate(['confirm'=>['required','accepted']]);
        $newPath=null;
        try {
            $issue=DB::transaction(function()use($company,$request,$invoice,&$newPath){
                DB::table('companies')->where('id',$company->id)->lockForUpdate()->firstOrFail();
                $row=DB::table('service_invoices')->where('company_id',$company->id)
                    ->where('id',$invoice)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($row->status,['approved','sent'],true),409,
                    'Only approved invoices can be issued.');
                $prior=DB::table('service_invoice_issues')
                    ->where('company_id',$company->id)
                    ->where('service_invoice_id',$invoice)
                    ->where('revision',$row->revision)->first();
                if($prior)return $prior;
                // Record exactly one real issuance, atomically with the immutable PDF.
                app(\App\Services\M23BillingService::class)->recordIssue(
                    (int)$company->id,'invoice',(int)$invoice,$request->user()?->id);
                $snapshot=$this->snapshot($row,$company);
                $canonical=json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $bytes=$this->pdf($snapshot);
                $sha=hash('sha256',$bytes);
                $newPath='invoices/'.$company->id.'/'.$invoice.'/issued/'.
                    $row->revision.'/'.Str::uuid().'_'.$sha.'.pdf';
                abort_unless(Storage::disk('local')->put($newPath,$bytes),503,
                    'Unable to store immutable invoice PDF.');
                $id=DB::table('service_invoice_issues')->insertGetId([
                    'company_id'=>$company->id,'service_invoice_id'=>$invoice,
                    'revision'=>$row->revision,'private_path'=>$newPath,
                    'pdf_sha256'=>$sha,'snapshot_sha256'=>hash('sha256',$canonical),
                    'byte_size'=>strlen($bytes),'snapshot'=>$canonical,
                    'issued_by'=>$request->user()?->id,'created_at'=>now(),
                ]);
                DB::table('service_invoice_events')->insert([
                    'company_id'=>$company->id,'service_invoice_id'=>$invoice,
                    'actor_user_id'=>$request->user()?->id,'event_type'=>'pdf_issued',
                    'metadata'=>json_encode(['sha256'=>$sha,'revision'=>$row->revision]),
                    'created_at'=>now(),
                ]);
                return DB::table('service_invoice_issues')->where('id',$id)->firstOrFail();
            });
        }catch(\Throwable $e){
            if($newPath)Storage::disk('local')->delete($newPath);
            throw $e;
        }
        // Replays must verify both immutable artifacts before reporting success.
        $this->verifiedSnapshot($issue);
        $this->bytes($issue);
        return $this->issuePayload($issue);
    } 


    /** Verify the exact frozen source, independently of the PDF checksum. */
    private function verifiedSnapshot(object $issue): array
    {
        $canonical=(string)$issue->snapshot;
        abort_unless(hash_equals((string)$issue->snapshot_sha256,
            hash('sha256',$canonical)),409,'Issued invoice snapshot checksum mismatch.');
        $data=json_decode($canonical,true,512,JSON_THROW_ON_ERROR);
        abort_unless(is_array($data)
            && (int)($data['invoice_id']??0)===(int)$issue->service_invoice_id
            && (int)($data['company_id']??0)===(int)$issue->company_id
            && (int)($data['revision']??0)===(int)$issue->revision,
            409,'Issued invoice snapshot identity mismatch.');
        return $data;
    }

    private function issueRow(int $company, int $invoice): object
    {
        $row=$this->invoices->find($company,$invoice);
        abort_unless(in_array($row->status,['approved','sent'],true),409,
            'Invoice has not been approved.');
        $issue=DB::table('service_invoice_issues')->where('company_id',$company)
            ->where('service_invoice_id',$invoice)->where('revision',$row->revision)
            ->firstOrFail();
        $this->verifiedSnapshot($issue);
        return $issue;
    }

    private function issuePayload(object $row): array
    {
        $signed=$this->signedRow($row);
        return ['invoice_id'=>(int)$row->service_invoice_id,
            'revision'=>(int)$row->revision,'sha256'=>$signed?->signed_pdf_sha256??$row->pdf_sha256,
            'byte_size'=>(int)($signed?->byte_size??$row->byte_size),'issued_at'=>$row->created_at,
            'customer_signed_at'=>$signed?->signed_at,
            'filename'=>'Sign2Digital_Invoice_'.$row->service_invoice_id.'.pdf'];
    }

    public function document(int $company,int $invoice): array
    {
        return $this->issuePayload($this->issueRow($company,$invoice));
    }

    private function bytes(object $issue): string
    {
        $disk=Storage::disk('local');
        abort_unless($disk->exists($issue->private_path),503,
            'Issued invoice PDF unavailable.');
        $bytes=$disk->get($issue->private_path);
        abort_unless(is_string($bytes) && strlen($bytes)===(int)$issue->byte_size
            && hash_equals($issue->pdf_sha256,hash('sha256',$bytes)),409,
            'Issued invoice PDF integrity check failed.');
        return $bytes;
    }

    public function documentBytes(int $company,int $invoice): string
    {
        return $this->finalBytes($this->issueRow($company,$invoice));
    }

    private function linkFor(object $issue): array
    {
        $token=bin2hex(random_bytes(32));
        $expiry=now()->addDays(7);
        $id=DB::table('service_invoice_customer_links')->insertGetId([
            'company_id'=>$issue->company_id,'service_invoice_issue_id'=>$issue->id,
            'token_sha256'=>hash('sha256',$token),'expires_at'=>$expiry,
            'created_at'=>now(),
        ]);
        return ['link'=>route('invoices.customer',['token'=>$token,'lang'=>\App\Support\AppLocale::current()]),
            'expires_at'=>$expiry->toIso8601String(),'id'=>$id];
    }

    public function createLink(Request $request, Company $company,int $invoice): array
    {
        $this->manager($request,$company);
        $issue=$this->issueRow($company->id,$invoice);
        $link=$this->linkFor($issue);
        DB::table('service_invoice_events')->insert([
            'company_id'=>$company->id,'service_invoice_id'=>$invoice,
            'actor_user_id'=>$request->user()?->id,'event_type'=>'customer_link_created',
            'metadata'=>json_encode(['issue_sha256'=>$issue->pdf_sha256,
                'expires_at'=>$link['expires_at']]),'created_at'=>now(),
        ]);
        return ['secure_link'=>$link['link'],'expires_at'=>$link['expires_at'],
            'pdf_sha256'=>$issue->pdf_sha256,'delivered'=>false];
    }

    private function customerIssue(string $token): object
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$token)===1,404);
        $row=DB::table('service_invoice_customer_links as l')
            ->join('service_invoice_issues as d','d.id','=','l.service_invoice_issue_id')
            ->join('service_invoices as i','i.id','=','d.service_invoice_id')
            ->where('l.token_sha256',hash('sha256',$token))
            ->whereNull('l.revoked_at')->where('l.expires_at','>',now())
            ->whereColumn('l.company_id','d.company_id')
            ->whereColumn('d.company_id','i.company_id')
            ->whereIn('i.status',['approved','sent'])
            ->whereColumn('i.revision','d.revision')
            ->join('companies as c','c.id','=','d.company_id')->where('c.status','active')
            ->select('d.*','i.invoice_number')->first();
        abort_unless($row!==null,404);
        $this->verifiedSnapshot($row);
        return $row;
    }


    public function publicSummary(string $token): array
    {
        $issue=$this->customerIssue($token);
        $s=$this->verifiedSnapshot($issue);
        $signed=$this->signedRow($issue);
        // Only expose the fields frozen into the issued invoice; never render
        // mutable live invoice rows, internal storage paths or delivery metadata.
        $details=array_intersect_key($s,array_flip([
            'number','company_name','company_address','company_vat','client_name',
            'client_email','billing_address','invoice_date','due_date','currency',
            'iban','items','subtotal_minor','vat_minor','vat_basis_points',
            'total_minor','deposit_paid_minor','received_minor','amount_due_at_issue_minor',
            'terms','notes','job','job_reference',
        ]));
        $details['payment_details']=\App\Support\SwissPaymentQr::withFrozenDebtor($s['payment_details']??null,
            (string)($s['client_name']??''),(string)($s['billing_address']??''));
        // The signed and issued PDF remain immutable. Online payment uses the
        // current ledger balance to avoid requesting a previously paid amount.
        $current=$this->invoices->payload($this->invoices->find((int)$issue->company_id,(int)$issue->service_invoice_id));
        $details['current_amount_due_minor']=(int)$current['amount_due_minor'];
        $details['terms']=$s['terms']??'';
        $details['source_sha256']=$issue->pdf_sha256;
        $details['customer_signed_at']=$signed?->signed_at;
        $details['customer_signature_data']=null;
        $details['photos']=array_map(fn($photo)=>['id'=>(int)$photo['id']],$s['photos']??[]);
        if($signed){
            $ink=Storage::disk('local')->get($signed->signature_path);
            abort_unless(is_string($ink)&&hash_equals($signed->signature_sha256,hash('sha256',$ink)),409,'Customer signature integrity failed.');
            $details['customer_signature_data']='data:image/png;base64,'.base64_encode($ink);
        }
        return $details;
    }

    public function paymentSlip(string $token): \Illuminate\Http\Response
    {
        $issue=$this->customerIssue($token);
        $snapshot=$this->verifiedSnapshot($issue);
        $current=$this->invoices->payload($this->invoices->find((int)$issue->company_id,(int)$issue->service_invoice_id));
        return \App\Support\SwissPaymentQr::paymentPdfResponse(\App\Support\SwissPaymentQr::payload(
            \App\Support\SwissPaymentQr::withFrozenDebtor($snapshot['payment_details']??null,
                (string)($snapshot['client_name']??''),(string)($snapshot['billing_address']??'')),
            $snapshot['currency'],(int)$current['amount_due_minor'],$snapshot['number']));
    }

    public function customerPhoto(string $token,int $attachment): array
    {
        $issue=$this->customerIssue($token);
        $snapshot=$this->verifiedSnapshot($issue);
        $photo=collect($snapshot['photos']??[])->first(fn($item)=>(int)$item['id']===$attachment);
        abort_unless($photo!==null,404);
        $file=$this->invoices->attachmentFile((int)$issue->company_id,(int)$issue->service_invoice_id,$attachment);
        abort_unless(in_array($file['mime'],['image/jpeg','image/png'],true)
            &&hash_equals($photo['sha256'],hash('sha256',$file['bytes'])),409,'Invoice photo changed.');
        return $file;
    }

    public function customerPdf(string $token): array
    {
        $row=$this->customerIssue($token);
        return ['bytes'=>$this->finalBytes($row),'filename'=>'Invoice_'.
            preg_replace('/[^A-Za-z0-9_-]/','_', $row->invoice_number).'.pdf'];
    }

    private function signedRow(object $issue): ?object
    {
        $row=DB::table('service_invoice_customer_signatures')
            ->where('company_id',$issue->company_id)
            ->where('service_invoice_issue_id',$issue->id)
            ->where('service_invoice_id',$issue->service_invoice_id)->first();
        if($row)abort_unless(hash_equals($issue->pdf_sha256,$row->source_sha256),409,'Signed invoice source mismatch.');
        return $row;
    }

    private function finalBytes(object $issue): string
    {
        $original=$this->bytes($issue);
        $signed=$this->signedRow($issue);
        if(!$signed)return $original;
        $bytes=Storage::disk('local')->get($signed->signed_pdf_path);
        abort_unless(is_string($bytes)&&strlen($bytes)===(int)$signed->byte_size
            &&hash_equals($signed->signed_pdf_sha256,hash('sha256',$bytes)),409,'Signed invoice PDF integrity failed.');
        return $bytes;
    }

    /** Complete the exact frozen invoice once, with only the customer's fresh ink. */
    public function signCustomer(Request $request,string $token): void
    {
        $data=$request->validate([
            'sourceSha256'=>['required','string','size:64'],
            'consentAccepted'=>['required','accepted'],
            'method'=>['required',Rule::in(['draw','type','upload'])],
            'typedName'=>['nullable','string','max:255'],
            'signaturePngBase64'=>['required','string','max:410000'],
        ]);
        $png=base64_decode($data['signaturePngBase64'],true);
        abort_unless(is_string($png),422,'Invalid signature image.');
        try{SignedPdfService::validatePng($png);}
        catch(\InvalidArgumentException $e){abort(422,$e->getMessage());}
        $issue=$this->customerIssue($token);
        abort_unless(hash_equals($issue->pdf_sha256,$data['sourceSha256']),409,'Invoice version changed.');
        $paths=[];
        try {
            DB::transaction(function()use($request,$token,$data,$png,$issue,&$paths):void{
                DB::table('companies')->where('id',$issue->company_id)->lockForUpdate()->firstOrFail();
                $invoice=DB::table('service_invoices')->where('company_id',$issue->company_id)
                    ->where('id',$issue->service_invoice_id)->lockForUpdate()->firstOrFail();
                $current=$this->customerIssue($token);
                abort_unless((int)$current->id===(int)$issue->id,409);
                if($this->signedRow($current))return;
                $s=$this->verifiedSnapshot($current);
                if($data['method']==='type'){
                    abort_unless(mb_strtolower(trim((string)($data['typedName']??'')))===
                        mb_strtolower(trim((string)$s['client_name'])),422,'Enter the invoice customer name.');
                }
                $original=$this->bytes($current);
                $signedAt=now()->utc();
                $digest=hash('sha256',$png);
                $consent=hash('sha256',($s['terms']??'')."\n".$current->pdf_sha256);
                // Import every original page unchanged, then append verified
                // signature evidence. Never replace the unsigned issued artifact.
                $pdf=new \setasign\Fpdi\Fpdi();
                $count=$pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($original));
                $signatureService=app(SignedPdfService::class);
                $anchor=$signatureService->signatureAnchor($original,$count);
                for($i=1;$i<=$count;$i++){
                    $page=$pdf->importPage($i);$size=$pdf->getTemplateSize($page);
                    $pdf->AddPage($size['orientation'],[$size['width'],$size['height']]);
                    $pdf->useTemplate($page);
                    if($anchor!==null && $anchor['page']===$i){
                        $signatureService->stampCustomer($pdf,$anchor,['png'=>$png],$signedAt);
                    }
                }
                $pdf->AddPage('P','A4');
                $lang=\App\Support\AppLocale::normalize($s['locale']??'en');
                $t=static fn(string $label)=>self::label(\App\Support\AppLocale::text($label,$lang));
                $pdf->SetTextColor(18,37,54);
                $pdf->SetFont('Arial','B',15);
                $pdf->Cell(0,10,$t('Customer Signature'),0,1);
                $pdf->SetFont('Arial','',11);
                $pdf->MultiCell(0,7,$t('Invoice').' '.self::label($s['number']));
                $pdf->MultiCell(0,7,self::label($s['client_name']));
                $pdf->MultiCell(0,7,$t('Date').': '.$signedAt->format('d/m/Y H:i').' UTC');
                $pdf->MultiCell(0,6,$t('I have reviewed this invoice and accept its General Terms and Conditions. I agree to sign electronically.'));
                $pdf->Ln(8);
                $tmp=tempnam(sys_get_temp_dir(),'s2d-invoice-ink-');
                abort_unless($tmp!==false,503);
                try{
                    abort_unless(file_put_contents($tmp,$png)===strlen($png),503);
                    $size=getimagesizefromstring($png);$scale=min(75/$size[0],25/$size[1]);
                    $y=$pdf->GetY();$pdf->Image($tmp,10,$y,$size[0]*$scale,$size[1]*$scale,'PNG');
                    $pdf->SetY($y+30);
                }finally{@unlink($tmp);}
                $pdf->SetFont('Arial','',8);
                $pdf->MultiCell(0,5,'SHA-256: '.$current->pdf_sha256);
                $pdf->MultiCell(0,5,'Consent: '.$consent);
                $bytes=$pdf->Output('S');
                abort_unless(is_string($bytes)&&str_starts_with($bytes,'%PDF-'),503);
                $root='invoices/'.$current->company_id.'/'.$current->service_invoice_id.'/signed/'.Str::uuid();
                $disk=Storage::disk('local');
                $paths=[$root.'.png',$root.'.pdf'];
                abort_unless($disk->put($paths[0],$png)&&$disk->put($paths[1],$bytes),503);
                abort_unless(hash_equals($digest,hash('sha256',(string)$disk->get($paths[0])))&&
                    hash_equals(hash('sha256',$bytes),hash('sha256',(string)$disk->get($paths[1]))),503);
                DB::table('service_invoice_customer_signatures')->insert([
                    'company_id'=>$current->company_id,'service_invoice_id'=>$current->service_invoice_id,
                    'service_invoice_issue_id'=>$current->id,'source_sha256'=>$current->pdf_sha256,
                    'consent_reference'=>$consent,'method'=>$data['method'],'signature_sha256'=>$digest,
                    'signature_path'=>$paths[0],'signed_pdf_path'=>$paths[1],
                    'signed_pdf_sha256'=>hash('sha256',$bytes),'byte_size'=>strlen($bytes),
                    'signed_at'=>$signedAt,'ip_address'=>$request->ip(),
                    'user_agent'=>mb_substr((string)$request->userAgent(),0,500),
                ]);
                DB::table('service_invoices')->where('company_id',$current->company_id)
                    ->where('id',$current->service_invoice_id)->where('status','approved')
                    ->update(['status'=>'sent','sent_at'=>$signedAt,'updated_at'=>$signedAt]);
                DB::table('service_invoice_events')->insert([
                    'company_id'=>$current->company_id,'service_invoice_id'=>$current->service_invoice_id,
                    'event_type'=>'customer_signed','metadata'=>json_encode(['source_sha256'=>$current->pdf_sha256,
                        'signed_sha256'=>hash('sha256',$bytes),'consent_reference'=>$consent]),'created_at'=>$signedAt,
                ]);
                app(M20BusinessNotifications::class)->notifySignedInvoice((int)$current->service_invoice_id,(int)$current->company_id);
            });
        }catch(\Throwable $e){
            if($paths)Storage::disk('local')->delete($paths);
            throw $e;
        }
    }

    private function emailContent(Company $company, array $snapshot): array
    {
        $row=$this->invoices->find((int)$company->id,(int)$snapshot['invoice_id']);
        $detail=$this->invoices->detail((int)$company->id,(int)$snapshot['invoice_id']);
        $context=$snapshot['email_context']??InvoiceEmailContent::sourceContext($row,$snapshot['items']);
        // A job can be linked after issue without rewriting the archived PDF.
        if (empty($snapshot['job']) && !empty($detail['invoice']['job'])) {
            $snapshot['job']=$detail['invoice']['job'];
            $snapshot['job_reference']=$detail['invoice']['job_reference'];
        }
        $locale=\App\Support\AppLocale::normalize($snapshot['locale']??'en');
        $prefs=DB::table('company_document_preferences')->where('company_id',$company->id)->value('texts');
        $texts=json_decode($prefs??'{}',true)?:[];
        $template=(string)($texts['invoice_email_message']??'');
        if (trim($template)==='' || \App\Support\AppLocale::isLegacyInvoiceEmail($template)) {
            $template=\App\Support\AppLocale::invoiceDefaults($locale)['invoice_email_message'];
        }
        return InvoiceEmailContent::render($snapshot,$context,$template,(int)$detail['invoice']['amount_due_minor']);
    }

    public function emailPreview(Request $request,Company $company,int $invoice): array
    {
        $this->manager($request,$company);
        $row=$this->invoices->find((int)$company->id,$invoice);
        abort_unless(in_array($row->status,['approved','sent'],true),409,'Invoice has not been approved.');
        $issue=DB::table('service_invoice_issues')->where('company_id',$company->id)
            ->where('service_invoice_id',$invoice)->where('revision',$row->revision)->first();
        return $this->emailContent($company,$issue?$this->verifiedSnapshot($issue):$this->snapshot($row,$company));
    }

    public function send(Request $request, Company $company,int $invoice): array
    {
        $this->manager($request,$company);
        $data=$request->validate([
            'recipient_email'=>['required','email','max:255'],
            'mode'=>['required',Rule::in(['link','pdf'])],
            'request_key'=>['required','string','between:8,100',
                'regex:/^[A-Za-z0-9._-]+$/D'],
            'message'=>['nullable','string','max:8000'],
        ]);
        if(in_array((string)config('mail.default'),['log','array','null'],true)){
            abort(503,'Invoice email delivery is not configured.');
        }
        $issue=$this->issueRow($company->id,$invoice);
        $snapshot=$this->verifiedSnapshot($issue);
        abort_unless(strcasecmp(trim($data['recipient_email']),trim((string)$snapshot['client_email']))===0,
            422,'Send the signing request to the invoice customer.');
        $previous=DB::table('service_invoice_deliveries')
            ->where('company_id',$company->id)->where('request_key',$data['request_key'])->first();
        if($previous){
            abort_unless((int)$previous->service_invoice_id===$invoice
                && $previous->recipient_email===$data['recipient_email']
                && $previous->mode===$data['mode'],409,'Delivery request key conflict.');
            abort_unless($previous->status==='sent',409,
                'Delivery outcome is not confirmed; reconcile before retrying.');
            return ['delivered'=>true,'pdf_attached'=>$previous->mode==='pdf',
                'pdf_sha256'=>$this->signedRow($issue)?->signed_pdf_sha256??$issue->pdf_sha256,'replayed'=>true];
        }
        // Serialize delivery reservation. An HTTP timeout does not prove that
        // SMTP failed; a pending attempt must be reconciled before retrying.
        [$link,$id]=DB::transaction(function()use($company,$invoice,$issue,$data,$request){
            DB::table('service_invoices')->where('company_id',$company->id)
                ->where('id',$invoice)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('service_invoice_deliveries')->where('company_id',$company->id)
                ->where('service_invoice_id',$invoice)->where('status','pending')->exists(),
                409,'A previous invoice email is still pending. Check delivery history before retrying.');
            $link=$this->linkFor($issue);
            $id=DB::table('service_invoice_deliveries')->insertGetId([
                'company_id'=>$company->id,'service_invoice_id'=>$invoice,
                'service_invoice_issue_id'=>$issue->id,'customer_link_id'=>$link['id'],
                'actor_user_id'=>$request->user()?->id,
                'recipient_email'=>$data['recipient_email'],'mode'=>$data['mode'],
                'request_key'=>$data['request_key'],'status'=>'pending',
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            return [$link,$id];
        });
        $snapshot=$this->verifiedSnapshot($issue);
        $number=$snapshot['number'];
        $locale=\App\Support\AppLocale::normalize($snapshot['locale']??'en');
        $filename='Sign2Digital_Invoice_'.preg_replace('/[^A-Za-z0-9_-]/','_',$number).'.pdf';
        try {
            $email=$this->emailContent($company,$snapshot);
            if ($data['mode']==='pdf' && trim((string)($data['message']??''))==='') {
                $data['message']=$email['message'];
            }
            $attachment=$data['mode']==='pdf'?$this->finalBytes($issue):null;
            Mail::raw(\App\Support\AppLocale::email('invoice_body', [
                    'number'=>$number,'message'=>$data['message']??'',
                    'url'=>$link['link'],
                ],$locale),function($mail)use($data,$email,$attachment,$filename){
                    $mail->to($data['recipient_email'])
                        ->subject($email['subject']);
                    if($attachment!==null)$mail->attachData($attachment,$filename,
                        ['mime'=>'application/pdf']);
                });
        }catch(\Throwable $error){
            report($error);
            DB::table('service_invoice_deliveries')->where('id',$id)
                ->update(['status'=>'failed','updated_at'=>now()]);
            DB::table('service_invoice_customer_links')->where('id',$link['id'])
                ->update(['revoked_at'=>now()]);
            abort(502,'Invoice delivery was not confirmed.');
        }
        DB::transaction(function()use($company,$invoice,$id,$request,$issue,$data):void{
            DB::table('service_invoice_deliveries')->where('id',$id)
                ->update(['status'=>'sent','sent_at'=>now(),'updated_at'=>now()]);
            DB::table('service_invoices')->where('id',$invoice)
                ->where('company_id',$company->id)->where('status','approved')
                ->update(['status'=>'sent','sent_at'=>now(),'updated_at'=>now()]);
            DB::table('service_invoice_events')->insert([
                'company_id'=>$company->id,'service_invoice_id'=>$invoice,
                'actor_user_id'=>$request->user()?->id,'event_type'=>'email_submitted',
                'metadata'=>json_encode(['issue_sha256'=>$issue->pdf_sha256,
                    'mode'=>$data['mode'],'delivery_id'=>$id]),'created_at'=>now(),
            ]);
        });
        AuditLogger::record('invoices.sent',$request->user(),null,$company,[
            'invoice_id'=>$invoice,'delivery_id'=>$id,'mode'=>$data['mode']],$request);
        return ['delivered'=>true,'pdf_attached'=>$data['mode']==='pdf',
            'pdf_sha256'=>$this->signedRow($issue)?->signed_pdf_sha256??$issue->pdf_sha256,'replayed'=>false];
    }

    public function reconciliation(int $company,int $invoice): array
    {
        $detail=$this->invoices->detail($company,$invoice);
        $record=$detail['invoice'];
        $total=(int)$record['total_minor'];
        $deposits=(int)$record['deposit_paid_minor'];
        $paid=(int)$record['received_minor'];
        $balance=max(0,$total-$deposits-$paid);
        abort_unless($balance===(int)$record['amount_due_minor']
            && $deposits+$paid<=$total,409,'Invoice ledger mismatch.');
        $issue=DB::table('service_invoice_issues')->where('company_id',$company)
            ->where('service_invoice_id',$invoice)->orderByDesc('revision')->first();
        return ['total_minor'=>$total,'deposits_minor'=>$deposits,
            'payments_minor'=>$paid,'outstanding_minor'=>$balance,
            'issued_pdf_sha256'=>$issue?->pdf_sha256,
            'snapshot_outstanding_minor'=>$issue?
                (int)($this->verifiedSnapshot($issue)['amount_due_at_issue_minor']):null,
            'status'=>$record['status']];
    }
}
