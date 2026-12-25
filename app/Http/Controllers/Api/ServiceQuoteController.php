<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Company;
use App\Models\ServiceJob;
use App\Models\ServiceQuote;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ServiceQuoteController extends Controller
{
    private function company(Request $request): Company
    {
        $company = $request->attributes->get('company');
        abort_unless($company instanceof Company, 403);
        return $company;
    }

    public function nextNumber(Request $request): JsonResponse
    {
        $number = app(\App\Services\CompanyDocumentNumberService::class)
            ->preview((int)$this->company($request)->id, 'quote');
        return response()->json(['data' => [
            'company_id' => $this->company($request)->id,
            'number' => $number,
            'provisional' => true,
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function scoped(Request $request, int $id): ServiceQuote
    {
        return ServiceQuote::query()->where('company_id', $this->company($request)->id)
            ->with('items')->findOrFail($id);
    }

    private function payload(ServiceQuote $quote, bool $includePhotoData = true, bool $includeLogo = true): array
    {
        $quote->loadMissing('items');
        return [
            'id' => $quote->id,
            'company_id' => $quote->company_id,
            'client_id' => $quote->client_id,
            'job_id' => $quote->service_job_id,
            'reference_number' => $quote->reference_number,
            'quote_number' => $quote->custom_quote_number ?: $quote->reference_number,
            'client_name' => $quote->client_name,
            'client_email' => $quote->client_email ?? '',
            'client_phone' => $quote->client_phone ?? '',
            'billing_address' => $quote->billing_address ?? '',
            'quote_date' => $quote->quote_date?->format('Y-m-d'),
            'valid_until' => $quote->valid_until?->format('Y-m-d'),
            'currency' => $quote->currency,
            'vat_basis_points' => $quote->vat_basis_points,
            'vat_confirmed' => $quote->vat_confirmed ?? true,
            'deposit_basis_points' => $quote->deposit_basis_points,
            'deposit_fixed_minor' => $quote->deposit_fixed_minor,
            'terms' => $quote->terms ?? '',
            'special_instructions' => $quote->special_instructions ?? '',
            'logo_mode' => $quote->logo_mode ?? 'auto',
            ...($includeLogo ? ['document_logo' => \App\Support\DocumentLogo::quote($quote, $quote->company)] : []),
            'payment_details' => $quote->payment_details,
            'source_method' => $quote->source_method,
            'status' => $quote->status,
            'revision' => $quote->revision,
            'subtotal_minor' => $quote->subtotal_minor,
            'vat_minor' => $quote->vat_minor,
            'total_minor' => $quote->total_minor,
            'deposit_minor' => $quote->deposit_minor,
            'approved_pdf_available' => $quote->approved_pdf_sha256 !== null,
            'approved_at' => $quote->approved_at?->toIso8601String(),
            'sent_at' => $quote->sent_at?->toIso8601String(),
            'items' => $quote->items->map(fn ($item) => [
                'id' => $item->id,
                'position' => $item->position,
                'title' => $item->title,
                'description' => $item->description ?? '',
                'quantity' => $item->quantity,
                'dimensions' => $item->dimensions,
                'unit_price_minor' => $item->unit_price_minor,
                'other_fields' => $item->other_fields ?? [],
                'unresolved_fields' => $item->unresolved_fields ?? [],
                ...($includePhotoData ? ['photos' => $item->photoData()] : ['photo_paths' => $item->photo_paths ?? []]),
            ])->values(),
        ];
    }

    /**
     * Accept the exact customer document being authorized, not an arbitrary
     * later email attachment. It remains private and immutable after approval.
     */
    private function verifiedPdfUpload(Request $request): ?string
    {
        $uploaded = $request->file('file');
        if ($uploaded === null) {
            return null; // Legacy/admin approval can still send a secure link.
        }
        if (!$uploaded->isValid()) {
            throw ValidationException::withMessages([
                'file' => 'The selected quote PDF cannot be read.',
            ]);
        }
        $bytes = file_get_contents($uploaded->getRealPath());
        if (!is_string($bytes) || strlen($bytes) < 12 ||
            strlen($bytes) > 5*1024*1024 ||
            !str_starts_with($bytes, '%PDF-') ||
            !str_contains(substr($bytes, -4096), '%%EOF')) {
            throw ValidationException::withMessages([
                'file' => 'Provide a valid quote PDF under 5 MB.',
            ]);
        }
        return $bytes;
    }

    private function fields(Request $request): array
    {
        $data = $request->validate([
            'client_id' => ['nullable','integer','min:1'],
            'job_id' => ['nullable','integer','min:1'],
            'quote_number' => ['nullable','string','max:40','regex:~^[A-Za-z0-9][A-Za-z0-9 _./-]*$~'],
            'client_name' => ['nullable','string','max:255'],
            'client_email' => ['nullable','email','max:255'],
            'client_phone' => ['nullable','string','max:60'],
            'billing_address' => ['nullable','string','max:4000'],
            'expected_revision' => ['sometimes','integer','min:1'],
            'quote_date' => ['required','date_format:Y-m-d'],
            'valid_until' => ['nullable','date_format:Y-m-d','after_or_equal:quote_date'],
            'currency' => ['required', Rule::in(['CHF','EUR','GBP','USD','PKR'])],
            'vat_basis_points' => ['required','integer','between:0,10000'],
            'vat_confirmed' => ['sometimes','boolean'],
            'deposit_basis_points' => ['required','integer','between:0,10000'],
            'deposit_fixed_minor' => ['sometimes','nullable','integer','between:0,100000000000000'],
            'terms' => ['nullable','string','max:20000'],
            'special_instructions' => ['sometimes','nullable','string','max:12000'],
            'logo_mode' => ['sometimes', Rule::in(\App\Support\DocumentLogo::MODES)],
            'document_logo' => \App\Support\DocumentLogo::rule(),
            'source_method' => ['nullable',Rule::in(['text','voice','handwrittenPhoto','manual'])],
            'payment_details' => ['nullable','array:iban,accountHolder,street,buildingNumber,postalCode,city,country,paymentReference,raastPayload'],
            'payment_details.*' => ['nullable','string','max:512'],
            'items' => ['required','array','min:1','max:25'],
            'items.*.title' => ['required','string','max:255'],
            'items.*.description' => ['nullable','string','max:5000'],
            'items.*.quantity' => ['nullable','integer','between:1,100000'],
            'items.*.dimensions' => ['nullable','string','max:255'],
            'items.*.unit_price_minor' => ['nullable','integer','between:0,1000000000000'],
            'items.*.other_fields' => ['nullable','array','max:25'],
            'items.*.unresolved_fields' => ['nullable','array','max:25'],
            'items.*.unresolved_fields.*' => ['string','max:100'],
            'items.*.photos' => ['sometimes','array','max:12'],
            'items.*.photos.*' => ['required','string','max:341336'],
        ]);
        $companyId = $this->company($request)->id;
        // Server assigns all new numbers. Do not modify legacy custom numbers.
        unset($data['quote_number']);
        if (!empty($data['client_id'])) {
            $valid = Client::query()->where('company_id', $companyId)->whereKey($data['client_id'])->first();
            if (!$valid) throw ValidationException::withMessages(['client_id'=>'Choose a client in this company.']);
        }
        if (!empty($data['job_id'])) {
            $job = ServiceJob::query()->where('company_id', $companyId)->whereKey($data['job_id'])->first();
            if (!$job || $job->category === 'archived') {
                throw ValidationException::withMessages(['job_id'=>'Choose an active job in this company.']);
            }
            if (!empty($data['client_id']) && $job->client_id !== (int) $data['client_id']) {
                throw ValidationException::withMessages(['client_id'=>'Selected client must match the job.']);
            }
            $data['client_id'] = $job->client_id;
        }
        $data['client_name'] = trim((string)($data['client_name'] ?? ''));
        $data['terms'] = trim((string)($data['terms'] ?? ''));
        if (array_key_exists('special_instructions',$data)) {
            $instructions=trim((string)$data['special_instructions']);
            $data['special_instructions']=$instructions===''?null:$instructions;
        }
        $photoCount = 0;
        $photoBytes = 0;
        foreach ($data['items'] as &$item) {
            foreach ($item['photos'] ?? [] as $encoded) {
                $bytes = base64_decode($encoded, true);
                $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
                if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) ||
                    strlen($bytes) > 256000 || $info[0] > 2000 || $info[1] > 2000) {
                    throw ValidationException::withMessages(['items'=>'Use JPEG or PNG photos under 250 KB and 2000 pixels per side.']);
                }
                $photoCount++;
                $photoBytes += strlen($bytes);
            }
            if ($photoCount > 12 || $photoBytes > 1500000) {
                throw ValidationException::withMessages(['items'=>'A quotation supports up to 12 photos and 1.5 MB of images.']);
            }
            $item['title'] = trim($item['title']);
            $item['description'] = trim((string) ($item['description'] ?? ''));
            if ($item['title'] === '') {
                throw ValidationException::withMessages(['items'=>'Each work item requires a title.']);
            }
            $item['other_fields'] = $item['other_fields'] ?? [];
            $item['unresolved_fields'] = $item['unresolved_fields'] ?? [];
        }
        unset($item);
        return $data;
    }

    private function amounts(array $items, int $vatBp, int $depositBp, ?int $fixedDeposit = null): array
    {
        $sum = 0;
        foreach ($items as $item) {
            if (($item['quantity'] ?? null) === null || ($item['unit_price_minor'] ?? null) === null) {
                return ['subtotal_minor'=>null,'vat_minor'=>null,'total_minor'=>null,'deposit_minor'=>null];
            }
            $sum += (int)$item['quantity'] * (int)$item['unit_price_minor'];
            if ($sum > 100000000000000) {
                throw ValidationException::withMessages(['items'=>'Quote total is above the supported limit.']);
            }
        }
        $vat = intdiv($sum * $vatBp + 5000, 10000);
        $total = $sum + $vat;
        if ($fixedDeposit !== null && $fixedDeposit > $total) {
            throw ValidationException::withMessages(['deposit_fixed_minor'=>'Deposit cannot exceed the quotation total.']);
        }
        return [
            'subtotal_minor'=>$sum, 'vat_minor'=>$vat, 'total_minor'=>$total,
            'deposit_minor'=>$fixedDeposit ?? intdiv($total * $depositBp + 5000, 10000),
        ];
    }

    private function persist(Request $request, ?ServiceQuote $quote): ServiceQuote
    {
        $data = $this->fields($request);
        $company = $this->company($request);
        $items = $data['items'];
        unset($data['items']);
        $expectedRevision = $data['expected_revision'] ?? null;
        unset($data['expected_revision']);
        $data['service_job_id'] = $data['job_id'] ?? null;
        unset($data['job_id']);
        $data['vat_confirmed'] = $data['vat_confirmed'] ?? ($quote?->vat_confirmed ?? true);
        $fixedDeposit = array_key_exists('deposit_fixed_minor', $data)
            ? ($data['deposit_fixed_minor'] === null ? null : (int)$data['deposit_fixed_minor'])
            : ($quote?->deposit_fixed_minor === null ? null : (int)$quote->deposit_fixed_minor);
        $data['deposit_fixed_minor'] = $fixedDeposit;
        if ($fixedDeposit !== null) $data['deposit_basis_points'] = 0;
        $data = array_merge($data, $this->amounts($items,
            (int)$data['vat_basis_points'], (int)$data['deposit_basis_points'], $fixedDeposit));
        return DB::transaction(function () use ($request,$quote,$data,$items,$company,$expectedRevision): ServiceQuote {
            $settings=\App\Support\CompanyQrBilling::read((int)$company->id);
            if($quote===null){
                $data['payment_details']=\App\Support\CompanyQrBilling::payment($settings);
                if(($data['payment_details']['country']??null)==='PK' && $data['currency']!=='PKR')$data['payment_details']=null;
            }else{
                // Do not replace any historical payment account with live settings.
                unset($data['payment_details']);
            }
            if ($quote === null) {
                $data = array_merge($data, \App\Support\DocumentLogo::draft($company, isset($data['client_id']) ? (int)$data['client_id'] : null, $data));
                $number = app(\App\Services\CompanyDocumentNumberService::class)
                    ->next((int)$company->id,'quote');
                $quote = ServiceQuote::create(array_merge($data, [
                    'company_id'=>$company->id,
                    'created_by'=>$request->user()->id,'updated_by'=>$request->user()->id,
                    'reference_number'=>$number,
                    'status'=>'draft','revision'=>1,
                ]));
                $payment=\App\Support\SwissPaymentQr::withReference($quote->payment_details,'quote',(int)$quote->id);
                $payer=$quote->client_id?Client::query()->where('company_id',$company->id)->whereKey($quote->client_id)->first():null;
                $country=$payer?->country_iso_code;
                $quote->update(['payment_details'=>\App\Support\SwissPaymentQr::withDebtor($payment,\App\Support\CompanyQrBilling::payerName((string)$quote->client_name,$payer),(string)(trim((string)$quote->billing_address)!==''?$quote->billing_address:($payer?->address??'')),(string)$country)]);
                app(\App\Services\M23BillingService::class)->recordCreate(
                    (int)$company->id,'quote',(int)$quote->id,$request->user()->id);
            } else {
                // Lock and compare the latest revision inside this transaction;
                // two devices must never silently overwrite one another.
                $quote = ServiceQuote::query()
                    ->where('company_id',$company->id)
                    ->lockForUpdate()->findOrFail($quote->id);
                if ($expectedRevision !== null &&
                    (int)$quote->revision !== (int)$expectedRevision) {
                    abort(409, 'Quote was updated elsewhere. Reload before editing.');
                }
                abort_if($quote->status !== 'draft', 409,
                    'Approved, sent or archived quotes are immutable. Create a new draft.');
                if (array_key_exists('client_id',$data) && (int)$data['client_id'] !== (int)$quote->client_id && !array_key_exists('special_instructions',$data)) {
                    $data['special_instructions']=null;
                }
                $data = array_merge($data, \App\Support\DocumentLogo::draft($company,
                    array_key_exists('client_id',$data) ? (isset($data['client_id']) ? (int)$data['client_id'] : null) : ($quote->client_id ? (int)$quote->client_id : null), $data, $quote));
                // Immutable company, original author and reference remain server-owned.
                $quote->update(array_merge($data, [
                    'updated_by'=>$request->user()->id,'revision'=>$quote->revision + 1,
                ]));
                if($quote->payment_details){
                    $payer=$quote->client_id?Client::query()->where('company_id',$company->id)->whereKey($quote->client_id)->first():null;
                $country=$payer?->country_iso_code;
                    $quote->update(['payment_details'=>\App\Support\SwissPaymentQr::withDebtor($quote->payment_details,\App\Support\CompanyQrBilling::payerName((string)$quote->client_name,$payer),(string)(trim((string)$quote->billing_address)!==''?$quote->billing_address:($payer?->address??'')),(string)$country)]);
                }
                // Older clients do not send photo fields. Never silently discard attachments.
                if ($quote->items()->get()->contains(fn($row) => !empty($row->photo_paths)) &&
                    collect($items)->contains(fn($row) => !array_key_exists('photos', $row))) {
                    throw ValidationException::withMessages(['items'=>'Update the app before editing a quotation with photos.']);
                }
                $quote->items()->delete();
            }
            foreach ($items as $index=>$item) {
                $paths = [];
                foreach ($item['photos'] ?? [] as $encoded) {
                    $bytes = base64_decode($encoded, true);
                    $path = 'quotes/photos/'.$company->id.'/'.$quote->id.'/'.hash('sha256', $bytes);
                    // Immutable content-addressed photos also preserve historical revisions.
                    if (!Storage::disk('local')->exists($path) && !Storage::disk('local')->put($path, $bytes)) {
                        throw ValidationException::withMessages(['items'=>'A quotation photo could not be saved.']);
                    }
                    $paths[] = $path;
                }
                unset($item['photos']);
                $quote->items()->create(array_merge($item, ['position'=>$index+1, 'photo_paths'=>$paths]));
            }
            $snapshot = $this->payload($quote->fresh()->load('items'), false, false);
            $quote->revisions()->create([
                'revision'=>$quote->revision,'snapshot'=>$snapshot,
                'actor_user_id'=>$request->user()->id,'created_at'=>now(),
            ]);
            AuditLogger::record($quote->revision === 1
                ? 'mobile.quote.created' : 'mobile.quote.updated',
                $request->user(),$quote,$company,
                metadata:['revision'=>$quote->revision],request:$request);
            return $quote->fresh()->load('items');
        });
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q'=>['nullable','string','max:255'],
            'status'=>['nullable',Rule::in(['draft','approved','sent','archived'])],
            'client_id'=>['nullable','integer','min:1'],
            'job_id'=>['nullable','integer','min:1'],
            'page'=>['nullable','integer','min:1'],
            'per_page'=>['nullable','integer','min:1','max:100'],
        ]);
        $query = ServiceQuote::query()->where('company_id', $this->company($request)->id)
            ->with('items')->latest('id');
        if (!empty($filters['status'])) $query->where('status', $filters['status']);
        if (!empty($filters['client_id'])) $query->where('client_id',$filters['client_id']);
        if (!empty($filters['job_id'])) $query->where('service_job_id',$filters['job_id']);
        if (!empty($filters['q'])) {
            $q = trim($filters['q']);
            $query->where(fn($builder) => $builder
                ->where('reference_number','like','%'.$q.'%')
                ->orWhere('client_name','like','%'.$q.'%'));
        }
        $result = $query->paginate((int)($filters['per_page'] ?? 50));
        return response()->json(['data'=>[
            'quotes'=>$result->getCollection()->map(fn($q)=>$this->payload($q, true, false))->values(),
            'pagination'=>['page'=>$result->currentPage(),
                'last_page'=>$result->lastPage(),'total'=>$result->total()],
        ]]);
    }

    public function show(Request $request, int $quote): JsonResponse
    {
        return response()->json(['data'=>['quote'=>$this->payload($this->scoped($request,$quote))]]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data'=>['quote'=>$this->payload($this->persist($request,null))]], 201);
    }

    public function update(Request $request, int $quote): JsonResponse
    {
        return response()->json(['data'=>['quote'=>$this->payload(
            $this->persist($request,$this->scoped($request,$quote))
        )]]);
    }

    /** Generate the official review artifact from the saved, scoped revision.
     * Approval still freezes the exact reviewed bytes and checks revision.
     */
    public function reviewPdf(Request $request,int $quote)
    {
        $data=$request->validate(['revision'=>['required','integer','min:1'],'lang'=>['nullable','in:en,fr,de,it'],'business_signature_only'=>['sometimes','boolean']]);
        $item=$this->scoped($request,$quote);
        abort_unless((int)$item->revision===(int)$data['revision'],409,'Quote changed. Reload before approving.');
        $bytes=app(\App\Services\QuoteFinancialPdfService::class)->render($item,$this->company($request),$data['lang']??\App\Support\AppLocale::current(),
            (bool)($data['business_signature_only']??false));
        abort_if(strlen($bytes)>5*1024*1024,422,'The quote PDF exceeds 5 MB.');
        return response($bytes,200,['Content-Type'=>'application/pdf','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    public function approve(Request $request, int $quote): JsonResponse
    {
        // Backwards-compatible optional revision guard. Updated clients submit
        // the last revision they reviewed to avoid approving stale amounts.
        $input = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'file' => ['nullable','file','max:5120'],
            'expected_revision' => ['sometimes', 'integer', 'min:1'],
            'business_signature_only' => ['sometimes', 'boolean'],
        ]);
        $company = $this->company($request);
        $approvedPdf = $this->verifiedPdfUpload($request);
        $item = DB::transaction(function () use ($request, $quote, $company, $input, $approvedPdf): ServiceQuote {
            // Approval must re-read and lock the draft inside the transaction.
            // Otherwise an edit/approval race can approve unreviewed pricing.
            $item = ServiceQuote::query()
                ->where('company_id', $company->id)
                ->lockForUpdate()
                ->with('items')
                ->findOrFail($quote);
            if (isset($input['expected_revision']) &&
                (int) $item->revision !== (int) $input['expected_revision']) {
                abort(409, 'Quote was updated elsewhere. Reload before approving.');
            }
            abort_if($item->status !== 'draft', 409, 'Only a draft can be approved.');
            if ($item->client_name === '' || trim((string) $item->terms) === '' ||
                $item->items->isEmpty() || $item->total_minor === null) {
                throw ValidationException::withMessages([
                    'quote' => 'Complete client, terms and every price before approval.',
                ]);
            }
            if ($item->vat_confirmed === false && (int)$item->vat_basis_points !== 0) {
                throw ValidationException::withMessages(['vat_basis_points'=>'Confirm VAT before approval.']);
            }
            foreach ($item->items as $row) {
                if ($row->quantity === null || $row->unit_price_minor === null ||
                    $row->title === '' ||
                    ($row->dimensions !== null && trim($row->dimensions) === '') ||
                    !empty($row->unresolved_fields)) {
                    throw ValidationException::withMessages([
                        'items' => 'Resolve every field before approval.',
                    ]);
                }
            }
            // The new app workflow freezes business-signed bytes, never a
            // signing request. Existing legacy approvals remain unchanged.
            $finalPdf = $approvedPdf;
            if (!empty($input['business_signature_only'])) {
                $unsigned = $approvedPdf ?? app(\App\Services\QuoteFinancialPdfService::class)
                    ->render($item, $company, \App\Support\AppLocale::forRequest($request), true);
                $finalPdf = app(\App\Services\BusinessDocumentSignatureService::class)
                    ->stamp($unsigned, $request->user(), now()->utc());
            }
            app(\App\Services\M23BillingService::class)->recordIssue(
                (int)$company->id,'quote',(int)$item->id,$request->user()?->id);
            $item->update([
                'status' => 'approved', 'approved_at' => now(),
                'vat_confirmed' => true,
                'updated_by' => $request->user()->id,
                'revision' => $item->revision + 1,
            ]);
            if ($finalPdf !== null) {
                $sha = hash('sha256', $finalPdf);
                $path = 'quotes/approved/'.$company->id.'/'.$item->id.'/'.
                    $item->revision.'/'.$sha.'.pdf';
                // The local disk is storage/app/private, never the web root.
                if (!Storage::disk('local')->put($path, $finalPdf)) {
                    throw ValidationException::withMessages([
                        'file' => 'The approved PDF could not be stored privately.',
                    ]);
                }
                $item->update([
                    'approved_pdf_path' => $path,
                    'approved_pdf_sha256' => $sha,
                    'approved_pdf_revision' => $item->revision,
                ]);
            }
            $item->revisions()->create([
                'revision' => $item->revision,
                'snapshot' => array_merge($this->payload($item->fresh()->load('items'), false, false), [
                    'company_logo' => \App\Support\DocumentLogo::forDraft($item, $company),
                ]),
                'actor_user_id' => $request->user()->id,
                'created_at' => now(),
            ]);
            AuditLogger::record('mobile.quote.approved', $request->user(), $item,
                $company, request: $request);
            return $item->fresh()->load('items');
        });
        return response()->json(['data' => ['quote' => $this->payload($item)]]);
    }

    public function archive(Request $request, int $quote): JsonResponse
    {
        // A concurrent approval cannot overwrite a just-archived quote, or
        // leave a stale pre-approval status for the administrator to restore.
        $company = $this->company($request);
        DB::transaction(function () use ($request, $quote, $company): void {
            $item = ServiceQuote::query()->where('company_id', $company->id)
                ->lockForUpdate()->findOrFail($quote);
            abort_if($item->status === 'archived', 409);
            $item->update([
                'status_before_archive' => $item->status,
                'status' => 'archived',
                'archived_at' => now(),
                'link_version' => $item->link_version + 1,
                'updated_by' => $request->user()->id,
            ]);
            AuditLogger::record('mobile.quote.archived', $request->user(),
                $item, $company, request: $request);
        });
        return response()->json(['message' => 'Quote archived.']);
    }

    public function share(Request $request, int $quote): JsonResponse
    {
        $data = $request->validate([
            'method'=>['required',Rule::in(['email','secure_link'])],
            'recipient_email'=>['nullable','required_if:method,email','email','max:255'],
            'message'=>['nullable','string','max:2000'],
        ]);
        $item = $this->scoped($request,$quote);
        abort_unless(in_array($item->status,['approved','sent'],true),409,
            'Approve the quote before sharing it.');
        // Signed link expires after 7 days; no public raw ID enumeration.
        $link = URL::temporarySignedRoute('quotes.public',
            now()->addDays(7), ['quote'=>$item->id,'v'=>$item->link_version,'lang'=>\App\Support\AppLocale::current()]);
        if ($data['method'] === 'secure_link') {
            AuditLogger::record('mobile.quote.link_generated',$request->user(),$item,
                $this->company($request),request:$request);
            return response()->json(['data'=>['secure_link'=>$link,
                'expires_at'=>now()->addDays(7)->toIso8601String(),
                'delivered'=>false]]);
        }
        if (in_array((string) config('mail.default'), ['log','array','null'], true)) {
            return response()->json(['message'=>'Email delivery is not configured.'],503);
        }
        try {
            Mail::raw(\App\Support\AppLocale::email('quote_body',[
                    'number'=>$item->custom_quote_number ?: $item->reference_number,
                    'message'=>$data['message']??'','url'=>$link,
                ]),fn($mail)=>$mail->to($data['recipient_email'])->subject(
                    \App\Support\AppLocale::email('quote_subject',[
                        'number'=>$item->custom_quote_number ?: $item->reference_number])));
        } catch (\Throwable $error) {
            report($error);
            return response()->json(['message'=>'Unable to send the quote email.'],502);
        }
        $item->update(['status'=>'sent','sent_at'=>now(),'updated_by'=>$request->user()->id]);
        AuditLogger::record('mobile.quote.sent',$request->user(),$item,
            $this->company($request),metadata:['method'=>'email'],request:$request);
        return response()->json(['data'=>['delivered'=>true]]);
    }

    /**
     * The private, revision-bound document is the only authoritative PDF.
     * Missing files and modified files fail closed; never expose disk paths.
     */
    private function approvedPdfBytes(ServiceQuote $item): ?string
    {
        if (!$item->approved_pdf_path || !$item->approved_pdf_sha256 ||
            (int)$item->approved_pdf_revision !== (int)$item->revision) {
            return null;
        }
        $disk = Storage::disk('local');
        if (!$disk->exists($item->approved_pdf_path)) {
            report(new \RuntimeException('Approved quote PDF missing from private storage.'));
            abort(503, 'Approved PDF is unavailable.');
        }
        $bytes = $disk->get($item->approved_pdf_path);
        if (!is_string($bytes) ||
            !hash_equals((string)$item->approved_pdf_sha256, hash('sha256', $bytes))) {
            report(new \RuntimeException('Approved quote PDF digest mismatch.'));
            abort(503, 'Approved PDF integrity verification failed.');
        }
        return $bytes;
    }

    public function approvedPdf(Request $request, int $quote)
    {
        // Scoped to company and quotes.read. No customer/public access.
        $item = $this->scoped($request, $quote);
        abort_unless(in_array($item->status, ['approved','sent'], true), 409);
        $bytes = $this->approvedPdfBytes($item);
        abort_if($bytes === null, 409, 'This quote has no verified approved PDF.');
        $filename = 'Sign2Digital_Quote_'.
            preg_replace('/[^A-Za-z0-9_-]/', '_',
                $item->custom_quote_number ?: $item->reference_number).'.pdf';
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function shareEmailPdf(Request $request, int $quote): JsonResponse
    {
        $data = $request->validate([
            'recipient_email' => ['required','email','max:255'],
            'message' => ['nullable','string','max:2000'],
            // Kept for old M6 Flutter clients. These bytes are NOT emailed.
            'file' => ['nullable','file','max:5120'],
        ]);
        $item = $this->scoped($request, $quote);
        abort_unless(in_array($item->status, ['approved','sent'], true), 409,
            'Approve the quote before emailing a PDF.');

        // A later upload is never the attachment. Read the approval-bound copy.
        $bytes = $this->approvedPdfBytes($item);
        if ($bytes === null) {
            return response()->json([
                'message' => 'This quote has no verified approved PDF. Send the secure link instead.',
            ], 409);
        }
        // Keep legacy multipart clients compatible, but reject invalid inputs
        // instead of silently accepting an arbitrary document.
        if ($request->hasFile('file')) {
            $this->verifiedPdfUpload($request);
        }
        if (in_array((string) config('mail.default'), ['log','array','null'], true)) {
            return response()->json(['message'=>'Email delivery is not configured.'],503);
        }

        // Direct PDF delivery: no customer signing/view link in the message.
        $number = $item->custom_quote_number ?: $item->reference_number;
        $filename = 'Sign2Digital_Quote_'.preg_replace('/[^A-Za-z0-9_-]/','_', $number).'.pdf';
        try {
            $message = trim((string)($data['message'] ?? ''));
            if ($message === '') {
                $message = match (\App\Support\AppLocale::current()) {
                    'fr' => 'Veuillez trouver votre devis en pièce jointe.',
                    'de' => 'Anbei finden Sie Ihr Angebot.',
                    'it' => 'In allegato trova il preventivo.',
                    default => 'Please find your quotation attached.',
                };
            }
            Mail::raw($message,function ($mail) use ($data,$number,$bytes,$filename): void {
                    $mail->to($data['recipient_email'])
                        ->subject(\App\Support\AppLocale::email('quote_subject',['number'=>$number]))
                        ->attachData($bytes,$filename,['mime'=>'application/pdf']);
                });
        } catch (\Throwable $error) {
            report($error);
            return response()->json(['message'=>'Unable to send the approved PDF email.'],502);
        }
        // Don't revive a quote archived while the mail provider was processing.
        ServiceQuote::query()->whereKey($item->id)
            ->whereIn('status',['approved','sent'])
            ->update(['status'=>'sent','sent_at'=>now(),'updated_by'=>$request->user()->id]);
        AuditLogger::record('mobile.quote.sent',$request->user(),$item,
            $this->company($request), metadata:[
                'method'=>'email','pdf_attachment'=>true,
                'approved_pdf_sha256'=>$item->approved_pdf_sha256,
                'approved_pdf_revision'=>$item->approved_pdf_revision,
            ],request:$request);
        return response()->json(['data'=>[
            'delivered'=>true,'pdf_attached'=>true,
            'approved_pdf_sha256'=>$item->approved_pdf_sha256,
        ]]);
    }

    public function revisions(Request $request,int $quote): JsonResponse
    {
        $item=$this->scoped($request,$quote);
        return response()->json(['data'=>['revisions'=>$item->revisions()
            ->get(['revision','snapshot','created_at'])->toArray()]]);
    }

    public function publicPaymentSlip(Request $request,int $quote)
    {
        $item=ServiceQuote::query()->with('company')->findOrFail($quote);
        abort_unless(in_array($item->status,['approved','sent'],true) && $item->company?->status==='active'
            && (string)$request->query('v')===(string)$item->link_version,404);
        $raast=\App\Support\PakistanPaymentQr::payload($item->payment_details,$item->currency,(int)$item->deposit_minor);
        if($raast!==null)return \App\Support\PakistanPaymentQr::paymentPdfResponse($raast,(int)$item->deposit_minor,$item->custom_quote_number?:$item->reference_number);
        return \App\Support\SwissPaymentQr::paymentPdfResponse(\App\Support\SwissPaymentQr::payload(
            $item->payment_details,$item->currency,(int)$item->deposit_minor,$item->custom_quote_number?:$item->reference_number));
    }

    public function publicShow(Request $request, int $quote)
    {
        $item=ServiceQuote::query()->with(['items','company:id,name,address,email,phone_number,vat_number'])->findOrFail($quote);
        abort_unless(in_array($item->status,['approved','sent'],true),404);
        // Archive invalidates all previously issued URLs, including after restore.
        abort_unless((string)$request->query('v') === (string)$item->link_version,404);
        if (!$request->expectsJson()) {
            $expires=(int)$request->query('expires',0);
            $paymentSlipUrl=$expires>time()?URL::temporarySignedRoute('quotes.public.payment',
                \Illuminate\Support\Carbon::createFromTimestamp($expires),['quote'=>$item->id,'v'=>$item->link_version,'lang'=>\App\Support\AppLocale::current()]):null;
            return response()->view('public.quote',['quote'=>$item,'paymentSlipUrl'=>$paymentSlipUrl],200,
                ['Cache-Control'=>'no-store','X-Robots-Tag'=>'noindex']);
        }
        $data=$this->payload($item);
        unset($data['company_id'],$data['client_id'],$data['job_id'],
            $data['payment_details']);
        return response()->json(['data'=>['quote'=>$data]],200,
            ['Cache-Control'=>'no-store','X-Robots-Tag'=>'noindex']);
    }
}
