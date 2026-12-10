<?php
namespace App\Services;

/** FPDI is already installed and is a supported Sprain FpdfOutput target.
 * Local temp-file fallback avoids requiring allow_url_fopen on shared hosting. */
class SwissQrPdfCanvas extends \setasign\Fpdi\Fpdi
{
    public function MemImage(string $bytes,float $x,float $y,float $w,float $h): void
    {
        $file=tempnam(sys_get_temp_dir(),'s2d-qr-');
        if($file===false)throw new \RuntimeException('Cannot allocate QR image.');
        try{
            if(file_put_contents($file,$bytes)!==strlen($bytes))throw new \RuntimeException('Cannot render QR image.');
            $this->Image($file,$x,$y,$w,$h,'PNG');
        }finally{@unlink($file);}
    }
}
