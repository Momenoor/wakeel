<?php

namespace App\Filament\Support;

use App\Enums\FeeType;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Models\Company;
use App\Models\Fee;
use App\Models\Matter;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Services\Accounting\FeeInvoices;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;
use RuntimeException;

/** The tax invoice of a fee, on its matter: made as a draft when the fee is added, and shown beside it (FeeInvoices). */
final class FeeInvoiceFields
{
    /** What make() gives a form: not the fee's own. */
    public const GIVEN = ['make_invoice', 'invoice_company_id', 'party_id'];

    /** For Add Fee: whether to make it, to whom, and from which company when more than one keeps books. @return list<Component> */
    public static function make(Matter $matter): array
    {
        if (! FeeInvoices::inUse()) {
            return [];
        }

        $companies = Company::withBooks();
        $company = app(FeeInvoices::class)->companyOf($matter)?->getKey();
        $starts = Company::query()->findMany(array_keys($companies))->mapWithKeys(fn (Company $company): array => [$company->getKey() => $company->booksOpenFrom()]);
        $of = fn (Get $get): ?int => (int) ($get('invoice_company_id') ?: $company ?: array_key_first($companies));
        $billed = fn (Get $get): bool => (FeeType::of($get('type'))?->carriesVat() ?? false) && BookFields::day($get('date'))->gte($starts[$of($get)]);

        return [
            Toggle::make('make_invoice')
                ->label(__('Make its tax invoice'))
                ->helperText(__('A draft in Accounting, which follows the fee. It is issued when the fee is collected into the books, or before that by the accountant.'))
                ->default(true)
                ->live()
                ->visible($billed),
            Select::make('invoice_company_id')
                ->label(__('Company'))
                ->options($companies)
                ->default($company)
                ->live()
                ->required()
                ->visible(fn (Get $get): bool => count($companies) > 1 && $billed($get) && $get('make_invoice')),
            BookFields::party(__('Invoice to'), 'customer')
                ->options(fn (): array => app(FeeInvoices::class)->partiesOf([(int) $matter->getKey()]))
                ->default(fn (): ?int => app(FeeInvoices::class)->customerOf($matter)?->getKey())
                ->required()
                ->visible(fn (Get $get): bool => $billed($get) && $get('make_invoice')),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function saveGiven(Matter $matter, Fee $fee, array $data): void
    {
        if (! ($data['make_invoice'] ?? false)) {
            return;
        }

        self::invoice(
            $matter,
            collect([$fee]),
            filled($data['party_id'] ?? null) ? Party::query()->find($data['party_id']) : null,
            filled($data['invoice_company_id'] ?? null) ? Company::query()->find($data['invoice_company_id']) : null,
        );
    }

    /** The draft made, and said; what stops it does not stop the fee. @param Collection<int, Fee> $fees */
    public static function invoice(Matter $matter, Collection $fees, ?Party $customer = null, ?Company $company = null): void
    {
        try {
            $invoice = app(FeeInvoices::class)->draftFor($matter, Fee::query()->whereKey($fees->pluck('id')->all())->get(), $customer, $company);
        } catch (RuntimeException $refusal) {
            Notification::make()->warning()->title(__('The fee is saved, and its invoice is not made'))->body($refusal->getMessage())->persistent()->send();

            return;
        }

        if ($invoice !== null) {
            Notification::make()->success()
                ->title(__('A draft tax invoice was made to :name.', ['name' => $invoice->party->name]))
                ->actions(array_filter([auth()->user()->can('view', $invoice) ? Action::make('open')->label(__('Open it'))->url(TaxInvoiceResource::urlOf($invoice)) : null]))
                ->send();
        }
    }

    /** Beside a fee: its invoice's number, and whether it is paid. */
    public static function entry(): TextEntry
    {
        return TextEntry::make('tax_invoice')
            ->label(__('Tax invoice'))
            ->state(fn (Fee $record): ?string => ($invoice = self::of($record)) ? implode(' · ', array_filter([$invoice->displayNumber(), $invoice->payment()?->getLabel()])) : null)
            ->badge()
            ->columnSpan(2)
            ->icon('heroicon-o-document-currency-dollar')
            ->color(fn (Fee $record): string|array|null => self::of($record)?->payment()?->getColor() ?? 'gray')
            ->url(fn (Fee $record): ?string => ($invoice = self::of($record)) && auth()->user()->can('view', $invoice) ? TaxInvoiceResource::urlOf($invoice) : null)
            ->visible(fn (Fee $record): bool => self::of($record) !== null);
    }

    private static function of(Fee $fee): ?TradeDocument
    {
        if (! config('modules.mms_accounting', true) || ! $fee->type?->carriesVat()) {
            return null;
        }

        return app(FeeInvoices::class)->invoiceOf($fee);
    }
}
