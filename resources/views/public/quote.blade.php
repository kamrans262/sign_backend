<!doctype html>
<html lang="{{ \App\Support\AppLocale::current() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <meta name="referrer" content="no-referrer">
  <title>{{ \App\Support\PublicPageText::tr('Quote') }} {{ $quote->custom_quote_number ?: $quote->reference_number }} | Sign2Digital</title>
  @include('public.financial-document-styles')
</head>
<body>
  <header class="screen-header"><h1>{{ \App\Support\PublicPageText::tr('Quote Preview') }}</h1></header>
  <main>
    <section class="document-card" aria-label="Quote">
      <div class="document-top">
        <div style="min-width:0;flex:1">
          @php($companyLogo = \App\Support\CompanyDocumentLogo::forApprovedQuote($quote))
          @if($companyLogo)
            <img class="document-logo" src="{{ $companyLogo }}" alt="{{ $quote->company?->name }}">
          @endif
          @if($quote->company)
          <div class="issuer">
            <strong>{{ $quote->company->name }}</strong>
            @if(!empty($quote->company->address))<span>{{ $quote->company->address }}</span>@endif
            @if(!empty($quote->company->vat_number))<span>{{ \App\Support\PublicPageText::tr('VAT') }}: {{ $quote->company->vat_number }}</span>@endif
          </div>
          @endif
        </div>
        <div class="document-id">
          <div class="document-type">{{ \App\Support\PublicPageText::tr('Quote') }}</div>
          <div class="document-number">{{ $quote->custom_quote_number ?: $quote->reference_number }}</div>
        </div>
      </div>
      <div class="billing-section">
        <div class="bill-to">
          <strong>{{ \App\Support\PublicPageText::tr('Bill To:') }}</strong>
          <span>{{ $quote->client_name }}</span>
          @if(trim((string) $quote->billing_address) !== '')<span>{{ $quote->billing_address }}</span>@endif
          @if($quote->client_email)<span>{{ $quote->client_email }}</span>@endif
          @if($quote->client_phone)<span>{{ $quote->client_phone }}</span>@endif
        </div>
        <div class="dates">
          <div class="date-line"><strong>{{ \App\Support\PublicPageText::tr('Date:') }}</strong><span>{{ $quote->quote_date?->locale(\App\Support\AppLocale::current())->translatedFormat('j F Y') ?? \App\Support\AppLocale::text('Not specified') }}</span></div>
          <div class="date-line"><strong>{{ \App\Support\PublicPageText::tr('Valid Until:') }}</strong><span>{{ $quote->valid_until?->locale(\App\Support\AppLocale::current())->translatedFormat('j F Y') ?? \App\Support\AppLocale::text('Not specified') }}</span></div>
        </div>
      </div>
      <table class="item-table" aria-label="Work items">
        <colgroup><col><col><col><col></colgroup>
        <thead><tr><th scope="col">{{ \App\Support\PublicPageText::tr('Description') }}</th><th scope="col">{{ \App\Support\PublicPageText::tr('Qty') }}</th><th scope="col">{{ \App\Support\PublicPageText::tr('Unit Price') }}</th><th scope="col">{{ \App\Support\PublicPageText::tr('Total') }}</th></tr></thead>
        <tbody>
          @foreach($quote->items as $item)
          <tr>
            <td>{{ implode("\n",array_filter([(string)$item->title,(string)$item->description,$item->dimensions?'Dimensions: '.$item->dimensions:''],fn($v)=>trim($v)!=='')) }}</td>
            <td>{{ $item->quantity }}</td>
            <td>{{ $item->unit_price_minor===null?'—':$quote->currency.' '.number_format($item->unit_price_minor/100,2) }}</td>
            <td>{{ $item->unit_price_minor===null || $item->quantity===null?'—':$quote->currency.' '.number_format(($item->quantity*$item->unit_price_minor)/100,2) }}</td>
          </tr>
          @endforeach
        </tbody>
      </table>
      <div class="summary">
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Subtotal') }}</span><span class="summary-amount">{{ $quote->currency }} {{ number_format($quote->subtotal_minor/100,2) }}</span></div>
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('VAT') }} ({{ rtrim(rtrim(number_format($quote->vat_basis_points/100,2,'.',''),'0'),'.') }}%)</span><span class="summary-amount">{{ $quote->currency }} {{ number_format($quote->vat_minor/100,2) }}</span></div>
        <div class="summary-row grand-total"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Total') }}</span><span class="summary-amount">{{ $quote->currency }} {{ number_format($quote->total_minor/100,2) }}</span></div>
        @if($quote->deposit_minor > 0)
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Deposit due') }} @if($quote->deposit_fixed_minor === null)({{ rtrim(rtrim(number_format($quote->deposit_basis_points/100,2,'.',''),'0'),'.') }}%)@endif</span><span class="summary-amount">{{ $quote->currency }} {{ number_format($quote->deposit_minor/100,2) }}</span></div>
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Remaining after deposit') }}</span><span class="summary-amount">{{ $quote->currency }} {{ number_format(($quote->total_minor-$quote->deposit_minor)/100,2) }}</span></div>
        @endif
      </div>
      <div class="signature-fields" aria-label="Signature lines">
        <div class="signature-field"><div class="signature-line"></div><div class="signature-caption">{{ \App\Support\PublicPageText::tr('Customer Signature') }}</div></div>
        <div class="signature-field"><div class="signature-line"></div><div class="signature-caption">{{ \App\Support\PublicPageText::tr('Date') }}</div></div>
      </div>
      @php($quotePhotos = $quote->items->flatMap(fn($item) => $item->photoData()))
      @if($quotePhotos->isNotEmpty())
      <div style="padding:20px;break-inside:auto">
        <h2 class="section-title">{{ match(app()->getLocale()) { 'fr'=>'Photos jointes','de'=>'Beigefügte Fotos','it'=>'Foto allegate',default=>'Attached Photos' } }}</h2>
        @foreach($quotePhotos->chunk(3) as $row)
        <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:8px;break-inside:avoid">
          @foreach($row as $photo)
          <img src="data:{{ str_starts_with($photo, 'iVBOR') ? 'image/png' : 'image/jpeg' }};base64,{{ $photo }}" alt="" style="width:100%;height:110px;object-fit:contain">
          @endforeach
        </div>
        @endforeach
      </div>
      @endif
    </section>
    @if(!empty($businessSignatureDataUrl))
      <section class="payment-card" aria-label="{{ \App\Support\PublicPageText::tr('Business Signature') }}" style="margin-top:20px;padding:20px">
        <h2 class="section-title">{{ \App\Support\PublicPageText::tr('Business Signature') }}</h2>
        <p class="payment-hint">{{ \App\Support\PublicPageText::tr('Signed by') }} {{ $signing->business_signer_name }} — {{ $signing->business_signed_at?->locale(\App\Support\AppLocale::current())->translatedFormat('j F Y, H:i') }}. {{ \App\Support\PublicPageText::tr('Awaiting your signature.') }}</p>
        <img src="{{ $businessSignatureDataUrl }}" alt="{{ \App\Support\PublicPageText::tr('Verified business signature') }}" style="display:block;max-width:260px;max-height:100px;object-fit:contain;margin-top:12px">
      </section>
    @endif
    @include('public.payment-qr',['payment'=>$quote->payment_details,'paymentMinor'=>$quote->deposit_minor,'paymentCurrency'=>$quote->currency,'paymentNumber'=>$quote->custom_quote_number?:$quote->reference_number])
    <section class="terms-section" id="quote-general-terms">
      <h2>{{ \App\Support\PublicPageText::tr('General Terms & Conditions') }}</h2>
      <p>{{ trim((string) $quote->terms) === '' ? \App\Support\PublicPageText::tr('No terms and conditions have been provided.') : $quote->terms }}</p>
    </section>
    @if(!empty($quote->special_instructions))
    <section class="terms-section"><h2>{{ \App\Support\PublicPageText::tr('Special Instructions') }}</h2><p>{{ $quote->special_instructions }}</p></section>
    @endif
    @if(isset($signing) && isset($signingToken))
      @include('public.signing-form')
    @endif
  </main>
</body>
</html>
