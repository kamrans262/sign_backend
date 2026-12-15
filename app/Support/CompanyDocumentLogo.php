<?php

namespace App\Support;

use App\Models\Company;
use App\Models\ServiceQuote;
use Illuminate\Support\Facades\Storage;

/** Raster-only business branding. Never serve the private storage path or active SVG. */
final class CompanyDocumentLogo
{
    private const MAX_BYTES = 2097152;

    public static function capture(?Company $company): ?string
    {
        $path = $company?->logo_path;
        if (!$company || !is_string($path) ||
            !preg_match('#^company-private/'.(int)$company->id.'/logo-[A-Za-z0-9_-]+\.(png|jpe?g)$#iD', $path)) {
            return null;
        }
        try {
            $disk = Storage::disk('local');
            if (!$disk->exists($path) || $disk->size($path) > self::MAX_BYTES) return null;
            $bytes = $disk->get($path);
            $image = is_string($bytes) ? self::inspect($bytes) : null;
            if (!$image) return null;
            return 'data:'.$image['mime'].';base64,'.base64_encode($bytes);
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    private static function inspect(string $bytes): ?array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) return null;
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) ||
            $info[0] < 1 || $info[1] < 1 || $info[0] > 4096 || $info[1] > 4096 ||
            $info[0] * $info[1] > 8000000) return null;
        return ['bytes'=>$bytes, 'width'=>$info[0], 'height'=>$info[1],
            'mime'=>$info[2] === IMAGETYPE_PNG ? 'image/png' : 'image/jpeg'];
    }

    public static function decode(mixed $value): ?array
    {
        if (!is_string($value) || strlen($value) > 2800000 ||
            !preg_match('#^data:(image/png|image/jpeg);base64,#D', $value, $match)) return null;
        $bytes = base64_decode(substr($value, strlen($match[0])), true);
        $image = $bytes === false ? null : self::inspect($bytes);
        return $image && $image['mime'] === $match[1] ? $image : null;
    }

    public static function forApprovedQuote(ServiceQuote $quote): ?string
    {
        $revision = $quote->approved_pdf_revision ?? $quote->revision;
        $snapshot = $quote->revisions()->where('revision', $revision)->first()?->snapshot;
        $logo = is_array($snapshot) ? ($snapshot['company_logo'] ?? null) : null;
        return self::decode($logo) ? $logo : null;
    }
}
