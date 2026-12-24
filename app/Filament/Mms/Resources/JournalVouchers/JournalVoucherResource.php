<?php

namespace App\Filament\Mms\Resources\JournalVouchers;

use App\Enums\JournalVoucherStatus;
use App\Filament\Concerns\HasModuleGate;
use App\Filament\Mms\Clusters\Accounting\Ledger;
use App\Filament\Mms\RelationManagers\DocumentsRelationManager;
use App\Filament\Mms\Resources\JournalVouchers\Pages\CreateJournalVoucher;
use App\Filament\Mms\Resources\JournalVouchers\Pages\EditJournalVoucher;
use App\Filament\Mms\Resources\JournalVouchers\Pages\ListJournalVouchers;
use App\Filament\Mms\Resources\JournalVouchers\Pages\ViewJournalVoucher;
use App\Filament\Mms\Resources\JournalVouchers\Schemas\JournalVoucherForm;
use App\Filament\Mms\Resources\JournalVouchers\Schemas\JournalVoucherInfolist;
use App\Filament\Mms\Resources\JournalVouchers\Tables\JournalVouchersTable;
use App\Models\JournalVoucher;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/** Accounting → Journal vouchers: prepared, approved, posted, and taken back by a reversal (App\Services\Accounting\JournalVouchers). */
class JournalVoucherResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = JournalVoucher::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-document-duplicate';

    protected static ?string $cluster = Ledger::class;

    protected static ?int $navigationSort = 1;

    protected static bool $isGloballySearchable = false;

    public static function moduleGateKey(): string
    {
        return 'mms_accounting';
    }

    public static function getModelLabel(): string
    {
        return __('Journal voucher');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Journal vouchers');
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof JournalVoucher ? $record->number() : parent::getRecordTitle($record);
    }

    /** A draft only — a super administrator's too, whom the policy lets through everywhere. */
    public static function canEdit(Model $record): bool
    {
        return $record instanceof JournalVoucher && $record->isDraft() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof JournalVoucher && $record->isDraft() && parent::canDelete($record);
    }

    /** Those waiting for the reader's approval. */
    public static function getNavigationBadge(): ?string
    {
        if (! auth()->user()?->can('Approve:JournalVoucher')) {
            return null;
        }

        $waiting = JournalVoucher::query()->where('status', JournalVoucherStatus::AWAITING_APPROVAL->value)->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('Awaiting approval');
    }

    public static function form(Schema $schema): Schema
    {
        return JournalVoucherForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return JournalVoucherInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return JournalVouchersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [DocumentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJournalVouchers::route('/'),
            'create' => CreateJournalVoucher::route('/create'),
            'view' => ViewJournalVoucher::route('/{record}'),
            'edit' => EditJournalVoucher::route('/{record}/edit'),
        ];
    }
}
