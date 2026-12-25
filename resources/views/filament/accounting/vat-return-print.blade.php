<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('VAT return') }} — {{ $from->toDateString() }} – {{ $until->toDateString() }}</title>
    <style>
        @page { size: A4; margin: 16mm 12mm; }
        * { box-sizing: border-box; }
        @include('filament.partials.print-document-base-styles')
        h2 { font-size: 11.5pt; margin: 22px 0 6px; }
        th { text-align: start; font-size: 9.5pt; border-bottom: 1.5px solid #111; padding: 6px 4px; }
        td { padding: 5px 4px; border-bottom: 1px solid #e5e5e5; vertical-align: top; }
        .amount, th.amount { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .entries { font-size: 9pt; }
        .nowrap { white-space: nowrap; }
        tr.total td { border-top: 1.5px solid #111; font-weight: 700; }
        .signatures { display: flex; gap: 40px; margin-top: 50px; break-inside: avoid; }
        .signatures div { flex: 1; border-top: 1px solid #111; padding-top: 6px; font-size: 9.5pt; }
        @include('filament.partials.print-toolbar-styles')
    </style>
    {{ \App\Support\Currency::fontLink() }}
    @include('filament.partials.print-at-once')
</head>
<body>
    <div class="no-print">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
    </div>

    <header>
        <div>
            <div class="office">{{ $company->displayName() }}</div>
            <div class="muted">{{ __('Tax registration number (TRN)') }}: {{ $company->trn ?: '—' }}</div>
        </div>
        <div class="meta">
            <h1>{{ __('VAT return') }}</h1>
            <div class="muted">{{ __('Period') }}: {{ \App\Support\Dates::date($from) }} – {{ \App\Support\Dates::date($until) }}</div>
        </div>
    </header>

    <p>{{ $standing }}</p>

    <table>
        <thead>
            <tr>
                <th>{{ __('Box') }}</th>
                <th>{{ __('Description') }}</th>
                <th class="amount">{{ __('Amount') }} ({{ \App\Support\Currency::symbol() }})</th>
                <th class="amount">{{ __('VAT amount') }} ({{ \App\Support\Currency::symbol() }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr @class(['total' => $row['total']])>
                    <td>{{ $row['box'] }}</td>
                    <td>{{ $row['name'] }}</td>
                    <td class="amount">{{ $row['net'] === null ? '' : number_format($row['net'], 2) }}</td>
                    <td class="amount">{{ number_format($row['vat'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>{{ __('Entries') }}</h2>
    @if ($entries->isEmpty())
        <p class="muted">{{ __('No VAT in this period') }}</p>
    @else
        <table class="entries">
            <thead>
                <tr>
                    <th>{{ __('Date') }}</th>
                    <th>{{ __('Kind') }}</th>
                    <th>{{ __('VAT') }}</th>
                    <th>{{ __('Emirate') }}</th>
                    <th>{{ __('Description') }}</th>
                    <th>{{ __('Voucher') }}</th>
                    <th class="amount">{{ __('Amount') }}</th>
                    <th class="amount">{{ __('VAT amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr>
                        <td class="nowrap">{{ \App\Support\Dates::date($entry->date) }}</td>
                        <td>{{ $entry->side === \App\Models\VatEntry::OUTPUT ? __('Sales') : __('Expenses') }}</td>
                        <td>{{ $entry->code->getLabel() }}</td>
                        <td>{{ $entry->byEmirate() ? \App\Services\Accounting\SupplyEmirate::label($entry->emirate) : '—' }}</td>
                        <td>{{ implode(' — ', array_filter([$entry->party?->name, $entry->description])) ?: '—' }}</td>
                        <td class="nowrap">{{ $entry->voucher?->number() ?? __('Before the books') }}</td>
                        <td class="amount">{{ number_format((float) $entry->net, 2) }}</td>
                        <td class="amount">{{ number_format((float) $entry->vat, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="signatures">
        <div>{{ __('Prepared by') }}:</div>
        <div>{{ __('Approved by') }}:</div>
    </div>
</body>
</html>
