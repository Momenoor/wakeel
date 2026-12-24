@php
    // The office's own design (English, as its invoices always were), whatever the reader's language.
    $note = $document->kind->reduces();
    $money = fn ($amount): string => number_format((float) $amount, 2);
    $rateOf = fn (\App\Enums\VatCode $code): string => match ($code) {
        \App\Enums\VatCode::STANDARD => 'VAT@'.number_format(\App\Support\Vat::rate(), 1).'%',
        \App\Enums\VatCode::ZERO => 'VAT@0.0%',
        \App\Enums\VatCode::EXEMPT => 'Exempt',
        default => 'Out of scope',
    };
    $byRate = $document->lines->groupBy(fn ($line): string => $rateOf($line->vat_code));
    $number = $note ? 'CREDIT NOTE NO.' : 'INVOICE NO.';
@endphp
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $document->displayNumber() }} — {{ $customer['name'] }}</title>
    <style>
        @page { size: A4; margin: 12mm; }
        * { box-sizing: border-box; }
        @include('filament.partials.print-document-base-styles')
        body { font-family: Calibri, Carlito, "Segoe UI", Arial, "Noto Naskh Arabic", sans-serif; font-size: 11.5pt; line-height: 1.35; color: #000; max-width: 186mm; margin: 0 auto; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table { margin: 0; }
        .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10mm; }
        .logo { display: block; max-width: 74mm; max-height: 22mm; margin-bottom: 2mm; }
        .from { padding-left: 2mm; }
        .pre { white-space: pre-line; }
        .title { font: 700 23pt/1.2 Arial, Helvetica, sans-serif; text-align: center; margin: 0 0 2mm; text-transform: uppercase; }
        .facts { width: 72mm; flex: none; }
        .facts td, .to td, .box > tbody > tr > td, .box > thead > tr > th { border: 1.2px solid #000; }
        .facts td { text-align: center; padding: 1.4mm 2mm; width: 50%; }
        .to { width: 92mm; margin: 3mm 0 4.5mm; }
        .to td { padding: 1mm; }
        .to .head { padding: 1.4mm 4mm; border-bottom: 3.5px double #000; }
        .to .who { height: 30mm; vertical-align: top; font-weight: 700; }
        .to .who div { font-weight: 400; }
        .box { table-layout: fixed; }
        .box th { font-weight: 400; font-size: 13pt; padding: 1mm; }
        .box td { padding: 1mm; vertical-align: top; }
        .box > tbody > tr.lines > td { border-top: none; border-bottom: none; padding: 1mm 1mm 1.5mm; }
        .box > tbody > tr.space > td { border-top: none; height: 34mm; }
        .lines .amount { padding-right: 3.5mm !important; }
        .amount { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .small { font-size: 10pt; }
        .vat { font-size: 10pt; }
        .vat td, .vat th { border: none; text-align: center; padding: .4mm 1mm; font-size: 10pt; font-weight: 400; }
        .vat thead th { border-bottom: 1.2px solid #000; padding: 1mm; }
        .vat tbody tr:first-child td { padding-top: 3mm; }
        .vat .caption { font-size: 12pt; }
        .box > tbody > tr > td.flush { padding: 0; }
        .sum td { border-bottom: 1.2px solid #000; padding: 1.7mm 2mm 1.7mm 4mm; vertical-align: middle; }
        .sum tr:last-child td { border-bottom: none; }
        .sum td:first-child { font: 700 11pt Arial, Helvetica, sans-serif; }
        .thanks { text-align: center; vertical-align: middle !important; height: 16mm; }
        .bank { font-weight: 700; height: 40mm; }
        .sign { text-align: center; vertical-align: bottom !important; }
        .sign img { display: block; max-width: 40mm; max-height: 33mm; margin: 0 auto 1mm; }
        .foot { text-align: center; font-family: "Times New Roman", Times, serif; margin-top: 1.5mm; }
        .draft { text-align: center; color: #b00; font-weight: 700; letter-spacing: 2px; }
        @include('filament.partials.print-toolbar-styles')
    </style>
</head>
<body>
    <div class="no-print">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    @unless ($document->isPosted())<div class="draft">DRAFT</div>@endunless

    <div class="top">
        <div>
            @if ($logo)<img class="logo" src="{{ $logo }}" alt="{{ $company['name'] }}">@endif
            <div class="from">
                {{-- The logo names it as it is known; the invoice, as it is registered. --}}
                <strong>{{ $company['name'] }}</strong>
                <div class="pre">{{ $company['invoice_address'] }}</div>
                @if (filled($company['trn']))<div>TRN: <strong>{{ $company['trn'] }}</strong></div>@endif
                @if (filled($company['invoice_email']))<div>EMAIL: {{ $company['invoice_email'] }}</div>@endif
            </div>
        </div>
        <div>
            <h1 class="title">{{ $note ? 'Tax Credit Note' : 'Tax Invoice' }}</h1>
            <table class="facts">
                <tr><td>{{ $number }}</td><td>{{ $document->displayNumber() }}</td></tr>
                <tr><td>Date</td><td>{{ $document->date->format('d/m/Y') }}</td></tr>
                @if ($document->supply_date && ! $document->supply_date->isSameDay($document->date))
                    <tr><td>Date of supply</td><td>{{ $document->supply_date->format('d/m/Y') }}</td></tr>
                @endif
                @if (! $note && $document->due_date && ! $document->due_date->isSameDay($document->date))
                    <tr><td>Due date</td><td>{{ $document->due_date->format('d/m/Y') }}</td></tr>
                @endif
                @if ($document->credits)
                    <tr><td>Invoice</td><td>{{ $document->credits->displayNumber() }}<br>{{ $document->credits->date->format('d/m/Y') }}</td></tr>
                @endif
                @if ($document->reference)
                    <tr><td>Reference</td><td>{{ $document->reference }}</td></tr>
                @endif
            </table>
        </div>
    </div>

    <table class="to">
        <tr><td class="head" colspan="2">{{ $note ? 'Credit TO' : 'Invoice TO' }}</td></tr>
        <tr>
            <td class="who" colspan="2">
                <bdi>{{ $customer['name'] }}</bdi>
                @if (filled($customer['name_en']) && $customer['name_en'] !== $customer['name'])<br><bdi>{{ $customer['name_en'] }}</bdi>@endif
                <div class="pre"><bdi>{{ $customer['address'] }}</bdi></div>
            </td>
        </tr>
        <tr><td style="width: 21mm; white-space: nowrap; padding-left: 2mm">Cust TRN:</td><td><strong>{{ $customer['trn'] }}</strong></td></tr>
    </table>

    <table class="box">
        <colgroup><col style="width: 68%"><col style="width: 32%"></colgroup>
        <thead><tr><th>Description</th><th>Amount</th></tr></thead>
        <tbody>
            @if ($document->description)
                <tr class="lines"><td>{{ $note ? 'Reason: ' : '' }}<bdi>{{ $document->description }}</bdi></td><td></td></tr>
            @endif
            @foreach ($document->lines as $line)
                <tr class="lines">
                    <td>
                        <bdi class="pre">{{ $line->description }}</bdi>
                        @if ((float) $line->quantity !== 1.0)<div class="small">{{ rtrim(rtrim((string) $line->quantity, '0'), '.') }} × {{ $money($line->unit_price) }}</div>@endif
                        @if ($byRate->count() > 1)<div class="small">{{ $rateOf($line->vat_code) }}</div>@endif
                    </td>
                    <td class="amount">{{ $money($line->net) }}</td>
                </tr>
            @endforeach
            <tr class="space"><td></td><td></td></tr>
            <tr>
                <td class="flush">
                    <table class="vat">
                        <thead>
                            <tr><th class="caption" colspan="3">VAT Summary</th></tr>
                            <tr><th>Rate</th><th>{{ $document->currency }} VAT</th><th>{{ $document->currency }} NET</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($byRate as $rate => $lines)
                                <tr><td>{{ $rate }}</td><td>{{ $money($lines->sum('vat')) }}</td><td>{{ $money($lines->sum('net')) }}</td></tr>
                            @endforeach
                            <tr><td>TOTALS</td><td>{{ $money($document->vat) }}</td><td>{{ $money($document->net) }}</td></tr>
                        </tbody>
                    </table>
                </td>
                <td class="flush" rowspan="2">
                    <table class="sum">
                        <tr><td>Subtotal</td><td class="amount">{{ $document->currency }} {{ $money($document->net) }}</td></tr>
                        <tr><td>VAT</td><td class="amount">{{ $document->currency }} {{ $money($document->vat) }}</td></tr>
                        <tr><td>{{ $note ? 'Total credited' : 'Total' }}</td><td class="amount">{{ $document->currency }} {{ $money($document->total) }}</td></tr>
                        @unless ($note)
                            @if ($credited > 0)<tr><td>Credited</td><td class="amount">{{ $document->currency }} {{ $money($credited) }}</td></tr>@endif
                            <tr><td>Payments</td><td class="amount">{{ $document->currency }} {{ $money($paid) }}</td></tr>
                            <tr><td>Balance Due</td><td class="amount">{{ $document->currency }} {{ $money($open) }}</td></tr>
                        @endunless
                        {{-- The law wants the VAT in dirhams, with the rate, whatever the invoice is in. --}}
                        @if ($document->isForeign())
                            <tr><td>Rate</td><td class="amount">1 {{ $document->currency }} = AED {{ \App\Support\Currency::rate($document->rate) }}</td></tr>
                            <tr><td>VAT in AED</td><td class="amount">AED {{ $money($document->base_vat) }}</td></tr>
                            <tr><td>Total in AED</td><td class="amount">AED {{ $money($document->base_total) }}</td></tr>
                        @endif
                    </table>
                </td>
            </tr>
            <tr><td class="thanks">{{ $note ? '' : 'Thank you for your business.' }}</td></tr>
            <tr>
                <td class="bank">@if (! $note && filled($company['invoice_payment_details']))Company's Bank Details:<div class="pre">{{ $company['invoice_payment_details'] }}</div>@endif</td>
                <td class="sign">@if ($stamp)<img src="{{ $stamp }}" alt="">@endif Authorised Signatory</td>
            </tr>
        </tbody>
    </table>
    <div class="foot">This is a Computer Generated {{ $note ? 'Credit Note' : 'Invoice' }}</div>
</body>
</html>
