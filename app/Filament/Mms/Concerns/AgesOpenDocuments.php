<?php

namespace App\Filament\Mms\Concerns;

use App\Filament\Mms\Pages\Accounting\GeneralLedger;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Mms\Resources\MoneyEntries\SupplierPaymentResource;
use App\Filament\Support\BookActions;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Services\Accounting\Ageing;
use App\Support\Dates;
use App\Support\ReportExcelAction;
use App\Support\ReportPrintAction;
use Filament\Forms\Components\DatePicker;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/** What is owed at the end of a day, party by party, by how long it is overdue; each party's name opens its statement in the ledger. */
trait AgesOpenDocuments
{
    use ReadsCompanyBooks {
        filtersForm as private bookFiltersForm;
    }

    /** Owed to the office, not by it. */
    abstract protected static function sale(): bool;

    public function filtersForm(Schema $schema): Schema
    {
        $schema = $this->bookFiltersForm($schema);

        return $schema->components(collect($schema->getComponents(withHidden: true))
            ->reject(fn ($field): bool => $field instanceof DatePicker && $field->getName() === 'from')
            ->each(fn ($field) => $field instanceof DatePicker ? $field->label(__('As of')) : null)
            ->values()->all());
    }

    protected function heading(): string
    {
        $company = Company::withBooks()[$this->companyId()] ?? null;

        return $company === null ? __('No company has its books open yet.') : __(':company, as of :date', ['company' => $company, 'date' => Dates::date($this->until())]);
    }

    public function table(Table $table): Table
    {
        $bands = [
            'not_due' => __('Not due yet'),
            'd30' => __('1–30 days'),
            'd60' => __('31–60 days'),
            'd90' => __('61–90 days'),
            'older' => __('Over 90 days'),
            'total' => __('Total'),
        ];

        return $table
            ->query(fn () => app(Ageing::class)->byParty($this->companyId(), static::sale(), $this->until()))
            ->paginated(false)
            ->defaultKeySort(false)
            ->emptyStateHeading(__('Nothing is owed'))
            ->columns([
                TextColumn::make('name')
                    ->label(static::sale() ? __('Customer') : __('Supplier'))
                    ->wrap()
                    ->url(fn (Party $record): ?string => GeneralLedger::canAccess() ? GeneralLedger::getUrl([
                        'company' => $this->companyId(),
                        'account' => LedgerAccount::system(static::sale() ? 'receivables' : 'payables')->getKey(),
                        'party' => $record->getKey(),
                        'from' => Carbon::parse($this->until())->startOfYear()->toDateString(),
                        'until' => $this->until(),
                    ]) : null),
                ...collect($bands)->map(fn (string $label, string $band): TextColumn => TextColumn::make($band)
                    ->label($label)
                    ->aed()
                    ->alignEnd()
                    ->color(fn ($state): ?string => in_array($band, ['d90', 'older'], true) && (float) $state > 0 ? 'danger' : null)
                    ->weight($band === 'total' ? 'bold' : null)
                    ->summarize(Sum::make()->label(__('Total'))->aed()))->values()->all(),
            ])
            ->recordActions([
                BookActions::new('new_money', static::sale() ? __('Record a receipt') : __('Pay'), 'heroicon-o-banknotes', static::sale() ? ReceiptResource::class : SupplierPaymentResource::class),
            ])
            ->headerActions([ReportPrintAction::make(), ReportExcelAction::make()]);
    }
}
