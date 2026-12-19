<?php

namespace App\Support;

use App\Models\Client;
use App\Models\Company;
use App\Models\ServiceQuote;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Logo choices never change the issuing company or payment identity. */
final class DocumentLogo
{
    public const MODES = ['auto', 'company', 'custom'];
    public const MAX_DATA_LENGTH = 524288;

    public static function rule(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:'.self::MAX_DATA_LENGTH,
            function ($attribute, $value, $fail): void {
                if ($value !== null && !CompanyDocumentLogo::decode($value)) {
                    $fail('Choose a valid PNG or JPEG logo.');
                }
            }];
    }

    // On every draft save, record the actual image to bind review and approval
    // to the same branding. Null mode is reserved for pre-migration records.
    public static function draft(Company $company, ?int $clientId, array $fields, ?object $prior = null): array
    {
        $sameClient = $prior !== null && (int)$prior->company_id === (int)$company->id && (int)$prior->client_id === (int)$clientId;
        $mode = $fields['logo_mode'] ?? ($sameClient ? $prior->logo_mode ?? 'auto' : 'auto');
        $custom = $fields['document_logo'] ?? ($sameClient && ($prior->logo_mode ?? null) === 'custom' ? $prior->document_logo : null);
        if ($mode === 'custom') {
            if (!is_string($custom) || strlen($custom) > self::MAX_DATA_LENGTH || !CompanyDocumentLogo::decode($custom)) {
                throw ValidationException::withMessages(['document_logo'=>'Choose a valid custom PNG or JPEG logo.']);
            }
            $logo = $custom;
        } else {
            $logo = self::resolve($company, $clientId, $mode);
        }
        return ['logo_mode'=>$mode, 'document_logo'=>$logo];
    }

    private static function resolve(Company $company, ?int $clientId, string $mode = 'auto'): ?string
    {
        if ($mode === 'auto' && $clientId !== null) {
            $logo = Client::query()->where('company_id', $company->id)->whereKey($clientId)->value('logo_data');
            if (CompanyDocumentLogo::decode($logo)) return $logo;
        }
        return CompanyDocumentLogo::capture($company);
    }

    public static function forDraft(object $record, Company $company): ?string
    {
        // A captured null also matters: do not silently change a reviewed draft.
        if (($record->logo_mode ?? null) !== null) {
            $logo = $record->document_logo ?? null;
            return CompanyDocumentLogo::decode($logo) ? $logo : null;
        }
        return self::resolve($company, isset($record->client_id) ? (int)$record->client_id : null);
    }

    public static function quote(ServiceQuote $quote, Company $company): ?string
    {
        if (in_array($quote->status, ['approved','sent'], true) || $quote->approved_at !== null) {
            return CompanyDocumentLogo::forApprovedQuote($quote);
        }
        return self::forDraft($quote, $company);
    }

    public static function invoice(object $row, Company $company): ?string
    {
        if ($row->status === 'draft') return self::forDraft($row, $company);
        $raw = DB::table('service_invoice_issues')->where('company_id', $company->id)
            ->where('service_invoice_id', $row->id)->where('revision', $row->revision)->value('snapshot');
        // Approval and issue are separate steps; before issuance the reviewed
        // draft branding remains authoritative.
        if ($raw === null && ($row->status === 'approved' || $row->status === 'sent')) return self::forDraft($row, $company);
        $snapshot = is_string($raw) ? json_decode($raw, true) : null;
        $logo = $snapshot['company_logo'] ?? null;
        return CompanyDocumentLogo::decode($logo) ? $logo : null;
    }
}
