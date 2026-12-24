<?php

namespace App\Filament\Mms\Resources\LedgerAccounts;

use App\Filament\Concerns\HasModuleGate;
use App\Filament\Mms\Clusters\Accounting\Ledger;
use App\Filament\Mms\Resources\LedgerAccounts\Pages\ManageLedgerAccounts;
use App\Filament\Mms\Resources\LedgerAccounts\Schemas\LedgerAccountForm;
use App\Filament\Mms\Resources\LedgerAccounts\Tables\LedgerAccountsTable;
use App\Models\LedgerAccount;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

/** Accounting → Chart of accounts: the accounts every company's books are kept in. */
class LedgerAccountResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = LedgerAccount::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-list-bullet';

    protected static ?string $cluster = Ledger::class;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    /** Found on its own page: not among the matters and parties of the global search. */
    protected static bool $isGloballySearchable = false;

    public static function moduleGateKey(): string
    {
        return 'mms_accounting';
    }

    public static function getModelLabel(): string
    {
        return __('Account');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Chart of accounts');
    }

    public static function form(Schema $schema): Schema
    {
        return LedgerAccountForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LedgerAccountsTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ManageLedgerAccounts::route('/')];
    }
}
