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
        return $this->response([
            'vat_basis_points' => $row?->vat_basis_points === null ? null : (int) $row->vat_basis_points,
            'texts' => (object) json_decode($row?->texts ?? '{}', true, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        // Company-wide changes are reserved to the current active owner.
        $data = $request->validate([
            'vat_basis_points' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'texts' => ['sometimes', 'array:'.implode(',', self::TEXT_KEYS)],
            'texts.*' => ['nullable', 'string', 'max:6000'],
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
                    'quote_email_message', 'quote_short_message', 'invoice_email_message' => ['client', 'number', 'date', 'amount'],
                };
                if (array_diff($matches[1], $allowed)) {
                    throw ValidationException::withMessages(['texts.'.$key => 'Unsupported template variable.']);
                }
                $texts[$key] = $value;
            }
            DB::table('company_document_preferences')->updateOrInsert(['company_id' => $company->id], [
                'vat_basis_points' => array_key_exists('vat_basis_points', $data) ? $data['vat_basis_points'] : $current?->vat_basis_points,
                'texts' => json_encode((object) $texts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        });
        return $this->show($request);
    }

    public function signature(Request $request): JsonResponse
    {
        $row = DB::table('user_saved_signatures')->where('user_id', $request->user()->id)->first();
        return $this->response(['png' => $row ? Crypt::decryptString($row->encrypted_png) : null]);
    }

    public function saveSignature(Request $request): JsonResponse
    {
        $data = $request->validate(['png' => ['required', 'string', 'max:1398104']]);
        $png = base64_decode($data['png'], true);
        $size = is_string($png) && strlen($png) <= 1048576 ? @getimagesizefromstring($png) : false;
        if (!$size || $size[2] !== IMAGETYPE_PNG || $size[0] < 10 || $size[1] < 10 ||
            $size[0] > 2048 || $size[1] > 2048) {
            throw ValidationException::withMessages(['png' => 'Invalid signature PNG.']);
        }
        // Storage is separate from document signature evidence; no document is signed here.
        DB::transaction(function () use ($request, $png): void {
            $user = \App\Models\User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->is_active, 403);
            DB::table('user_saved_signatures')->updateOrInsert(['user_id' => $user->id], [
                'encrypted_png' => Crypt::encryptString(base64_encode($png)),
            ]);
        });
        return $this->signature($request);
    }

    public function deleteSignature(Request $request): JsonResponse
    {
        DB::table('user_saved_signatures')->where('user_id', $request->user()->id)->delete();
        return $this->response(['png' => null]);
    }
}
