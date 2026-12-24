@php
    $note = $document->kind->reduces();
    // Each heading in both languages, whichever the reader's is: the invoice is the customer's.
    $both = fn (string $key): string => e(__($key, [], 'en')).' <span lang="ar" dir="rtl">'.e(__($key, [], 'ar')).'</span>';
    $money = fn ($amount): string => number_format((float) $amount, 2);
    $rate = (string) \App\Support\Vat::rate();
@endphp
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $document->kind->getLabel() }} — {{ $document->displayNumber() }}</title>
    <style>
        @page { size: A4; margin: 16mm 14mm; }
        * { box-sizing: border-box; }
        @include('filament.partials.print-document-base-styles')
        [lang="ar"] { font-weight: inherit; color: #555; margin-inline-start: 4px; unicode-bidi: isolate; }
        .title { text-align: center; font-size: 16pt; font-weight: 700; margin: 14px 0; }
        .sides { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-bottom: 16px; }
        .label { color: #555; font-size: 9pt; }
        .facts td { border: none; padding: 2px 4px; }
        .lines th { text-align: start; font-size: 9pt; border-bottom: 1.5px solid #111; padding: 6px 4px; vertical-align: bottom; }
        .lines th span { display: block; margin: 0; text-align: left; }
        .lines th.amount span { text-align: right; }
        .lines td { padding: 6px 4px; border-bottom: 1px solid #e5e5e5; vertical-align: top; white-space: pre-line; }
        .amount, .lines th.amount { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .totals { margin-inline-start: auto; width: 60%; margin-top: 10px; }
        .totals td { border: none; padding: 4px; }
        .totals .grand td { border-top: 2px solid #111; font-weight: 700; font-size: 12pt; }
        .payment { margin-top: 24px; white-space: pre-line; }
        .draft { text-align: center; color: #b00; font-weight: 700; letter-spacing: 2px; }
        @include('filament.partials.print-toolbar-styles')
    </style>
</head>
<body>
    <div class="no-print">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    <header>
        <div>
            <div class="office">{{ $company['name'] }}</div>
            @if (filled($company['name_ar']))<div class="office" lang="ar" dir="rtl">{{ $company['name_ar'] }}</div>@endif
            <div class="muted" style="white-space: pre-line">{{ $company['invoice_address'] }}</div>
            @if (filled($company['trn']))<div>TRN: {{ $company['trn'] }}</div>@endif
        </div>
    </header>

    @unless ($document->isPosted())<div class="draft">DRAFT · مسودة</div>@endunless
    <div class="title">{{ $note ? 'Tax Credit Note' : 'Tax Invoice' }} <span lang="ar" dir="rtl">{{ $note ? 'إشعار دائن ضريبي' : 'فاتورة ضريبية' }}</span></div>

    <div class="sides">
        <div>
            <div class="label">{!! $both('Customer') !!}</div>
            <strong>{{ $customer['name'] }}</strong>
            @if (filled($customer['name_en']) && $customer['name_en'] !== $customer['name'])<div>{{ $customer['name_en'] }}</div>@endif
            <div style="white-space: pre-line">{{ $customer['address'] }}</div>
            @if (filled($customer['trn']))<div>TRN: {{ $customer['trn'] }}</div>@endif
        </div>
        <table class="facts">
            <tr><td class="label">{!! $both('Number') !!}</td><td>{{ $document->displayNumber() }}</td></tr>
            <tr><td class="label">{!! $both('Date of issue') !!}</td><td>{{ $document->date->format('d/m/Y') }}</td></tr>
            @if ($document->supply_date && ! $document->supply_date->isSameDay($document->date))
                <tr><td class="label">{!! $both('Date of supply') !!}</td><td>{{ $document->supply_date->format('d/m/Y') }}</td></tr>
            @endif
            @if ($document->due_date)
                <tr><td class="label">{!! $both('Due date') !!}</td><td>{{ $document->due_date->format('d/m/Y') }}</td></tr>
            @endif
            @if ($document->credits)
                <tr><td class="label">{!! $both('Original invoice') !!}</td><td>{{ $document->credits->displayNumber() }} — {{ $document->credits->date->format('d/m/Y') }}</td></tr>
            @endif
            @if ($document->reference)
                <tr><td class="label">{!! $both('Reference') !!}</td><td>{{ $document->reference }}</td></tr>
            @endif
        </table>
    </div>

    @if ($document->description)<p>{{ $note ? __('Reason', [], 'en').': ' : '' }}{{ $document->description }}</p>@endif

    <table class="lines">
        <thead>
            <tr>
                <th>{!! $both('Description') !!}</th>
                <th class="amount">{!! $both('Quantity') !!}</th>
                <th class="amount">{!! $both('Unit price') !!}</th>
                <th class="amount">{!! $both('Before VAT') !!}</th>
                <th class="amount">{!! $both('VAT rate') !!}</th>
                <th class="amount">{!! $both('VAT amount') !!}</th>
                <th class="amount">{!! $both('Total') !!}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($document->lines as $line)
                <tr>
                    <td>{{ $line->description }}</td>
                    <td class="amount">{{ rtrim(rtrim((string) $line->quantity, '0'), '.') }}</td>
                    <td class="amount">{{ $money($line->unit_price) }}</td>
                    <td class="amount">{{ $money($line->net) }}</td>
                    <td class="amount">{{ match ($line->vat_code) {
                        \App\Enums\VatCode::STANDARD => $rate.'%',
                        \App\Enums\VatCode::ZERO => '0%',
                        \App\Enums\VatCode::EXEMPT => 'Exempt',
                        default => '—',
                    } }}</td>
                    <td class="amount">{{ $money($line->vat) }}</td>
                    <td class="amount">{{ $money($line->total()) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>{!! $both('Total before VAT') !!}</td><td class="amount">AED {{ $money($document->net) }}</td></tr>
        <tr><td>{!! $both('VAT amount') !!}</td><td class="amount">AED {{ $money($document->vat) }}</td></tr>
        <tr class="grand"><td>{!! $both($note ? 'Total credited' : 'Total payable') !!}</td><td class="amount">AED {{ $money($document->total) }}</td></tr>
    </table>

    @if (! $note && filled($company['invoice_payment_details']))
        <div class="payment"><span class="label">{!! $both('Payment details') !!}</span>
{{ $company['invoice_payment_details'] }}</div>
    @endif
</body>
</html>
