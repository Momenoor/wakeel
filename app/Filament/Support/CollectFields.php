<?php

namespace App\Filament\Support;

use App\Enums\TradeDocumentKind;
use App\Models\Allocation;
use App\Models\Company;
use App\Models\Fee;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\MoneyLine;
use App\Models\TradeDocument;
use App\Services\Accounting\FeeInvoices;
use App\Services\Accounting\MatterCollections;
use App\Services\Accounting\TradeDocuments;
use App\Support\Dates;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Collection;

/**
 * Money received on a matter, wherever it is entered: the matter, its fees to tick, and who the invoice is made to
 * when a fee has none (MatterCollections::collect()).
 */
final class CollectFields
{
    /** The matter: its customer comes with it. */
    public static function matter(): Select
    {
        return BookFields::matter()
            ->live()
            ->afterStateUpdated(function (Set $set, $state): void {
                $set('fees', []);
                $set('allocations', []);
                $set('party_id', self::customer($state));
            });
    }

    /** What the matter chosen fills in. */
    public static function customer(mixed $matterId): ?int
    {
        $matter = filled($matterId) ? Matter::query()->withTrashed()->find($matterId) : null;

        return $matter ? app(FeeInvoices::class)->customerOf($matter)?->getKey() : null;
    }

    /**
     * @param  Closure(Get): ?Company  $company
     * @param  Closure(Get): float  $amount  the money received
     * @param  (Closure(Get): bool)|null  $when  whether to show them
     * @return list<Component>
     */
    public static function make(Closure $company, Closure $amount, ?Closure $when = null): array
    {
        $shown = fn (Get $get): bool => filled($get('matter_id')) && $company($get) !== null && ($when === null || $when($get));
        // Collecting on a matter is a right of its own; whoever has it not records what is collected already.
        $fees = fn (Get $get): Collection => $shown($get) && auth()->user()->can('CollectFee:Matter') ? app(MatterCollections::class)->uncollected((int) $get('matter_id')) : collect();
        $collections = fn (Get $get): Collection => $shown($get) ? self::collections($company($get), (int) $get('matter_id')) : collect();
        $ticked = fn (Get $get): Collection => $fees($get)->whereIn('id', $get('fees') ?? []);
        $chosen = fn (Get $get): Collection => $collections($get)->whereIn('id', $get('allocations') ?? []);

        return [
            CheckboxList::make('fees')
                ->label(__('Fees it is received for'))
                ->helperText(__('Each is collected on the matter, the oldest first. More than one can be ticked.'))
                ->options(fn (Get $get): array => self::feeOptions($fees($get)))
                ->live()
                ->visible(fn (Get $get): bool => $fees($get)->isNotEmpty()),
            CheckboxList::make('allocations')
                ->label(__('Already collected on the matter, and not in the books yet'))
                ->helperText(__('Tick these instead when the money is one of them: it is not collected twice.'))
                ->options(fn (Get $get): array => $collections($get)->mapWithKeys(fn (Allocation $allocation): array => [$allocation->getKey() => number_format((float) $allocation->amount, 2).' · '.Dates::date($allocation->date).' · '.$allocation->fee->type->getLabel()])->all())
                ->live()
                ->visible(fn (Get $get): bool => $collections($get)->isNotEmpty()),
            Text::make(__('Nothing is left to collect on this matter. Add its fee there first.'))
                ->color('warning')
                ->visible(fn (Get $get): bool => $shown($get) && $fees($get)->isEmpty() && $collections($get)->isEmpty()),
            Text::make(fn (Get $get): string => __('Ticked: :ticked. Received: :amount.', [
                'ticked' => number_format($ticked($get)->sum(MatterCollections::left(...)) + (float) $chosen($get)->sum('amount'), 2),
                'amount' => number_format($amount($get), 2),
            ]))
                ->color('gray')
                ->visible(fn (Get $get): bool => $ticked($get)->isNotEmpty() || $chosen($get)->isNotEmpty()),
            self::customerField(fn (Get $get): bool => $shown($get) && self::lackInvoice($company($get), $ticked($get)->concat($chosen($get)->pluck('fee'))), fn (Get $get): array => [(int) $get('matter_id')]),
            Select::make('settles_id')
                ->label(__('Owed before the books started'))
                ->helperText(__('Only when these settle a balance brought from before: it is not income again.'))
                ->options(fn (Get $get): array => $shown($get) ? self::fromBefore($company($get)) : [])
                ->searchable()
                ->visible(fn (Get $get): bool => $shown($get)
                    && $ticked($get)->concat($chosen($get)->pluck('fee'))->contains(fn (Fee $fee): bool => $fee->date->lt($company($get)->books_start_on))
                    && self::fromBefore($company($get)) !== []),
        ];
    }

    /**
     * Who the invoice is made to: a party of the matter, or any other.
     *
     * @param  Closure(Get): bool  $visible
     * @param  Closure(Get): list<int>  $matters
     */
    public static function customerField(Closure $visible, Closure $matters): Select
    {
        return BookFields::party(__('Invoice to'), 'customer')
            ->options(fn (Get $get): array => app(FeeInvoices::class)->partiesOf($matters($get)))
            ->helperText(__('A fee ticked has no invoice: it is made to them, issued, and marked paid. Issued, it can only be credited. Empty: no invoice, as for what a court pays.'))
            ->visible(fn (Get $get): bool => auth()->user()->can('Create:TradeDocument') && auth()->user()->can('Post:TradeDocument') && $visible($get));
    }

    /** Whether one of these fees can have an invoice and has none. @param Collection<int, Fee> $fees */
    public static function lackInvoice(Company $company, Collection $fees): bool
    {
        return $fees->isNotEmpty() && app(TradeDocuments::class)->feesToInvoice($company)->whereKey($fees->pluck('id')->all())->exists();
    }

    /** Where a matter's money went last time, or the only dirham account there is. */
    public static function lastAccount(Company $company): ?int
    {
        $accounts = LedgerAccount::query()->holdingMoney()->whereNull('currency')->pluck('id');
        $last = MoneyLine::query()->whereNotNull('allocation_id')
            ->join('money_entries', 'money_entries.id', '=', 'money_lines.money_entry_id')
            ->where('money_entries.company_id', $company->getKey())->whereIn('money_entries.ledger_account_id', $accounts)
            ->orderByDesc('money_entries.id')->value('money_entries.ledger_account_id');

        return $last ?? ($accounts->count() === 1 ? $accounts->first() : null);
    }

    /** @return Collection<int, Allocation> */
    private static function collections(Company $company, int $matterId): Collection
    {
        return app(MatterCollections::class)->pending($company)->where('allocations.matter_id', $matterId)->with('fee')->orderBy('date')->get();
    }

    /** "1,050.00 · Expert fee · 01/02/2027 · JP27-004", with the whole when some of it is collected. @return array<int, string> */
    private static function feeOptions(Collection $fees): array
    {
        $invoices = app(FeeInvoices::class)->of($fees);

        return $fees->mapWithKeys(function (Fee $fee) use ($invoices): array {
            $left = MatterCollections::left($fee);

            return [$fee->getKey() => implode(' · ', array_filter([
                $left < $fee->total ? __(':left left of :total', ['left' => number_format($left, 2), 'total' => number_format($fee->total, 2)]) : number_format($left, 2),
                $fee->type->getLabel(),
                Dates::date($fee->date),
                filled($fee->description) ? mb_strimwidth($fee->description, 0, 60, '…') : null,
                $fee->type->carriesVat() ? $invoices->get($fee->getKey())?->displayNumber() ?? __('No invoice') : null,
            ]))];
        })->all();
    }

    /** @return array<int, string> */
    private static function fromBefore(Company $company): array
    {
        return TradeDocument::query()->outstanding(TradeDocumentKind::INVOICE)
            ->where('trade_documents.is_opening', true)->where('trade_documents.company_id', $company->getKey())
            ->withOpen()->with('party')->get()
            ->mapWithKeys(fn (TradeDocument $invoice): array => [$invoice->getKey() => $invoice->optionLabel((float) $invoice->getAttribute('open'))])->all();
    }
}
