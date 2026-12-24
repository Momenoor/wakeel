<?php

namespace App\Filament\Mms\Concerns;

use App\Filament\Concerns\PrintableReport;
use App\Models\Company;
use App\Support\Dates;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * A report of one company's books from a day until another: what is chosen is above the table, and can come in the
 * address (?company=1&from=2027-01-01&until=2027-01-31), as one report links to the other.
 */
trait ReadsCompanyBooks
{
    use HasPageShield {
        HasPageShield::canAccess as private shieldCanAccess;
        HasPageShield::shouldRegisterNavigation as private shieldShouldRegisterNavigation;
    }
    use InteractsWithTable;
    use PrintableReport;

    /** @var array<string, mixed>|null */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        return config('modules.mms_accounting', true) && static::shieldCanAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return config('modules.mms_accounting', true) && static::shieldShouldRegisterNavigation();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Accounting');
    }

    public function mount(): void
    {
        $books = Company::withBooks();
        $company = (int) request()->query('company');

        $this->filtersForm->fill([
            'company_id' => isset($books[$company]) ? $company : array_key_first($books),
            'from' => self::day(request()->query('from')) ?? now()->startOfYear()->toDateString(),
            'until' => self::day(request()->query('until')) ?? now()->toDateString(),
            ...$this->moreFiltersFromAddress(),
        ]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('company_id')
                    ->label(__('Company'))
                    ->options(fn (): array => Company::withBooks())
                    ->selectablePlaceholder(false)
                    ->live(),
                ...$this->moreFilters(),
                DatePicker::make('from')
                    ->label(__('From'))
                    ->live(),
                DatePicker::make('until')
                    ->label(__('Until'))
                    ->live(),
            ])
            ->columns(['default' => 1, 'sm' => 2, 'xl' => 3])
            ->statePath('filters');
    }

    /** @return array<Component> */
    protected function moreFilters(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    protected function moreFiltersFromAddress(): array
    {
        return [];
    }

    public function updatedFilters(): void
    {
        $this->resetPage($this->getTablePaginationPageName());
    }

    /** The company read; 0 when no company's books are open. */
    protected function companyId(): int
    {
        $id = (int) ($this->filters['company_id'] ?? 0);

        return isset(Company::withBooks()[$id]) ? $id : 0;
    }

    protected function from(): string
    {
        return self::day($this->filters['from'] ?? null) ?? now()->startOfYear()->toDateString();
    }

    protected function until(): string
    {
        return self::day($this->filters['until'] ?? null) ?? now()->toDateString();
    }

    /** What the figures are of: printed with them. */
    protected function heading(): string
    {
        $company = Company::withBooks()[$this->companyId()] ?? null;

        return $company === null
            ? __('No company has its books open yet.')
            : __(':company, from :from until :until', ['company' => $company, 'from' => Dates::date($this->from()), 'until' => Dates::date($this->until())]);
    }

    protected function reportHeaderComponents(): array
    {
        return [
            Section::make([EmbeddedSchema::make('filtersForm')])->extraAttributes(['class' => 'no-print']),
            Text::make(fn (): string => $this->heading())->weight('bold'),
        ];
    }

    private static function day(mixed $value): ?string
    {
        try {
            return is_string($value) && filled($value) ? Carbon::parse($value)->toDateString() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
