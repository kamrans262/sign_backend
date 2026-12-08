<?php

namespace App\Services;

use App\Support\AppLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

/** Customer-facing email context, derived only from tenant-verified invoice data. */
final class InvoiceEmailContent
{
    private const LABELS = [
        'en'=>['Quotation','Job','Additional work','Work items','Total payable','Invoice'],
        'fr'=>['Devis','Intervention','Travaux supplémentaires','Postes de travaux','Montant à payer','Facture'],
        'de'=>['Angebot','Auftrag','Zusatzarbeiten','Leistungspositionen','Zu zahlender Betrag','Rechnung'],
        'it'=>['Preventivo','Intervento','Lavori aggiuntivi','Voci di lavoro','Importo da pagare','Fattura'],
    ];

    private static function clean(string $value, int $limit=120): string
    {
        return mb_substr(trim(preg_replace('/[\s\p{C}]+/u',' ',$value)??''),0,$limit);
    }

    private static function title(string $description): string
    {
        return self::clean(explode("\n",str_replace("\r\n","\n",trim($description)),2)[0]);
    }

    private static function summary(array $titles): string
    {
        $titles=array_values(array_unique(array_filter($titles,fn($s)=>$s!=='')));
        return implode('; ',array_slice($titles,0,5)).(count($titles)>5?' …':'');
    }

    /** Freeze references and work context at issue; never infer extras from edited prices. */
    public static function sourceContext(object $invoice, array $items): array
    {
        $titles=array_map(fn($item)=>self::title($item['description']),$items);
        $quoteNumber=''; $extra=[]; $compared=false;
        if ($invoice->service_quote_id!==null) {
            $quote=DB::table('service_quotes')->where('company_id',$invoice->company_id)
                ->where('client_id',$invoice->client_id)->where('id',$invoice->service_quote_id)->first();
            if ($quote) {
                $quoteNumber=self::clean((string)($quote->custom_quote_number?:$quote->reference_number));
                if ($quote->approved_at!==null && in_array($quote->status,['approved','sent'],true)) {
                    $original=DB::table('service_quote_items')->where('service_quote_id',$quote->id)->pluck('title')
                        ->map(fn($title)=>self::clean((string)$title))->all();
                    if ($original!==[]) {
                        $compared=true;
                        $known=array_fill_keys(array_map(fn($s)=>mb_strtolower($s),$original),true);
                        // A changed quantity/price on the same named work is not a new item.
                        $extra=array_values(array_filter($titles,fn($s)=>!isset($known[mb_strtolower($s)])));
                    }
                }
            }
        }
        return [
            'quotation'=>$quoteNumber,
            'additional_items'=>$compared?self::summary($extra):'',
            'items'=>$quoteNumber==='' || !$compared ? self::summary($titles):'',
            'first_item'=>$titles[0]??'',
        ];
    }

    public static function render(array $snapshot, array $context, string $template, int $balance): array
    {
        $locale=AppLocale::normalize($snapshot['locale']??'en');
        $labels=self::LABELS[$locale];
        $job=self::clean((string)($snapshot['job']??''));
        $reference=self::clean((string)($snapshot['job_reference']??''));
        if ($reference!=='' && $job!=='' && !str_contains($job,$reference)) $job.=' ('.$reference.')';
        elseif ($job==='') $job=$reference;
        $quote=$context['quotation']??'';
        $extra=$context['additional_items']??'';
        $items=$context['items']??'';
        $amount='CHF '.match($locale){
            'fr'=>number_format($balance/100,2,',',"\u{202F}"),
            'it'=>number_format($balance/100,2,',','.'),
            default=>number_format($balance/100,2,'.',"'"),
        };
        $rows=[
            'quotation'=>$quote===''?'':$labels[0].': '.$quote,
            'job'=>$job===''?'':$labels[1].': '.$job,
            'additional_items'=>$extra===''?'':$labels[2].': '.$extra,
            'items'=>$items===''?'':$labels[3].': '.$items,
            'amount_due'=>$labels[4].': '.$amount,
        ];
        $values=$rows+[
            'details'=>implode("\n",array_filter($rows)),
            'client'=>(string)$snapshot['client_name'],
            'number'=>(string)$snapshot['number'],
            'date'=>Carbon::parse($snapshot['due_date'])->locale($locale)->translatedFormat('j F Y'),
            'amount'=>$amount,
            'company'=>self::clean((string)($snapshot['company_name']??''))?:'Sign2Digital',
        ];
        // Optional placeholders represent whole localized rows, so no empty labels remain.
        $lines=[];
        foreach (preg_split('/\R/u',$template)?:[] as $line) {
            if (preg_match('/\{(quotation|job|additional_items|items)\}/',$line,$m) && $values[$m[1]]==='') continue;
            $lines[]=strtr($line,array_combine(array_map(fn($k)=>'{'.$k.'}',array_keys($values)),array_values($values)));
        }
        $message=trim(implode("\n",$lines));
        // Older custom templates remain intact, with missing contextual rows appended.
        if (!str_contains($template,'{details}')) {
            $missing=[];
            foreach ($rows as $key=>$row) {
                if ($row!=='' && !str_contains($template,'{'.$key.'}') &&
                    !($key==='amount_due' && str_contains($template,'{amount}'))) $missing[]=$row;
            }
            if ($missing!==[]) $message.="\n\n".implode("\n",$missing);
        }
        $subject=$labels[5].' '.self::clean((string)$snapshot['number'],50);
        $topic=$job!==''?$job:($quote!==''?$labels[0].' '.$quote:($context['first_item']??''));
        if ($topic!=='') $subject.=' – '.self::clean($topic,100);
        return ['subject'=>$subject,'message'=>$message];
    }
}
