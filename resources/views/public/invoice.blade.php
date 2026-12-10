<!doctype html>
<html lang="{{ \App\Support\AppLocale::current() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <meta name="referrer" content="no-referrer">
  <title>{{ \App\Support\PublicPageText::tr('Invoice') }} {{ $details['number'] }} | Sign2Digital</title>
  @include('public.financial-document-styles')
  <style>
    .document-top .issuer { display:block; margin-top:12px; line-height:1.45; overflow-wrap:anywhere; }
    .issuer span { display:block; color:var(--placeholder); font-size:12px; white-space:pre-line; }
    .invoice-photos { padding:20px; }
    .invoice-photo-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:8px; margin-top:10px; }
    .invoice-photo-grid img { width:100%; height:110px; object-fit:contain; border-radius:6px; }
    .invoice-pdf-link { display:inline-flex; justify-content:center; align-items:center; min-height:44px; padding:10px 18px; border:1px solid var(--primary); border-radius:10px; color:var(--primary); background:#fff; text-decoration:none; font-weight:600; }
    .invoice-pdf-link:focus-visible,.s2d-terms-link:focus-visible { outline:2px solid var(--primary); outline-offset:3px; }
    .invoice-pdf-actions { padding:20px; }
    .invoice-download-actions { padding:20px 0 0;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px; }
    .invoice-download-actions .invoice-pdf-link { width:100%; }
    .invoice-download-actions .invoice-download-primary { background:var(--primary);color:#fff; }
    @media print { .invoice-download-actions { display:none; } }
    .invoice-signature-fields { padding-top:20px; }
    .invoice-signature-value { height:80px; display:flex; align-items:flex-end; padding-bottom:8px; color:var(--ink); font-size:13px; overflow-wrap:anywhere; }
    .invoice-signature-value img { display:block; max-width:100%; max-height:72px; object-fit:contain; object-position:left bottom; }
    .invoice-signature-fields .signature-caption { color:#667085; }
    .invoice-preview .item-table td:first-child { white-space:pre-wrap; font-size:12px; }
    .invoice-preview .bill-to span,.invoice-preview .date-line span,.invoice-preview .summary-label,.invoice-preview .item-table td { color:#667085; }
    .invoice-preview .item-table td:first-child { color:var(--ink); }
    .invoice-preview .summary-row.grand-total .summary-label { color:#fff; }
    @media(max-width:401px){ .invoice-preview .item-table td:first-child { font-size:10px; } .invoice-preview .summary { width:min(100%, 290px); } .invoice-preview .summary-amount { white-space:normal; } }
    @media print { .invoice-pdf-actions { display:none; } }
  </style>
</head>
@php
  $money = static fn($minor) => ($details['currency']??'CHF').' '.number_format($minor/100,2);
  $date = static fn($value) => \Carbon\CarbonImmutable::parse($value)->locale(\App\Support\AppLocale::current())->translatedFormat('j F Y');
@endphp
<body>
<header class="screen-header"><h1>{{ \App\Support\PublicPageText::tr('Invoice Preview') }}</h1></header>
<main class="invoice-preview">
  <section class="document-card" aria-label="{{ \App\Support\PublicPageText::tr('Invoice') }}">
    <div class="document-top">
      <div style="min-width:0;flex:1">
        <img class="document-logo" src="{{ route('admin.asset',['file'=>'logo.png'],false) }}" width="132" height="43" alt="Sign2Digital">
        <div class="issuer">
          <strong>{{ $details['company_name'] }}</strong>
          @if(!empty($details['company_address']))<span>{{ $details['company_address'] }}</span>@endif
          @if(!empty($details['company_vat']))<span>{{ \App\Support\PublicPageText::tr('VAT') }}: {{ $details['company_vat'] }}</span>@endif
        </div>
      </div>
      <div class="document-id">
        <div class="document-type">{{ \App\Support\PublicPageText::tr('Invoice') }}</div>
        <div class="document-number">{{ $details['number'] }}</div>
      </div>
    </div>
    <div class="billing-section">
      <div class="bill-to">
        <strong>{{ \App\Support\PublicPageText::tr('Bill To:') }}</strong>
        <span>{{ $details['client_name'] }}</span>
        @if(!empty($details['billing_address']))<span>{{ $details['billing_address'] }}</span>@endif
        @if(!empty($details['client_email']))<span>{{ $details['client_email'] }}</span>@endif
        @if(!empty($details['job']))<span>{{ $details['job'] }}</span>@endif
      </div>
      <div class="dates">
        <div class="date-line"><strong>{{ \App\Support\PublicPageText::tr('Invoice date') }}</strong><span>{{ $date($details['invoice_date']) }}</span></div>
        <div class="date-line"><strong>{{ \App\Support\PublicPageText::tr('Due date') }}</strong><span>{{ $date($details['due_date']) }}</span></div>
      </div>
    </div>
    <table class="item-table" aria-label="{{ \App\Support\PublicPageText::tr('Description') }}">
      <colgroup><col><col><col><col></colgroup>
      <thead><tr><th scope="col">{{ \App\Support\PublicPageText::tr('Description') }}</th><th scope="col">{{ \App\Support\PublicPageText::tr('Qty') }}</th><th scope="col">{{ \App\Support\PublicPageText::tr('Unit Price') }}</th><th scope="col">{{ \App\Support\PublicPageText::tr('Total') }}</th></tr></thead>
      <tbody>
        @foreach($details['items']??[] as $item)
        <tr><td>{{ $item['description'] }}</td><td>{{ $item['quantity'] }}</td><td>{{ $money($item['unit_price_minor']) }}</td><td>{{ $money($item['total_minor']) }}</td></tr>
        @endforeach
      </tbody>
    </table>
    <div class="summary">
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Subtotal') }}</span><span class="summary-amount">{{ $money($details['subtotal_minor']) }}</span></div>
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('VAT') }} ({{ rtrim(rtrim(number_format($details['vat_basis_points']/100,2,'.',''),'0'),'.') }}%)</span><span class="summary-amount">{{ $money($details['vat_minor']) }}</span></div>
        <div class="summary-row grand-total"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Total') }}</span><span class="summary-amount">{{ $money($details['total_minor']) }}</span></div>
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Deposit Paid') }}</span><span class="summary-amount">{{ $money($details['deposit_paid_minor']??0) }}</span></div>
        @if(!empty($details['received_minor']))
        <div class="summary-row"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Amount Received') }}</span><span class="summary-amount">{{ $money($details['received_minor']) }}</span></div>
        @endif
        <div class="summary-row grand-total"><span class="summary-label">{{ \App\Support\PublicPageText::tr('Amount Due') }}</span><span class="summary-amount">{{ $money($details['amount_due_at_issue_minor']) }}</span></div>
    </div>
    <div class="signature-fields invoice-signature-fields" id="invoice-signature-fields" aria-label="{{ \App\Support\PublicPageText::tr('Customer Signature') }}">
      <div class="signature-field">
        <div class="invoice-signature-value">
          @if($details['customer_signed_at'] && !empty($details['customer_signature_data']))
            <img src="{{ $details['customer_signature_data'] }}" alt="{{ \App\Support\PublicPageText::tr('Customer Signature') }}">
          @endif
        </div>
        <div class="signature-line"></div>
        <div class="signature-caption">{{ \App\Support\PublicPageText::tr('Customer Signature') }}</div>
      </div>
      <div class="signature-field">
        <div class="invoice-signature-value">
          @if($details['customer_signed_at'])
            {{ \Carbon\CarbonImmutable::parse($details['customer_signed_at'],'UTC')->format('d/m/Y') }}
          @endif
        </div>
        <div class="signature-line"></div>
        <div class="signature-caption">{{ \App\Support\PublicPageText::tr('Date') }}</div>
      </div>
    </div>
    @if(!empty($details['photos']))
    <div class="invoice-photos">
      <h2 class="section-title">{{ \App\Support\PublicPageText::tr('Attached Photos') }}</h2>
      <div class="invoice-photo-grid">
        @foreach($details['photos'] as $photo)
        <img loading="lazy" src="{{ route('invoices.customer.photo',['token'=>$token,'attachment'=>$photo['id']]) }}" alt="{{ \App\Support\PublicPageText::tr('Attached Photos') }}">
        @endforeach
      </div>
    </div>
    @endif
    @if(empty($details['customer_signed_at']))
    <div class="invoice-pdf-actions">
      <a class="invoice-pdf-link" href="{{ route('invoices.customer.pdf',['token'=>$token,'lang'=>\App\Support\AppLocale::current()]) }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PublicPageText::tr('View PDF') }}</a>
    </div>
    @endif
  </section>
  @if(!empty($details['notes']))
  <section class="terms-section"><h2>{{ \App\Support\PublicPageText::tr('Notes') }}</h2><p>{{ $details['notes'] }}</p></section>
  @endif
  @include('public.payment-qr',['payment'=>$details['payment_details']??null,'paymentMinor'=>$details['current_amount_due_minor'],'paymentCurrency'=>$details['currency'],'paymentNumber'=>$details['number'],'paymentSlipUrl'=>route('invoices.customer.payment',['token'=>$token,'lang'=>\App\Support\AppLocale::current()])])
  @if(empty($details['customer_signed_at']))
    @if($errors->any())<p role="alert" style="color:#a11">{{ \App\Support\PublicPageText::tr('Please check the signature and acceptance before confirming.') }}</p>@endif
    @include('public.signing-form',['invoiceSigning'=>true])
  @endif
  <section class="terms-section" id="invoice-terms">
    <h2>{{ \App\Support\PublicPageText::tr('General Terms & Conditions') }}</h2>
    <p>{{ trim((string)$details['terms'])==='' ? \App\Support\PublicPageText::tr('No terms and conditions have been provided.') : $details['terms'] }}</p>
  </section>
  @if(!empty($details['customer_signed_at']))
  <div class="invoice-download-actions">
    <a class="invoice-pdf-link" href="{{ route('invoices.customer.pdf',['token'=>$token,'lang'=>\App\Support\AppLocale::current()]) }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PublicPageText::tr('View PDF') }}</a>
    <a class="invoice-pdf-link invoice-download-primary" href="{{ route('invoices.customer.pdf',['token'=>$token,'lang'=>\App\Support\AppLocale::current(),'download'=>1]) }}" download>{{ \App\Support\PublicPageText::tr('Download Invoice') }}</a>
  </div>
  @endif
</main>
</body>
</html>
