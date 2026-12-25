<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Apply the actor's saved, encrypted default business signature to the
 * EXISTING document signature/date area. No customer link or extra page.
 * The caller freezes the returned bytes once, with its normal SHA-256 audit.
 */
final class BusinessDocumentSignatureService
{
    public function stamp(string $source, ?User $actor, ?\DateTimeInterface $signedAt = null): string
    {
        abort_unless($actor !== null && $actor->is_active, 403);
        $encrypted = DB::table('user_signature_library')
            ->where('user_id', $actor->id)->where('is_default', true)
            ->value('encrypted_png');
        abort_unless(is_string($encrypted) && $encrypted !== '', 422,
            'Save a business signature in Profile before sending.');
        try {
            $png = base64_decode(Crypt::decryptString($encrypted), true);
            if (!is_string($png)) throw new \InvalidArgumentException('Invalid signature');
            SignedPdfService::validatePng($png);
        } catch (\Throwable $error) {
            abort(422, 'The saved business signature is invalid. Replace it in Profile.');
        }

        abort_unless(strlen($source) <= 5 * 1024 * 1024 &&
            str_starts_with($source, '%PDF-'), 422, 'Invalid approved document PDF.');
        $pdf = new Fpdi();
        $pdf->SetAutoPageBreak(false);
        $pages = $pdf->setSourceFile(StreamReader::createByString($source));
        abort_unless($pages > 0 && $pages <= 100, 422, 'Unsupported document page count.');
        $signer = app(SignedPdfService::class);
        $anchor = $signer->signatureAnchor($source, $pages);
        abort_unless($anchor !== null, 422, 'The PDF has no supported signature area.');
        $date = $signedAt ?? now()->utc();
        for ($index = 1; $index <= $pages; $index++) {
            $template = $pdf->importPage($index);
            $size = $pdf->getTemplateSize($template);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($template, 0, 0, $size['width'], $size['height'], true);
            if ($index === $anchor['page']) {
                $signer->stampCustomer($pdf, $anchor, ['png' => $png], $date);
            }
        }
        $result = $pdf->Output('S');
        abort_unless(is_string($result) && str_starts_with($result, '%PDF-') &&
            str_contains(substr($result, -4096), '%%EOF'), 503,
            'Unable to generate the business-signed PDF.');
        return $result;
    }
}
