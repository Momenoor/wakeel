@php
    // The office's own receivable voucher (English, as it always was), whatever the reader's language.
    $company = $entry->company;
    $dirhams = fn ($amount): string => ((float) $amount < 0 ? '-' : '').number_format(intdiv((int) round(abs((float) $amount) * 100), 100));
    $fils = fn ($amount): string => sprintf('%02d', (int) round(abs((float) $amount) * 100) % 100);
    $method = match ($entry->method) {
        \App\Enums\MoneyMethod::CHEQUE => 'Cheque',
        \App\Enums\MoneyMethod::TRANSFER => 'Bank transfer',
        \App\Enums\MoneyMethod::CASH => 'Cash',
        \App\Enums\MoneyMethod::CARD => 'Card',
    };
@endphp
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $entry->displayNumber() }} — {{ $entry->party?->name }}</title>
    <style>
        @page { size: A4; margin: 14mm 16mm; }
        * { box-sizing: border-box; }
        @include('filament.partials.print-document-base-styles')
        body { font-family: "Century Gothic", Questrial, "Segoe UI", Arial, "Noto Naskh Arabic", sans-serif; font-size: 10.5pt; line-height: 1.35; color: #000; max-width: 176mm; margin: 0 auto; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        table { margin: 0; }
        .voucher { border: solid #000; border-width: 0 3px 3px; padding: 1.5mm 3.5mm 4mm; }
        .top { display: flex; align-items: stretch; }
        .top .brand { width: 68mm; flex: none; }
        .logo { display: block; max-width: 65mm; max-height: 16mm; }
        .title { flex: 1; display: flex; align-items: center; justify-content: flex-end; font-size: 21pt; font-weight: 700; border-bottom: 3px solid #000; padding: 1mm 1mm 3mm; min-height: 16mm; }
        .who { display: flex; justify-content: space-between; align-items: flex-start; padding: 1mm 1mm 3mm; border-bottom: 1.2px solid #000; }
        .who .name { font-size: 13.5pt; font-weight: 700; }
        .facts { width: 66mm; flex: none; margin-top: 1.5mm; font-size: 9pt; }
        .facts td { padding: .2mm 1mm; text-align: center; }
        .grey { color: #555; font-weight: 700; font-size: 9pt; }
        .facts td.grey { text-align: right; width: 14mm; white-space: nowrap; }
        .from { display: flex; gap: 6mm; align-items: baseline; padding: 2mm 2mm .5mm; border-bottom: 3px solid #000; font-weight: 700; margin-bottom: 5mm; }
        .from .party { flex: 1; }
        .from .grey { white-space: nowrap; }
        .items { table-layout: fixed; }
        .items th { background: #d4d4d4; font-size: 8.5pt; padding: .8mm; }
        .items th.light { background: #e5e5e5; }
        .items th.sub { font-weight: 400; }
        .items td { background: #fcfcfc; padding: 1.5mm 3mm; vertical-align: top; }
        .items tr:first-child td { padding-top: 4mm; }
        .items td.num { text-align: right; font-variant-numeric: tabular-nums; font-size: 9.5pt; padding-right: 0; }
        .items td.fils { text-align: center; font-size: 9.5pt; }
        .items .being { padding-left: 6mm; }
        .items .space td { height: 12mm; }
        .items .total td { background: #ececec; font-weight: 700; font-size: 9pt; padding-top: 1.5mm; }
        .small { font-size: 9pt; }
        .thanks { text-align: center; color: #555; font-weight: 700; font-size: 8.5pt; margin: 4mm 0 5mm; }
        .signs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14mm; }
        .signs div { position: relative; height: 13mm; border-bottom: 2px solid #000; text-align: center; font-weight: 700; font-size: 8.5pt; margin: 0 1mm; }
        .signs img { position: absolute; left: 50%; top: -8mm; transform: translateX(-50%); max-width: 36mm; max-height: 25mm; mix-blend-mode: multiply; }
        .mark { text-align: center; color: #b00; font-weight: 700; letter-spacing: 2px; }
        @include('filament.partials.print-toolbar-styles')
    </style>
</head>
<body>
    <div class="no-print">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    @unless ($entry->isPosted())<div class="mark">{{ $entry->status === \App\Enums\BookEntryStatus::CANCELLED ? 'CANCELLED' : 'DRAFT' }}</div>@endunless

    <div class="voucher">
        <div class="top">
            <div class="brand">@if ($logo)<img class="logo" src="{{ $logo }}" alt="{{ $company->name }}">@endif</div>
            <div class="title">Receivable Voucher</div>
        </div>
        <div class="who">
            <div class="name">{{ $company->name }}</div>
            <table class="facts">
                <tr><td class="grey">Date:</td><td>{{ $entry->date->locale('en')->translatedFormat('F j, Y') }}</td></tr>
                <tr><td class="grey">Serial No:</td><td><strong>{{ $entry->displayNumber() }}</strong></td></tr>
            </table>
        </div>
        <div class="from">
            <span class="grey">Received From:</span>
            <span class="party"><bdi>{{ $entry->party?->legal_name ?: $entry->party?->name }}</bdi></span>
            <span>{{ $method }}{{ filled($entry->reference) ? ' No. '.$entry->reference : '' }}</span>
        </div>

        <table class="items">
            <colgroup><col style="width: 71%"><col style="width: 16%"><col style="width: 13%"></colgroup>
            <thead>
                <tr><th rowspan="2">Particulars</th><th class="light" colspan="2">Amount</th></tr>
                <tr><th class="light sub">{{ $entry->isForeign() ? $entry->currency : 'Dirhams' }}</th><th class="light sub">{{ $entry->isForeign() ? '' : 'Fils' }}</th></tr>
            </thead>
            <tbody>
                @foreach ($entry->lines as $line)
                    @php($what = $line->description ?: $line->document?->description ?: $line->document?->lines->first()?->description)
                    <tr>
                        <td class="being">
                            @if ($loop->first)<strong>Being:</strong>@endif
                            <bdi>{{ $what ?: ($line->document ? 'Invoice '.$line->document->displayNumber() : $entry->description) }}</bdi>
                            @if ($what && $line->document)<div class="small">Invoice {{ $line->document->displayNumber() }}</div>@endif
                        </td>
                        <td class="num">{{ $dirhams($line->total()) }}</td>
                        <td class="fils">{{ $fils($line->total()) }}</td>
                    </tr>
                @endforeach
                <tr class="space"><td><bdi>{{ $entry->description }}</bdi></td><td></td><td></td></tr>
                <tr class="total">
                    <td><div style="display: flex; justify-content: space-between; gap: 4mm"><span style="flex: 1; text-align: center">{{ $words === '' ? '' : ($entry->isForeign() ? $entry->currency : 'Dirhams').': '.$words.'.' }}</span><span>Total</span></div></td>
                    <td class="num">{{ $dirhams($entry->amount) }}</td>
                    <td class="fils">{{ $fils($entry->amount) }}</td>
                </tr>
                @if ($entry->isForeign())
                    <tr class="total">
                        <td><div style="text-align: right">In dirhams, at 1 {{ $entry->currency }} = AED {{ \App\Support\Currency::rate($entry->rate) }}</div></td>
                        <td class="num">{{ $dirhams($entry->base_amount) }}</td>
                        <td class="fils">{{ $fils($entry->base_amount) }}</td>
                    </tr>
                @endif
            </tbody>
        </table>

        <div class="thanks">
            Thank you for your business!
            @if (filled($company->invoice_address))<br>{{ collect(preg_split('/\R/', $company->invoice_address))->map(fn (string $line): string => trim($line, " ,\t"))->filter()->implode(', ') }}@endif
            @if (filled($company->invoice_phone) || filled($company->invoice_email))<br>{{ collect([$company->invoice_phone, filled($company->invoice_email) ? 'E '.$company->invoice_email : null])->filter()->implode(' - ') }}@endif
        </div>

        <div class="signs">
            <div>Prepared By:</div>
            <div>Approved By:</div>
            <div>Received By:@if ($stamp)<img src="{{ $stamp }}" alt="">@endif</div>
        </div>
    </div>
</body>
</html>
