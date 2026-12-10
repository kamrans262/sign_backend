<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

final class DocumentPreferencesController
{
    private const TEXT_KEYS = [
        'quote_terms', 'quote_email_message', 'quote_short_message',
        'invoice_terms', 'invoice_email_message',
    ];

    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function show(Request $request): JsonResponse
    {
        $row = DB::table('company_document_preferences')->where('company_id', $request->attributes->get('company')->id)->first();
        $texts=json_decode($row?->texts ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (isset($texts['invoice_email_message']) && \App\Support\AppLocale::isLegacyInvoiceEmail($texts['invoice_email_message'])) unset($texts['invoice_email_message']);
        return $this->response([
            'pdf_style' => \App\Support\CompanyPdfStyle::normalize($row?->pdf_style),
            'vat_basis_points' => $row?->vat_basis_points === null ? null : (int) $row->vat_basis_points,
            'texts' => (object) $texts,
            'qr_billing' => \App\Support\CompanyQrBilling::read((int)$request->attributes->get('company')->id) ?? \App\Support\CompanyQrBilling::defaults($request->attributes->get('company')),
            'defaults' => \App\Support\AppLocale::invoiceDefaults(\App\Support\AppLocale::forRequest($request)),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        // Company-wide changes are reserved to the current active owner.
        $data = $request->validate([
            'pdf_style' => ['sometimes','required',\Illuminate\Validation\Rule::in(\App\Support\CompanyPdfStyle::OPTIONS)],
            'vat_basis_points' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'texts' => ['sometimes', 'array:'.implode(',', self::TEXT_KEYS)],
            'texts.*' => ['nullable', 'string', 'max:6000'],
            'qr_billing'=>['sometimes','array:enabled,iban,accountHolder,street,buildingNumber,postalCode,city,country,raastPayload'],
            'qr_billing.enabled'=>['required_with:qr_billing','boolean'],
            'qr_billing.iban'=>['nullable','string','max:48'],
            'qr_billing.accountHolder'=>['nullable','string','max:70'],
            'qr_billing.street'=>['nullable','string','max:70'],
            'qr_billing.buildingNumber'=>['nullable','string','max:16'],
            'qr_billing.postalCode'=>['nullable','string','max:16'],
            'qr_billing.city'=>['nullable','string','max:35'],
            'qr_billing.country'=>['nullable','string','size:2'],
            'qr_billing.raastPayload'=>['nullable','string','max:512'],
        ]);
        DB::transaction(function () use ($company, $request, $data): void {
            $locked = \App\Models\Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'active' && $locked->users()->where('users.id', $request->user()->id)
                ->wherePivot('status', 'active')->wherePivot('role', 'owner')->exists(), 403);
            $current = DB::table('company_document_preferences')->where('company_id', $company->id)->first();
            $texts = json_decode($current?->texts ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            foreach ($data['texts'] ?? [] as $key => $value) {
                if ($value === null || trim($value) === '') { unset($texts[$key]); continue; }
                preg_match_all('/\{([^{}]+)\}/u', $value, $matches);
                $allowed = match ($key) {
                    'quote_terms', 'invoice_terms' => ['client', 'date', 'amount'],
                    'quote_email_message', 'quote_short_message' => ['client', 'number', 'date', 'amount'],
                    'invoice_email_message' => ['client','number','date','amount','details','quotation','job','additional_items','items','amount_due','company'],
                };
                if (array_diff($matches[1], $allowed)) {
                    throw ValidationException::withMessages(['texts.'.$key => 'Unsupported template variable.']);
                }
                $texts[$key] = $value;
            }
            $qr = array_key_exists('qr_billing',$data) ? \App\Support\CompanyQrBilling::normalize($data['qr_billing']) : null;
            DB::table('company_document_preferences')->updateOrInsert(['company_id' => $company->id], [
                'pdf_style' => $data['pdf_style'] ?? \App\Support\CompanyPdfStyle::normalize($current?->pdf_style),
                'vat_basis_points' => array_key_exists('vat_basis_points', $data) ? $data['vat_basis_points'] : $current?->vat_basis_points,
                'texts' => json_encode((object) $texts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'qr_billing' => $qr!==null ? json_encode($qr,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE) : $current?->qr_billing,
            ]);
            if($qr!==null){
                $old=json_decode($current?->qr_billing??'null',true);
                if($old!==$qr)\App\Support\AuditLogger::record('company.qr_billing.updated',$request->user(),$locked,$locked,
                    ['enabled'=>$qr['enabled'],'account_changed'=>($old['iban']??null)!==$qr['iban'] || ($old['raastPayload']??null)!==($qr['raastPayload']??null)],$request);
            }
        });
        return $this->show($request);
    }

    public function pdfStylePreview(Request $request)
    {
        $data=$request->validate(['style'=>['required',\Illuminate\Validation\Rule::in(\App\Support\CompanyPdfStyle::OPTIONS)],'kind'=>['required','in:quote,invoice']]);
        $bytes=app(\App\Services\FinancialDocumentPdfSample::class)->render($data['style'],$data['kind'],\App\Support\AppLocale::forRequest($request));
        return response($bytes,200,['Content-Type'=>'application/pdf','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    private function signaturesFor(Request $request): \Illuminate\Database\Query\Builder
    {
        abort_unless($request->user()?->is_active, 403);
        return DB::table('user_signature_library')->where('user_id', $request->user()->id);
    }

    private function encryptedPng(Request $request): string
    {
        $data = $request->validate(['png' => ['required', 'string', 'max:1398104']]);
        $png = base64_decode($data['png'], true);
        $size = is_string($png) && strlen($png) <= 1048576 ? @getimagesizefromstring($png) : false;
        if (!$size || $size[2] !== IMAGETYPE_PNG || $size[0] < 10 || $size[1] < 10 ||
            $size[0] > 2048 || $size[1] > 2048) {
            throw ValidationException::withMessages(['png' => 'Invalid signature PNG.']);
        }
        return Crypt::encryptString(base64_encode($png));
    }

    private function lockMember(Request $request): void
    {
        $user = \App\Models\User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
        abort_unless($user->is_active, 403);
    }

    // Retain the original single-signature API for older mobile builds.
    // Its encrypted row mirrors the default; library rows are authoritative.
    private function syncDefault(Request $request): void
    {
        $row = $this->signaturesFor($request)->where('is_default', true)->first();
        if (!$row) {
            $row = $this->signaturesFor($request)->orderBy('id')->first();
            if ($row) {
                $this->signaturesFor($request)->where('id', $row->id)->update(['is_default' => true]);
            }
        }
        if ($row) {
            DB::table('user_saved_signatures')->updateOrInsert(
                ['user_id' => $request->user()->id], ['encrypted_png' => $row->encrypted_png]);
        } else {
            DB::table('user_saved_signatures')->where('user_id', $request->user()->id)->delete();
        }
    }

    public function signatures(Request $request): JsonResponse
    {
        $rows = $this->signaturesFor($request)->orderByDesc('is_default')->orderBy('id')->get();
        return $this->response(['signatures' => $rows->map(fn ($row) => [
            'id' => (int) $row->id, 'is_default' => (bool) $row->is_default,
            'png' => Crypt::decryptString($row->encrypted_png),
        ])->values()->all()]);
    }

    public function addSignature(Request $request): JsonResponse
    {
        $encrypted = $this->encryptedPng($request);
        DB::transaction(function () use ($request, $encrypted): void {
            $this->lockMember($request);
            $count = $this->signaturesFor($request)->count();
            if ($count >= 10) {
                throw ValidationException::withMessages(['png' => 'A maximum of 10 saved signatures is allowed.']);
            }
            DB::table('user_signature_library')->insert([
                'user_id' => $request->user()->id, 'encrypted_png' => $encrypted,
                'is_default' => $count === 0,
            ]);
            $this->syncDefault($request);
        });
        return $this->signatures($request);
    }

    public function makeDefault(Request $request, int $signature): JsonResponse
    {
        DB::transaction(function () use ($request, $signature): void {
            $this->lockMember($request);
            abort_unless($this->signaturesFor($request)->where('id', $signature)->exists(), 404);
            $this->signaturesFor($request)->update(['is_default' => false]);
            $this->signaturesFor($request)->where('id', $signature)->update(['is_default' => true]);
            $this->syncDefault($request);
        });
        return $this->signatures($request);
    }

    public function removeSignature(Request $request, int $signature): JsonResponse
    {
        DB::transaction(function () use ($request, $signature): void {
            $this->lockMember($request);
            abort_unless($this->signaturesFor($request)->where('id', $signature)->delete() === 1, 404);
            $this->syncDefault($request);
        });
        return $this->signatures($request);
    }

    public function signature(Request $request): JsonResponse
    {
        $row = $this->signaturesFor($request)->where('is_default', true)->first();
        return $this->response(['png' => $row ? Crypt::decryptString($row->encrypted_png) : null]);
    }

    public function saveSignature(Request $request): JsonResponse
    {
        $encrypted = $this->encryptedPng($request);
        DB::transaction(function () use ($request, $encrypted): void {
            $this->lockMember($request);
            $row = $this->signaturesFor($request)->where('is_default', true)->first();
            if ($row) {
                $this->signaturesFor($request)->where('id', $row->id)->update(['encrypted_png' => $encrypted]);
            } else {
                DB::table('user_signature_library')->insert([
                    'user_id' => $request->user()->id, 'encrypted_png' => $encrypted, 'is_default' => true,
                ]);
            }
            $this->syncDefault($request);
        });
        return $this->signature($request);
    }

    public function deleteSignature(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request): void {
            $this->lockMember($request);
            $this->signaturesFor($request)->where('is_default', true)->delete();
            $this->syncDefault($request);
        });
        return $this->signature($request);
    }
}
