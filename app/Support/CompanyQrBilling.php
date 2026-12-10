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
    /** ISO 3166-1 alpha-2 debtor countries; creditor settings remain CH/LI. */
    public static function validDebtorCountry(string $country): bool
    {
        return in_array($country,explode(' ','AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW'),true);
    }

    /** Parse common explicit billing formats, not arbitrary notes. */
    public static function structuredAddress(string $address,string $country): ?array
    {
        $country=strtoupper(trim($country));
        $lines=array_values(array_filter(array_map('trim',preg_split('/[\r\n,;]+/u',$address)?:[]),fn($v)=>$v!==''));
        $aliases=['switzerland'=>'CH','suisse'=>'CH','schweiz'=>'CH','svizzera'=>'CH','liechtenstein'=>'LI',
            'france'=>'FR','germany'=>'DE','deutschland'=>'DE','allemagne'=>'DE','italy'=>'IT','italia'=>'IT',
            'austria'=>'AT','pakistan'=>'PK','united kingdom'=>'GB','united states'=>'US','united states of america'=>'US'];
        $countryCode=static function(string $value)use($aliases): ?string {
            $code=$aliases[mb_strtolower(trim($value))]??strtoupper(trim($value));
            return self::validDebtorCountry($code)?$code:null;
        };
        $explicit=false;
        if(count($lines)>=2 && ($code=$countryCode(end($lines)))!==null){
            $country=$code;array_pop($lines);$explicit=true;
        }elseif(count($lines)>=1 && preg_match('/^(.+?)\s+([A-Z]{2})$/u',end($lines),$m) && ($code=$countryCode($m[2]))!==null){
            $country=$code;$lines[count($lines)-1]=$m[1];$explicit=true;
        }
        // No foreign country inferred from a phone prefix. For Swiss/LI
        // existing country hints are supported for backwards compatibility.
        if(!self::validDebtorCountry($country)||(!$explicit&&!in_array($country,['CH','LI'],true)))return null;
        if(count($lines)===1 && in_array($country,['CH','LI'],true) &&
            preg_match('/^(.+?)\s+([0-9]{4}\s+[^\d]+)$/u',$lines[0],$m))$lines=[$m[1],$m[2]];
        if(count($lines)===3 && preg_match('/^[0-9]+[A-Za-z]?(?:[-\/][0-9]+[A-Za-z]?)?$/D',$lines[1]))
            $lines=[$lines[0].' '.$lines[1],$lines[2]];
        if(count($lines)!==2)return null;
        $postal='';$city='';
        $pattern=in_array($country,['CH','LI'],true)?'/^([0-9]{4})\s+([^\d]+)$/u':'/^([0-9][A-Za-z0-9 -]{1,9}?)\s+([^\d]+)$/u';
        if(preg_match($pattern,$lines[1],$m)){
            $postal=trim($m[1]);$city=trim($m[2]);
        }elseif($explicit && !in_array($country,['CH','LI'],true) && preg_match('/^([^\d]+?)\s+([0-9][A-Za-z0-9 -]{1,9})$/u',$lines[1],$m)){
            $city=trim($m[1]);$postal=trim($m[2]);
        }else return null;
        $postalRules=['CH'=>'/^[0-9]{4}$/D','LI'=>'/^[0-9]{4}$/D','US'=>'/^[0-9]{5}(-[0-9]{4})?$/D',
            'FR'=>'/^[0-9]{5}$/D','DE'=>'/^[0-9]{5}$/D','IT'=>'/^[0-9]{5}$/D','PK'=>'/^[0-9]{5}$/D','AT'=>'/^[0-9]{4}$/D'];
        if(isset($postalRules[$country])&&!preg_match($postalRules[$country],$postal))return null;
        $street=$lines[0];$number='';
        if(preg_match('/^(.+?)\s+([0-9]+[A-Za-z]?(?:[-\/][0-9]+[A-Za-z]?)?)$/u',$street,$parts)){
            $street=$parts[1];$number=$parts[2];
        }elseif(preg_match('/^([0-9]+[A-Za-z]?)\s+(.+)$/u',$street,$parts)){
            $number=$parts[1];$street=$parts[2];
        }
        $result=['street'=>$street,'buildingNumber'=>$number,'postalCode'=>$postal,'city'=>$city,'country'=>$country];
        foreach(['street'=>70,'buildingNumber'=>16,'postalCode'=>16,'city'=>35] as $key=>$max){
            if(($key!=='buildingNumber'&&$result[$key]==='')||mb_strlen($result[$key])>$max||!self::printable($result[$key]))return null;
        }
        return $result;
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
