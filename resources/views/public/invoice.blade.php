<!doctype html>
<html lang="{{ \App\Support\AppLocale::current() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer"><title>{{ \App\Support\PublicPageText::tr('Sign2Digital Invoice') }}</title>
<style>:root{--primary:#166282;--ink:#122536;--table-lines:#D9E2EA}body{font-family:Inter,-apple-system,BlinkMacSystemFont,Arial,sans-serif;color:#122536;background:#fff;margin:0}
main{max-width:700px;margin:50px auto;padding:20px}h1{font-size:28px;color:#166282}
section{border:1px solid #D9E2EA;border-radius:10px;padding:20px}
dl{display:grid;grid-template-columns:1fr 1fr;gap:12px}dt{color:#667085;font-size:13px}
dd{margin:4px 0 0;font-weight:600}a{display:inline-block;background:#166282;color:#fff;
text-decoration:none;padding:12px 22px;border-radius:10px;margin-top:20px}
small{color:#667085}@media(max-width:480px){dl{grid-template-columns:1fr}main{margin:20px auto}}</style>
</head><body><main><h1>{{ \App\Support\PublicPageText::tr('Invoice') }}</h1><section>
<h2>{{ $details['number'] }}</h2><dl>
<div><dt>{{ \App\Support\PublicPageText::tr('From') }}</dt><dd>{{ $details['company_name'] }}</dd></div>
<div><dt>{{ \App\Support\PublicPageText::tr('To') }}</dt><dd>{{ $details['client_name'] }}</dd></div>
<div><dt>{{ \App\Support\PublicPageText::tr('Invoice date') }}</dt><dd>{{ $details['invoice_date'] }}</dd></div>
<div><dt>{{ \App\Support\PublicPageText::tr('Due date') }}</dt><dd>{{ $details['due_date'] }}</dd></div>
<div><dt>{{ \App\Support\PublicPageText::tr('Total') }}</dt><dd>CHF {{ number_format($details['total_minor'] / 100, 2) }}</dd></div>
<div><dt>{{ \App\Support\PublicPageText::tr('At issue') }}</dt><dd>CHF {{ number_format($details['amount_due_at_issue_minor'] / 100, 2) }}</dd></div>
</dl><a href="{{ route('invoices.customer.pdf',['token'=>$token,'lang'=>\App\Support\AppLocale::current()]) }}">{{ \App\Support\PublicPageText::tr('View official PDF') }}</a>
<p><small>{{ \App\Support\PublicPageText::tr('Review the official PDF before signing.') }}</small></p>
</section>
<section id="invoice-terms" style="margin-top:20px">
<h2>{{ \App\Support\PublicPageText::tr('General Terms & Conditions') }}</h2>
<p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $details['terms'] ?: \App\Support\PublicPageText::tr('No terms and conditions have been provided.') }}</p>
</section>
@if($details['customer_signed_at'])
<section style="margin-top:20px"><h2>{{ \App\Support\PublicPageText::tr('Invoice Signed') }}</h2>
<p>{{ \App\Support\PublicPageText::tr('Date') }}: {{ \Carbon\CarbonImmutable::parse($details['customer_signed_at'],'UTC')->format('d/m/Y H:i') }} UTC</p></section>
@else
@if($errors->any())<p role="alert" style="color:#a11">{{ \App\Support\PublicPageText::tr('Please check the signature and acceptance before confirming.') }}</p>@endif
@include('public.signing-form',['invoiceSigning'=>true])
@endif
</main></body></html>
