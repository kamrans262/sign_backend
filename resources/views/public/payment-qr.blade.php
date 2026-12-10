@php($paymentPayload=\App\Support\SwissPaymentQr::payload($payment??null,$paymentCurrency,(int)$paymentMinor,$paymentNumber))
@if($paymentPayload!==null)
<section class="payment-card" aria-label="{{ \App\Support\PublicPageText::tr('Payment Details') }}">
  <h2 class="section-title">{{ \App\Support\PublicPageText::tr('Payment Details') }}</h2>
  <p class="payment-status">{{ \App\Support\PublicPageText::tr('Scan to Pay') }}</p>
  <div style="display:flex;align-items:flex-start;gap:12px;flex-wrap:wrap">
    <img style="width:212px;height:212px;max-width:100%" src="{{ \App\Support\SwissPaymentQr::svgDataUrl($paymentPayload) }}" alt="{{ \App\Support\PublicPageText::tr('Scan to Pay') }}">
    <div class="payment-fields" style="flex:1;min-width:150px;overflow-wrap:anywhere">
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Account / payable to') }}</span><span>{{ $payment['iban'] }}</span></div>
      <div class="payment-field"><span>{{ $payment['accountHolder'] }}</span><span>{{ $payment['street'] }} {{ $payment['buildingNumber']??'' }}<br>{{ $payment['postalCode'] }} {{ $payment['city'] }}, {{ $payment['country'] }}</span></div>
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Payable amount') }}</span><span>{{ $paymentCurrency }} {{ number_format($paymentMinor/100,2) }}</span></div>
      <div class="payment-field"><span>{{ \App\Support\PublicPageText::tr('Reference:') }}</span><span>{{ ($payment['paymentReference']??'')?:$paymentNumber }}</span></div>
    </div>
  </div>
</section>
@endif
