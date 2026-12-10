  <style>
    /* Mirrors the existing Flutter QuotePreviewScreen and its shared
       Sign2DigitalFinancialDocumentSections; no new visual system. */
    :root {
      color-scheme: light;
      --primary: #166282;
      --ink: #122536;
      --placeholder: #8A9AA8;
      --border: rgba(217,226,234,.3);
      --table-lines: #E5EBF0;
    }
    * { box-sizing: border-box; }
    html { -webkit-text-size-adjust: 100%; }
    body {
      margin: 0;
      background: #fff;
      color: var(--ink);
      font-family: Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
      font-size: 14px;
      font-weight: 500;
      letter-spacing: -.3px;
    }
    .screen-header { height: 109px; display: flex; align-items: center; justify-content: center; }
    .screen-header h1 {
      margin: 0; color: var(--ink); font-size: 28px; line-height: 1.2;
      font-weight: 700; text-align: center;
    }
    main { width: 100%; max-width: 940px; margin: 0 auto; padding: 0 20px 30px; }
    .document-card, .payment-card {
      border: 1px solid var(--border);
      border-radius: 10px;
      background: #fff;
      overflow: hidden;
    }
    .document-top {
      display: flex; align-items: flex-start; justify-content: space-between;
      gap: 8px; padding: 25px 20px 0;
    }
    .document-logo { display: block; width: 132px; height: 43px; object-fit: contain; object-position: left center; }
    .document-id { text-align: right; min-width: 0; max-width: 50%; overflow-wrap: anywhere; }
    .document-id .document-type { font-size: 18px; font-weight: 700; color: var(--ink); }
    .document-id .document-number { margin-top: 9px; font-size: 12px; color: var(--placeholder); font-weight: 500; }
    .billing-section {
      display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr);
      align-items: start; gap: 16px; padding: 20px 20px 40px;
    }
    .bill-to { min-width: 0; }
    .bill-to strong { display: block; font-size: 14px; font-weight: 600; margin-bottom: 9px; }
    .bill-to span {
      display: block; font-size: 12px; color: var(--placeholder);
      line-height: 1.5; margin-bottom: 5px; white-space: pre-line; overflow-wrap: anywhere;
    }
    /* Keep the date group aligned to the right edge of the quote card. */
    .dates { min-width: 0; width: min(100%, 195px); justify-self: end; }
    .date-line { display: grid; grid-template-columns: 76px minmax(0,1fr); gap: 7px; align-items: start; font-size: 12px; }
    .date-line + .date-line { margin-top: 9px; }
    .date-line strong { font-weight: 600; white-space: normal; text-align: right; }
    .date-line span { min-width: 0; color: var(--placeholder); line-height: 1.5; text-align: right; }
    .document-card { --financial-amount-inset: 20px; }
    .item-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .item-table col:nth-child(1) { width: 42.857%; }
    .item-table col:nth-child(2) { width: 9.524%; }
    .item-table col:nth-child(3), .item-table col:nth-child(4) { width: 23.810%; }
    .item-table th, .item-table td {
      padding: 13px 4px; overflow-wrap: anywhere; vertical-align: middle;
      font-size: 12px; font-weight: 500; line-height: 1.45;
    }
    .item-table th { background: var(--primary); color: #fff; padding-top: 10px; padding-bottom: 10px; }
    .item-table th:first-child, .item-table td:first-child { padding-left: 20px; text-align: left; }
    .item-table th:last-child, .item-table td:last-child { padding-right: var(--financial-amount-inset); text-align: right; }
    .item-table th:not(:first-child), .item-table td:not(:first-child) { text-align: center; }
    .item-table th:nth-child(3), .item-table td:nth-child(3),
    .item-table th:last-child, .item-table td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
    .item-table td { color: var(--placeholder); }
    .item-table td:first-child { color: var(--ink); font-size: 10px; }
    .item-table td + td, .item-table th + th { border-left: 1px solid var(--table-lines); }
    .item-table tbody tr + tr td { border-top: 1px solid var(--table-lines); }
    /* Table column 3 (Unit Price) + column 4 (Total): 2 / 4.2 of table width.
       Amounts end at the same 20px inset as the Total cells above. */
    .summary { width: min(100%, 360px); margin: 10px 0 0 auto; }
    .summary-row {
      display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr);
      column-gap: 8px; align-items: start;
      padding: 6px var(--financial-amount-inset) 6px 8px; font-size: 12px; line-height: 1.5;
    }
    .summary-row .summary-label { min-width: 0; color: var(--placeholder); text-align: right; }
    .summary-row .summary-amount { min-width: 0; color: var(--ink); text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .summary-row.grand-total { background: var(--primary); }
    .summary-row.grand-total .summary-label, .summary-row.grand-total .summary-amount { color: #fff; }
    .signature-fields { display: flex; gap: 20px; padding: 80px 20px 25px; }
    .signature-field { flex: 1; min-width: 0; }
    .signature-line { height: 2px; background: var(--placeholder); }
    .signature-caption { margin-top: 7px; font-size: 10px; color: var(--placeholder); }
    .payment-card { margin-top: 20px; padding: 15px; }
    .section-title { margin: 0; font-size: 15px; font-weight: 600; line-height: 1.4; }
    .payment-status { margin: 5px 0 20px; font-size: 12px; }
    .payment-hint { margin: 0; color: var(--placeholder); font-size: 12px; line-height: 1.5; }
    .payment-fields { margin-top: 12px; display: grid; gap: 6px; }
    .payment-field span { display: block; font-size: 10px; line-height: 1.45; }
    .payment-field span + span { color: var(--placeholder); white-space: pre-wrap; overflow-wrap: anywhere; }
    .terms-section { margin-top: 20px; padding: 0; }
    .terms-section h2 { margin: 0 0 15px; font-size: 15px; font-weight: 600; line-height: 1.4; }
    .terms-section p { margin: 0; font-size: 14px; line-height: 1.5; color: var(--ink); white-space: pre-wrap; overflow-wrap: anywhere; font-weight: 500; }
    /* Same responsive thresholds as Flutter's document sections: bill-to
       stacks when its inner card is below 340px; table narrows below 360px. */
    @media (max-width: 600px) {
      /* Readable percentages and totals on narrow customer devices. */
      .summary { width: min(100%, 290px); margin-right: 0; }
      .summary-row { grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); }
      .summary-row .summary-label { text-align: left; }
    }
    @media (max-width: 421px) {
      .billing-section { grid-template-columns: minmax(0,1fr); gap: 15px; }
      .dates { width: min(100%, 195px); }
    }
    @media (max-width: 401px) {
      .item-table th, .item-table td { font-size: 10px; }
      .item-table th:first-child, .item-table td:first-child { padding-left: 8px; }
      .document-card { --financial-amount-inset: 6px; }
    }
    /* Screen rendition of the Swiss receipt and payment part. The
       downloadable bank-format PDF is still the authoritative paper slip. */
    .swiss-payment-card { color:#122536; padding:15px; }
    .swiss-payment-slip { display:grid;grid-template-columns:29.524% minmax(0,1fr);
      margin-top:10px;border:1px solid #111;color:#000;background:#fff;
      font:400 12px/1.3 Arial,Helvetica,sans-serif;letter-spacing:0; }
    .swiss-payment-slip h3 { margin:0 0 12px;font-size:15px;font-weight:700; }
    .swiss-receipt { min-width:0;display:flex;flex-direction:column;position:relative;
      padding:12px;border-right:1px solid #111;font-size:10px; }
    .swiss-payment-main { display:grid;grid-template-columns:minmax(0,40%) minmax(0,1fr);
      min-width:0;gap:12px;padding:12px; }
    .swiss-code-column,.swiss-payment-addresses { min-width:0; }
    .swiss-code-column { display:flex;flex-direction:column; }
    .swiss-payment-code { display:block;width:100%;max-width:224px;height:auto;
      aspect-ratio:1;object-fit:contain;background:#fff; }
    .swiss-field { margin:0 0 8px;overflow-wrap:anywhere; }
    .swiss-field strong,.swiss-money strong { display:block;font-size:.85em;font-weight:700; }
    /* Both money blocks share the same bottom inset, type metrics and
       column spacing, independently of QR or address content height. */
    .swiss-money { display:flex;gap:14px;flex-wrap:wrap;margin-top:auto;padding-top:12px;
      margin-bottom:24px;font-size:12px;line-height:1.3;font-variant-numeric:tabular-nums; }
    .swiss-money span { display:block;white-space:nowrap; }
    .swiss-acceptance { position:absolute;right:12px;bottom:12px;text-align:right;font-size:9px;font-weight:700; }
    .swiss-empty-payer { min-height:52px;width:100%;margin-top:5px;
      background:linear-gradient(#111,#111) left top/12px 1px no-repeat,
        linear-gradient(#111,#111) left top/1px 12px no-repeat,
        linear-gradient(#111,#111) right top/12px 1px no-repeat,
        linear-gradient(#111,#111) right top/1px 12px no-repeat,
        linear-gradient(#111,#111) left bottom/12px 1px no-repeat,
        linear-gradient(#111,#111) left bottom/1px 12px no-repeat,
        linear-gradient(#111,#111) right bottom/12px 1px no-repeat,
        linear-gradient(#111,#111) right bottom/1px 12px no-repeat; }
    .swiss-payment-actions { margin-top:9px;font-size:12px;color:#475467; }
    .swiss-payment-actions p { margin:0 0 6px; }
    .swiss-payment-actions a { color:var(--primary);font-weight:600; }
    @media screen and (max-width:600px) {
      .swiss-payment-slip { grid-template-columns:minmax(0,1fr); }
      .swiss-payment-main { grid-row:1;grid-template-columns:minmax(0,1fr); }
      .swiss-payment-code { width:224px;max-width:100%;margin:0 auto; }
      .swiss-code-column .swiss-money { justify-content:center;margin-bottom:0; }
      .swiss-receipt { border-right:0;border-top:1px solid #111; }
    }
    @media print {
      @page { size: A4; margin: 12mm; }
      body { background: #fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
      main { max-width: none; padding:0; }
      .screen-header { display:none; }
      .document-card { overflow:visible; }
      .document-top { padding:8px 12px 0; }
      .billing-section { padding:8px 12px 10px; grid-template-columns:minmax(0,1fr) minmax(0,1fr); }
      .item-table th,.item-table td { padding-top:5px;padding-bottom:5px; }
      .summary { width: min(100%, 85mm); margin-top:5px; }
      .summary-row { padding-top:3px;padding-bottom:3px; }
      .signature-fields { padding:30px 12px 8px; }
      .invoice-preview .invoice-signature-value { height:48px; }
      .terms-section { margin-top:8px; }
      .terms-section h2 { margin:0 0 4px; }
      .terms-section p { font-size:11px;line-height:1.3; }
      .payment-card { margin-top:8px; padding:8px; }
      .swiss-payment-slip { margin-top:5px; }
      .swiss-payment-actions a,.customer-signing-interactive,.invoice-signed { display:none !important; }
      .swiss-payment-actions { font-size:8px;margin-top:3px; }
      .swiss-payment-main { gap:6px;padding:8px; }
      .swiss-receipt { padding:8px; }
      .swiss-acceptance { right:8px;bottom:8px; }
      .swiss-payment-slip h3 { margin-bottom:6px; }
      .swiss-field { margin-bottom:5px; }
      .swiss-payment-code { max-width:190px; }
      .swiss-empty-payer { min-height:34px; }
      .payment-card, .terms-section, .signature-fields { break-inside: avoid; }
      .item-table thead { display: table-header-group; }
      .item-table tr { break-inside: avoid; }
    }
  </style>
