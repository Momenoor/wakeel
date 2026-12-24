<?php

namespace App\Filament\Mms\Resources\BankStatements;

use App\Filament\Concerns\HasModuleGate;
use App\Filament\Mms\Clusters\Accounting\Banking;
use App\Filament\Mms\Resources\BankStatements\Pages\ListBankStatements;
use App\Filament\Mms\Resources\BankStatements\Pages\ViewBankStatement;
use App\Models\BankStatement;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Support\Currency;
use App\Support\Dates;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Accounting → Bank reconciliation: the banks' statements, each matched with the books (App\Services\Accounting\BankReconciliation). */
class BankStatementResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = BankStatement::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-building-library';

    protected static ?string $cluster = Banking::class;

    protected static ?int $navigationSort = 1;

    protected static bool $isGloballySearchable = false;

    public static function moduleGateKey(): string
    {
        return 'mms_accounting';
    }

    public static function getModelLabel(): string
    {
        return __('Bank statement');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Bank statements');
    }

    public static function getNavigationLabel(): string
    {
        return __('Bank reconciliation');
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof BankStatement
            ? $record->account->displayName().' '.Dates::date($record->starts_on).' – '.Dates::date($record->ends_on)
            : parent::getRecordTitle($record);
    }

    public static function table(Table $table): Table
    {
        $amount = fn (string $name, string $label): TextColumn => TextColumn::make($name)->label($label)->alignEnd()
            ->formatStateUsing(fn (BankStatement $record, $state) => Currency::of($state, $record->account->currency));

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['account', 'company'])->withCount(['lines', 'lines as open_count' => fn (Builder $lines) => $lines->open()]))
            ->columns([
                TextColumn::make('account')->label(__('Bank or cash account'))->state(fn (BankStatement $record): string => $record->account->label()),
                TextColumn::make('company')->toggledHiddenOnPhone()->label(__('Company'))->state(fn (BankStatement $record): string => $record->company->displayName()),
                TextColumn::make('starts_on')->label(__('From'))->date()->sortable(),
                TextColumn::make('ends_on')->label(__('Until'))->date()->sortable(),
                $amount('opening_balance', __('Starts with'))->toggledHiddenOnPhone(),
                $amount('closing_balance', __('Ends with')),
                TextColumn::make('open_count')->label(__('To match'))->badge()->color(fn (int $state): string => $state > 0 ? 'warning' : 'success')
                    ->state(fn (BankStatement $record): int => (int) $record->getAttribute('open_count'))
                    ->description(fn (BankStatement $record): string => __('of :count', ['count' => $record->getAttribute('lines_count')])),
                IconColumn::make('closed')->label(__('Reconciled'))->state(fn (BankStatement $record): bool => $record->isClosed())->boolean(),
            ])
            ->defaultSort('ends_on', 'desc')
            ->filters([
                SelectFilter::make('company_id')->label(__('Company'))->options(fn (): array => Company::withBooks()),
                SelectFilter::make('ledger_account_id')->label(__('Bank or cash account'))->options(fn (): array => LedgerAccount::options(LedgerAccount::query()->holdingMoney())),
            ])
            ->recordActions([ViewAction::make()->iconButton()])
            ->emptyStateHeading(__('No bank statements yet'))
            ->emptyStateDescription(__('Bring in the statement of a month as Excel, CSV or PDF, or add its transactions one by one, then match them with the books.'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBankStatements::route('/'),
            'view' => ViewBankStatement::route('/{record}'),
        ];
    }
}
