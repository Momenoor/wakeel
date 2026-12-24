<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $voucher->kind->getLabel() }} — {{ $voucher->number() }}</title>
    {{-- As the payroll's voucher: styles of its own, and mirrored in Arabic by logical properties. --}}
    <style>
        @page { size: A4; margin: 18mm 14mm; }
        * { box-sizing: border-box; }
        @include('filament.partials.print-document-base-styles')
        th { text-align: start; font-size: 9.5pt; border-bottom: 1.5px solid #111; padding: 6px 4px; }
        td { padding: 5px 4px; border-bottom: 1px solid #e5e5e5; vertical-align: top; }
        .amount, th.amount { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .detail { color: #555; }
        tr.total td { border-top: 2px solid #111; border-bottom: none; font-weight: 700; padding-top: 8px; }
        .signatures { display: flex; gap: 40px; margin-top: 60px; }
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
            <div class="office">{{ $voucher->company->displayName() }}</div>
            <div class="muted">{{ $voucher->status->getLabel() }}</div>
        </div>
        <div class="meta">
            <h1>{{ $voucher->kind->getLabel() }}</h1>
            <div class="muted">{{ __('Number') }}: {{ $voucher->number() }}</div>
            <div class="muted">{{ __('Date') }}: {{ \App\Support\Dates::date($voucher->date) }}</div>
            @if ($voucher->reference)
                <div class="muted">{{ __('Reference') }}: {{ $voucher->reference }}</div>
            @endif
        </div>
    </header>

    <p>{{ $voucher->description }}</p>

    <table>
        <thead>
            <tr>
                <th>{{ __('Account') }}</th>
                <th class="amount">{{ __('Debit') }} ({{ \App\Support\Currency::symbol() }})</th>
                <th class="amount">{{ __('Credit') }} ({{ \App\Support\Currency::symbol() }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr @class(['total' => $row['total'] ?? false])>
                    <td>
                        {{ $row['account'] }}
                        @if ($detail = implode(' — ', array_filter([$row['party'] ?? null, $row['matter'] ?? null, $row['description'] ?? null])))
                            <div class="detail">{{ $detail }}</div>
                        @endif
                    </td>
                    <td class="amount">{{ $row['debit'] ? number_format($row['debit'], 2) : '—' }}</td>
                    <td class="amount">{{ $row['credit'] ? number_format($row['credit'], 2) : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="signatures">
        <div>{{ __('Prepared by') }}: {{ $voucher->creator?->name }}</div>
        <div>{{ __('Approved by') }}: {{ $voucher->approver?->name }}</div>
        <div>{{ __('Posted by') }}: {{ $voucher->poster?->name }}</div>
    </div>
</body>
</html>
