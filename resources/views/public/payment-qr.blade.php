@php($raastPayload=\App\Support\PakistanPaymentQr::payload($payment??null,$paymentCurrency,(int)$paymentMinor))
@if($raastPayload!==null)
@php($raastFields=\App\Support\PakistanPaymentQr::fields($raastPayload))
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
@else
@php($paymentPayload=\App\Support\SwissPaymentQr::payload($payment??null,$paymentCurrency,(int)$paymentMinor,$paymentNumber))
@if($paymentPayload!==null)
@php($qrRows=explode("\n",$paymentPayload))
<section class="payment-card" aria-label="{{ \App\Support\PublicPageText::tr('Payment Details') }}" style="color:#122536">
  <h2 class="section-title">{{ \App\Support\PublicPageText::tr('Payment Details') }}</h2>
  <p class="payment-status">{{ \App\Support\PublicPageText::tr('Scan to Pay') }}</p>
  <div style="display:flex;align-items:flex-start;gap:16px;flex-wrap:wrap">
    <img style="width:224px;height:224px;max-width:100%;object-fit:contain;background:#fff" src="{{ \App\Support\SwissPaymentQr::svgDataUrl($paymentPayload) }}" alt="{{ \App\Support\PublicPageText::tr('Scan to Pay') }}">
    <div class="payment-fields" style="flex:1;min-width:150px;overflow-wrap:anywhere;color:#122536">
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Account / payable to') }}</span><span>{{ implode(' ',str_split($qrRows[3],4)) }}<br>{{ $qrRows[5] }}<br>{{ $qrRows[6] }} {{ $qrRows[7] }}<br>{{ $qrRows[8] }} {{ $qrRows[9] }}, {{ $qrRows[10] }}</span></div>
      @if($qrRows[28]!=='')
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Reference:') }}</span><span>{{ substr($qrRows[28],0,2).' '.implode(' ',str_split(substr($qrRows[28],2),5)) }}</span></div>
      @endif
      @if($qrRows[29]!=='')
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Additional information') }}</span><span>{{ $qrRows[29] }}</span></div>
      @endif
      @if($qrRows[20]==='S')
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Payable by') }}</span><span>{{ $qrRows[21] }}<br>{{ $qrRows[22] }} {{ $qrRows[23] }}<br>{{ $qrRows[24] }} {{ $qrRows[25] }}, {{ $qrRows[26] }}</span></div>
      @endif
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Payable amount') }}</span><span>{{ $qrRows[19] }} {{ number_format((float)$qrRows[18],2,'.',' ') }}</span></div>
    </div>
  </div>
  <p style="margin-top:12px;font-size:13px;color:#475467">{{ \App\Support\PublicPageText::tr('Use this on-screen code for electronic banking only. For paper payment, download the full QR-bill and print at actual size.') }}</p>
  @if(!empty($paymentSlipUrl))
  <a href="{{ $paymentSlipUrl }}" style="display:inline-block;margin-top:8px;color:#166282;text-decoration:underline;font-weight:600">{{ \App\Support\PublicPageText::tr('Download QR-bill') }}</a>
  @endif
</section>
@endif

@endif
