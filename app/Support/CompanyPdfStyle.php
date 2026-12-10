<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Stable IDs, shared across quote/invoice rendering; never change an issued PDF. */
final class CompanyPdfStyle
{
    public const OPTIONS=['default','modern','minimal','executive'];
    public static function normalize(?string $id): string
    {
        return in_array($id,self::OPTIONS,true)?$id:'default';
    }
    public static function read(int $company): string
    {
        return self::normalize(DB::table('company_document_preferences')->where('company_id',$company)->value('pdf_style'));
    }
    public static function palette(string $id): array
    {
        return match(self::normalize($id)){
            'modern'=>['accent'=>[29,70,124],'ink'=>[23,38,61],'muted'=>[91,108,130],'pale'=>[238,244,252],'rule'=>[213,225,241],'header'=>[29,70,124],'headerText'=>[255,255,255]],
            'minimal'=>['accent'=>[21,100,91],'ink'=>[25,42,41],'muted'=>[87,107,103],'pale'=>[239,247,244],'rule'=>[219,233,228],'header'=>[239,247,244],'headerText'=>[25,42,41]],
            'executive'=>['accent'=>[129,93,40],'ink'=>[31,37,45],'muted'=>[99,99,102],'pale'=>[248,244,234],'rule'=>[230,222,205],'header'=>[31,37,45],'headerText'=>[255,255,255]],
            default=>['accent'=>[22,98,130],'ink'=>[18,37,54],'muted'=>[102,112,133],'pale'=>[255,255,255],'rule'=>[228,234,240],'header'=>[22,98,130],'headerText'=>[255,255,255]],
        };
    }
}
