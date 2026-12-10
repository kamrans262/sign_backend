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
    /** Only split a clearly structured postal address; never guess a postcode,
     * country or house number from arbitrary customer notes. */
    public static function structuredAddress(string $address,string $country): ?array
    {
        $country=strtoupper(trim($country));
        $lines=array_values(array_filter(array_map('trim',preg_split('/[\r\n,]+/u',$address)?:[]),fn($v)=>$v!==''));
        $countries=['CH'=>['ch','switzerland','suisse','schweiz','svizzera'],'LI'=>['li','liechtenstein']];
        // Explicit billing address country wins over the phone-prefix country.
        if(count($lines)===3){
            $explicit=null;
            foreach($countries as $code=>$aliases)if(in_array(mb_strtolower($lines[2]),$aliases,true))$explicit=$code;
            if($explicit===null)return null;
            $country=$explicit;
            array_pop($lines);
        }
        if(!in_array($country,['CH','LI'],true))return null;
        if(count($lines)!==2 || !preg_match('/^([0-9]{4})\s+([^\d]+)$/u',$lines[1],$place))return null;
        $street=$lines[0];$number='';
        if(preg_match('/^(.+?)\s+([0-9]+[A-Za-z]?(?:[-\/][0-9]+[A-Za-z]?)?)$/u',$street,$parts)){
            $street=$parts[1];$number=$parts[2];
        }elseif(preg_match('/^([0-9]+[A-Za-z]?)\s+(.+)$/u',$street,$parts)){
            $number=$parts[1];$street=$parts[2];
        }
        if($street===''||mb_strlen($street)>70||mb_strlen($number)>16||mb_strlen(trim($place[2]))>35)return null;
        return ['street'=>$street,'buildingNumber'=>$number,'postalCode'=>$place[1],'city'=>trim($place[2]),'country'=>$country];
    }
    /** Company is the billed party by default when a company is recorded;
     * respect an explicitly edited document billing name. */
    public static function payerName(string $documentName, ?object $client): string
    {
        $name=trim($documentName);
        $full=trim((string)($client->full_name??''));
        $company=trim((string)($client->company_name??''));
        if($company!=='' && ($name==='' || mb_strtolower($name)===mb_strtolower($full)))return $company;
        return $name!==''?$name:$full;
    }
    public static function defaults($company): array
    {
        $country=in_array($company->country_iso_code,['CH','LI','PK'],true)?$company->country_iso_code:'CH';
        $address=self::structuredAddress((string)($company->address??''),(string)$company->country_iso_code);
        return ['enabled'=>false,'iban'=>$company->iban??'','accountHolder'=>$company->name??'']+
            ($address??['street'=>'','buildingNumber'=>'','postalCode'=>'','city'=>'','country'=>$country]);
    }
    /** Restricted to the SIX Latin repertoire, and to characters the current
     * core PDF fonts can print verbatim. Do not silently transliterate a payee. */
    public static function printable(string $value): bool
    {
        if(preg_match('/^[\x{0020}-\x{007E}\x{00A0}-\x{017F}\x{0218}-\x{021B}\x{20AC}]*$/uD',$value)!==1)return false;
        $encoded=@iconv('UTF-8','Windows-1252',$value);
        return $encoded!==false && iconv('Windows-1252','UTF-8',$encoded)===$value;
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
        if($out['country']==='PK'){
            $out['raastPayload']=trim((string)($data['raastPayload']??''));
            // Pakistan merchant QR comes from the bank; never use an unrelated IBAN or address.
            foreach(['iban','street','buildingNumber','postalCode','city','accountHolder'] as $key)$out[$key]='';
            if(!$out['enabled'])return $out;
            $fields=PakistanPaymentQr::fields($out['raastPayload']);
            if($fields===null)throw ValidationException::withMessages(['qr_billing.raastPayload'=>'Use a valid, bank-issued, amount-free static Raast merchant QR.']);
            $out['accountHolder']=$fields['59'];
            $out['city']=$fields['60'];
            return $out;
        }
        if(!$out['enabled'])return $out;
        $iban=$out['iban'];
        $valid=preg_match('/^(CH|LI)[0-9]{2}[0-9]{5}[A-Z0-9]{12}$/D',$iban);
        $mod=0;
        if($valid)foreach(str_split(substr($iban,4).substr($iban,0,4)) as $c)foreach(str_split(ctype_alpha($c)?(string)(ord($c)-55):$c) as $d)$mod=($mod*10+(int)$d)%97;
        if(!$valid || $mod!==1)throw ValidationException::withMessages(['qr_billing.iban'=>'Enter a valid Swiss or Liechtenstein IBAN.']);
        // QR-IBAN references are assigned to the saved document, never to a settings record.
        foreach(['accountHolder','street','postalCode','city','country'] as $key)if($out[$key]==='')throw ValidationException::withMessages(['qr_billing.'.$key=>'This field is required.']);
        if(!in_array($out['country'],['CH','LI'],true))throw ValidationException::withMessages(['qr_billing.country'=>'Choose CH or LI.']);
        foreach(['accountHolder'=>70,'street'=>70,'buildingNumber'=>16,'postalCode'=>16,'city'=>35] as $key=>$max){
            if(mb_strlen($out[$key])>$max)throw ValidationException::withMessages(['qr_billing.'.$key=>'Field is too long.']);
            if(!self::printable($out[$key]))throw ValidationException::withMessages(['qr_billing.'.$key=>'Use supported Latin characters and a straight apostrophe.']);
        }
        return $out;
    }
    public static function payment(?array $settings): ?array
    {
        if(empty($settings['enabled']))return null;
        $payment=$settings;unset($payment['enabled']);
        return $payment+['paymentReference'=>''];
    }
}
