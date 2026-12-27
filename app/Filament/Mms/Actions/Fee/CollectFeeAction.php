<?php

namespace App\Filament\Mms\Actions\Fee;

use App\Enums\MoneyMethod;
use App\Filament\Support\AttachmentFields;
use App\Filament\Support\BookFields;
use App\Filament\Support\CollectFields;
use App\Models\Allocation;
use App\Models\Fee;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Services\Accounting\FeeInvoices;
use App\Services\Accounting\MatterCollections;
use App\Support\Currency;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Size;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * A payment collected on a fee — measured against its total, VAT included (Fee::total): what the client pays.
 */
class CollectFeeAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'collect_fee';
    }

    private static function actionLabel($record): string
    {
        return $record->type?->isNegative() ? __('Pay Fee') : __('Collect Fee');
    }

    private static function overpaidLabel($record): string
    {
        return __('Overpaid');
    }

    private static function fullyPaidLabel($record): string
    {
        return __('Fully Paid');
    }

    private static function modalHeadingLabel($record): HtmlString
    {
        return self::withAmount($record->type?->isNegative() ? __('Pay Fee') : __('Collect Payment — Fee'), abs((float) $record?->total));
    }

    /** "Label: ⃁ 1,234.00" — the amount with its sign. */
    private static function withAmount(string $label, float $amount): HtmlString
    {
        return new HtmlString(e($label).': '.Currency::format($amount));
    }

    private static function amountLabel($record): string
    {
        return $record->type?->isNegative()
            ? __('Amount to Pay')
            : __('Amount to Collect');
    }

    public function setUp(): void
    {
        parent::setUp();
        $this
            ->label(function ($record) {
                $absCollected = abs(static::collectedAmount($record));
                $absAmount = abs((float) ($record?->total ?? 0));

                return match (true) {
                    $absCollected > $absAmount => __('Overpaid'),
                    $absCollected === $absAmount => __('Fully Paid'),
                    default => static::actionLabel($record), // ✅ Pay Fee / Collect Fee
                };
            })
            ->size(Size::Large)
            ->icon(fn ($record) => abs(static::collectedAmount($record)) >= abs((float) ($record?->total ?? 0))
                ? 'heroicon-o-check-badge'
                : 'heroicon-o-plus-circle'
            )
            ->color(fn ($record) => abs(static::collectedAmount($record)) > abs((float) ($record?->total ?? 0))
                ? 'warning' : ($record->type?->isNegative() ? 'danger' : 'success')
            )
            ->visible(fn ($record) => auth()->user()->can('CollectFee:Matter'))
            ->disabled(fn ($record) => abs(static::collectedAmount($record)) >= abs((float) ($record?->total ?? 0)))
            ->tooltip(fn ($record) => match (true) {
                abs(static::collectedAmount($record)) > abs((float) ($record?->total ?? 0)) => __('Overpaid by').' '.number_format(abs(static::collectedAmount($record)) - abs((float) $record->total), 2),
                abs(static::collectedAmount($record)) === abs((float) ($record?->total ?? 0)) => __('This fee is fully paid'),
                default => __('Remaining balance').': '.number_format(abs(static::feeBalance($record)), 2),
            })
            ->modalHeading(fn ($record) => static::modalHeadingLabel($record))   // ✅ Pay Fee / Collect Payment
            ->modalDescription(fn ($record) => new HtmlString(
                static::withAmount($record->type?->isNegative() ? __('Paid so far') : __('Collected so far'), abs(static::collectedAmount($record)))
                .' · '.static::withAmount(__('Remaining balance'), abs(static::feeBalance($record)))
            ))
            ->modalWidth('xl')
            ->schema(fn ($record) => [
                TextInput::make('amount')
                    ->label(static::amountLabel($record))                        // ✅ Amount to Pay / Amount to Collect
                    ->numeric()
                    ->prefix(Currency::symbol())
                    ->minValue(0.01)
                    ->maxValue(abs(static::feeBalance($record)))
                    ->default(abs(static::feeBalance($record)))
                    ->required()
                    ->helperText(static::withAmount(__('Max allowed'), abs(static::feeBalance($record)))),
                DatePicker::make('date')->label(__('Payment Date'))->default(now())->live()->required(),
                Textarea::make('description')
                    ->label(__('Notes / Reference'))
                    ->rows(2)
                    ->placeholder(__('Cheque number, bank transfer ref, etc.')),
                ...static::bookFields($record),
                // The receipt, the transfer, the cheque — if there is one.
                ...AttachmentFields::given(new Allocation),
            ])
            ->action(function (array $data, $record, $component) {
                $amount = $record->type?->isNegative()
                    ? -abs($data['amount'])
                    : abs($data['amount']);

                $allocation = null;
                // Into the books with it, or not at all.
                $kept = BookFields::attempt(function () use (&$allocation, $data, $record, $amount): void {
                    DB::transaction(function () use (&$allocation, $data, $record, $amount): void {
                        $allocation = Allocation::create([
                            'matter_id' => $record->matter_id,
                            'fee_id' => $record->id,
                            'amount' => $amount,
                            'date' => $data['date'],
                            'description' => $data['description'] ?? null,
                        ]);
                        static::enterInBooks($allocation, $data);
                    });
                });

                if (! $kept) {
                    $this->halt();
                }

                AttachmentFields::saveGiven($allocation, $data);

                // Paid before the fee's date: the fee now dated from it — said so.
                $allocation->tellIfFeeDateMoved();

                // A deleted matter too: whoever may see deleted ones collects on them.
                $record->matter()->withTrashed()->first()?->updateCollectionStatus();
                $record->refresh();
                $record->unsetRelation('allocations');
            })
            ->successNotificationTitle(fn ($record) => $record->type?->isNegative()  // ✅
                ? __('Payment recorded successfully.')
                : __('Collection recorded successfully.')
            );
    }

    /**
     * For whoever records receipts: where it was received, so that it is in the books at once and the fee's invoice is
     * marked paid. Left empty, or not theirs to say, it waits for the accountant.
     *
     * @return list<Component>
     */
    private static function bookFields(Fee $record): array
    {
        $matter = $record->matter()->withTrashed()->first();
        $company = $matter && ! $record->type?->isNegative() && FeeInvoices::inUse() && auth()->user()->can('Post:MoneyEntry')
            ? app(FeeInvoices::class)->companyOf($matter) : null;

        if ($company === null) {
            return [];
        }

        $inBooks = fn (Get $get): bool => BookFields::day($get('date'))->gte($company->booksOpenFrom());

        return [
            BookFields::account(__('Received in'), fn () => LedgerAccount::query()->holdingMoney()->whereNull('currency'))
                ->default(CollectFields::lastAccount($company))
                ->helperText(__('Its receipt is posted in the books, and the fee\'s invoice issued and marked paid. Empty: the accountant records it later.'))
                ->live()
                ->visible($inBooks),
            BookFields::method()->visible(fn (Get $get): bool => $inBooks($get) && filled($get('ledger_account_id'))),
            CollectFields::customerField(fn (Get $get): bool => $inBooks($get) && filled($get('ledger_account_id')) && CollectFields::lackInvoice($company, collect([$record])), fn (): array => [(int) $record->matter_id])
                ->default(CollectFields::customer($record->matter_id)),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function enterInBooks(Allocation $allocation, array $data): void
    {
        if (blank($data['ledger_account_id'] ?? null) || ! auth()->user()->can('Post:MoneyEntry')) {
            return;
        }

        $company = app(FeeInvoices::class)->companyOf($allocation->matter()->withTrashed()->firstOrFail());
        $collections = app(MatterCollections::class);
        $collections->invoice($company, collect([$allocation->fee]), filled($data['party_id'] ?? null) ? Party::query()->findOrFail($data['party_id']) : null, $allocation->date);
        $collections->record(
            $company,
            Allocation::query()->whereKey($allocation->getKey())->get(),
            LedgerAccount::query()->findOrFail($data['ledger_account_id']),
            $data['method'] instanceof MoneyMethod ? $data['method'] : MoneyMethod::from($data['method']),
            filled($data['description'] ?? null) ? mb_substr($data['description'], 0, 255) : null,
            $allocation->date,
            auth()->user(),
        );
    }

    private static function collectedAmount($record): float
    {
        return (float) ($record?->allocations?->sum('amount') ?? 0);
    }

    private static function feeBalance($record): float
    {
        return (float) ($record?->total ?? 0) - static::collectedAmount($record);
    }
}
