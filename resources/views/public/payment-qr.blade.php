@php
  $raastPayload=\App\Support\PakistanPaymentQr::payload($payment??null,$paymentCurrency,(int)$paymentMinor);
  $raastFields=$raastPayload!==null?\App\Support\PakistanPaymentQr::fields($raastPayload):null;
  $paymentPayload=$raastPayload===null?\App\Support\SwissPaymentQr::payload($payment??null,$paymentCurrency,(int)$paymentMinor,$paymentNumber):null;
@endphp
@if($raastPayload!==null)
<section class="payment-card" aria-label="{{ \App\Support\PublicPageText::tr('Payment Details') }}" style="color:#122536">
  <h2 class="section-title">{{ \App\Support\PublicPageText::tr('Payment Details') }} — Raast</h2>
  <div style="display:flex;align-items:flex-start;gap:16px;flex-wrap:wrap">
    <img style="width:224px;height:224px;max-width:100%;object-fit:contain;background:#fff" src="{{ \App\Support\PakistanPaymentQr::svgDataUrl($raastPayload) }}" alt="Raast payment QR">
    <div class="payment-fields" style="flex:1;min-width:150px;overflow-wrap:anywhere">
      <div class="payment-field"><span>Merchant</span><span>{{ $raastFields['59'] }}</span></div>
      <div class="payment-field"><span>Amount to enter</span><span>PKR {{ number_format($paymentMinor/100,2,'.',',') }}</span></div>
      <div class="payment-field"><span>Document</span><span>{{ $paymentNumber }}</span></div>
    </div>
  </div>
  <p>Scan with your banking app, confirm the recipient and enter the amount manually. This reusable QR does not contain the document amount or reference.</p>
  @if(!empty($paymentSlipUrl))
  <a href="{{ $paymentSlipUrl }}" style="display:inline-block;margin-top:8px;color:#166282;text-decoration:underline;font-weight:600">Download Raast payment details</a>
  @endif
</section>
@elseif($paymentPayload!==null)
@php
  $qrRows=explode("\n",$paymentPayload);
  $qrLabels=[
    'en'=>['Receipt','Payment part','Account / Payable to','Reference','Additional information','Payable by','Payable by (name/address)','Currency','Amount','Acceptance point'],
    'fr'=>['Récépissé','Section paiement','Compte / Payable à','Référence','Informations supplémentaires','Payable par','Payable par (nom/adresse)','Monnaie','Montant','Point de dépôt'],
    'de'=>['Empfangsschein','Zahlteil','Konto / Zahlbar an','Referenz','Zusätzliche Informationen','Zahlbar durch','Zahlbar durch (Name/Adresse)','Währung','Betrag','Annahmestelle'],
    'it'=>['Ricevuta','Sezione pagamento','Conto / Pagabile a','Riferimento','Informazioni supplementari','Pagabile da','Pagabile da (nome/indirizzo)','Valuta','Importo','Punto di accettazione'],
  ][\App\Support\AppLocale::current()]??['Receipt','Payment part','Account / Payable to','Reference','Additional information','Payable by','Payable by (name/address)','Currency','Amount','Acceptance point'];
  $qrAccount=implode(' ',str_split($qrRows[3],4));
  $qrRef=$qrRows[27]==='QRR'?substr($qrRows[28],0,2).' '.implode(' ',str_split(substr($qrRows[28],2),5)):'';
  $qrAmount=number_format((float)$qrRows[18],2,'.',' ');
  $qrHasPayer=$qrRows[20]==='S';
  $qrCreditorCity=$qrRows[8].' '.$qrRows[9].($qrRows[10]==='CH'?'':', '.$qrRows[10]);
  $qrDebtorCity=$qrRows[24].' '.$qrRows[25].($qrRows[26]==='CH'?'':', '.$qrRows[26]);
@endphp
<section class="payment-card swiss-payment-card" aria-label="{{ \App\Support\PublicPageText::tr('Payment Details') }}">
  <h2 class="section-title">{{ \App\Support\PublicPageText::tr('Payment Details') }}</h2>
  <div class="swiss-payment-slip" data-payment-layout="swiss-qr-bill">
    <div class="swiss-receipt">
      <h3>{{ $qrLabels[0] }}</h3>
      <div class="swiss-field"><strong>{{ $qrLabels[2] }}</strong><div>{{ $qrAccount }}<br>{{ $qrRows[5] }}<br>{{ $qrCreditorCity }}</div></div>
      @if($qrRef!=='')
      <div class="swiss-field"><strong>{{ $qrLabels[3] }}</strong><div>{{ $qrRef }}</div></div>
      @endif
      <div class="swiss-field swiss-payer">
        <strong>{{ $qrHasPayer?$qrLabels[5]:$qrLabels[6] }}</strong>
        @if($qrHasPayer)
          <div>{{ $qrRows[21] }}<br>{{ $qrDebtorCity }}</div>
        @else
          <div class="swiss-empty-payer" aria-hidden="true"></div>
        @endif
      </div>
      <div class="swiss-money"><div><strong>{{ $qrLabels[7] }}</strong><span>{{ $qrRows[19] }}</span></div><div><strong>{{ $qrLabels[8] }}</strong><span>{{ $qrAmount }}</span></div></div>
      <div class="swiss-acceptance">{{ $qrLabels[9] }}</div>
    </div>
    <div class="swiss-payment-main">
      <div class="swiss-code-column">
        <h3>{{ $qrLabels[1] }}</h3>
        <img class="swiss-payment-code" src="{{ \App\Support\SwissPaymentQr::svgDataUrl($paymentPayload) }}" alt="{{ \App\Support\PublicPageText::tr('Scan to Pay') }}">
        <div class="swiss-money"><div><strong>{{ $qrLabels[7] }}</strong><span>{{ $qrRows[19] }}</span></div><div><strong>{{ $qrLabels[8] }}</strong><span>{{ $qrAmount }}</span></div></div>
      </div>
      <div class="swiss-payment-addresses">
        <div class="swiss-field"><strong>{{ $qrLabels[2] }}</strong><div>{{ $qrAccount }}<br>{{ $qrRows[5] }}<br>{{ trim($qrRows[6].' '.$qrRows[7]) }}<br>{{ $qrCreditorCity }}</div></div>
        @if($qrRef!=='')
        <div class="swiss-field"><strong>{{ $qrLabels[3] }}</strong><div>{{ $qrRef }}</div></div>
        @endif
        @if($qrRows[29]!=='')
        <div class="swiss-field"><strong>{{ $qrLabels[4] }}</strong><div>{{ $qrRows[29] }}</div></div>
        @endif
        <div class="swiss-field swiss-payer">
          <strong>{{ $qrHasPayer?$qrLabels[5]:$qrLabels[6] }}</strong>
          @if($qrHasPayer)
            <div>{{ $qrRows[21] }}<br>{{ trim($qrRows[22].' '.$qrRows[23]) }}<br>{{ $qrDebtorCity }}</div>
          @else
            <div class="swiss-empty-payer" aria-hidden="true"></div>
          @endif
        </div>
      </div>
    </div>
  </div>
  <div class="swiss-payment-actions">
    <p>{{ \App\Support\PublicPageText::tr('Use this on-screen code for electronic banking only. For paper payment, download the full QR-bill and print at actual size.') }}</p>
    @if(!empty($paymentSlipUrl))
      <a href="{{ $paymentSlipUrl }}">{{ \App\Support\PublicPageText::tr('Download QR-bill') }}</a>
    @endif
  </div>
</section>
@endif
