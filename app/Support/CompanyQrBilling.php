<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CompanyQrBilling
{
    public static function read(int $company): ?array
    {
        $raw=DB::table('company_document_preferences')->where('company_id',$company)->value('qr_billing');
        return $raw===null?null:json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
    }
    public static function defaults($company): array
    {
        return ['enabled'=>false,'iban'=>$company->iban??'','accountHolder'=>$company->name??'',
            'street'=>'','buildingNumber'=>'','postalCode'=>'','city'=>'','country'=>in_array($company->country_iso_code,['CH','LI'],true)?$company->country_iso_code:'CH'];
    }
    public static function normalize(array $data): array
    {
        $out=['enabled'=>(bool)($data['enabled']??false)];
        foreach(['iban','accountHolder','street','buildingNumber','postalCode','city','country'] as $key){
            $out[$key]=trim((string)($data[$key]??''));
            if(preg_match('/[\x00-\x1f\x7f]/u',$out[$key]))throw ValidationException::withMessages(['qr_billing.'.$key=>'Use a single line.']);
        }
        $out['iban']=strtoupper(preg_replace('/\s+/u','',$out['iban']));
        $out['country']=strtoupper($out['country']);
        if(!$out['enabled'])return $out;
        $iban=$out['iban'];
        $valid=preg_match('/^(CH|LI)[0-9]{2}[0-9]{5}[A-Z0-9]{12}$/D',$iban);
        $mod=0;
        if($valid)foreach(str_split(substr($iban,4).substr($iban,0,4)) as $c)foreach(str_split(ctype_alpha($c)?(string)(ord($c)-55):$c) as $d)$mod=($mod*10+(int)$d)%97;
        if(!$valid || $mod!==1)throw ValidationException::withMessages(['qr_billing.iban'=>'Enter a valid Swiss or Liechtenstein IBAN.']);
        $iid=(int)substr($iban,4,5);
        if($iid>=30000 && $iid<=31999)throw ValidationException::withMessages(['qr_billing.iban'=>'QR-IBAN requires a bank-approved QR reference configuration. Use a standard IBAN for now.']);
        foreach(['accountHolder','street','postalCode','city','country'] as $key)if($out[$key]==='')throw ValidationException::withMessages(['qr_billing.'.$key=>'This field is required.']);
        if(!in_array($out['country'],['CH','LI'],true))throw ValidationException::withMessages(['qr_billing.country'=>'Choose CH or LI.']);
        return $out;
    }
    public static function payment(?array $settings): ?array
    {
        if(empty($settings['enabled']))return null;
        $payment=$settings;unset($payment['enabled']);
        return $payment+['paymentReference'=>''];
    }
}
