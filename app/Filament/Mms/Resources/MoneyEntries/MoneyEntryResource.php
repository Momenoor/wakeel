<?php

namespace App\Filament\Mms\Resources\MoneyEntries;

use App\Enums\BookEntryStatus;
use App\Enums\MoneyEntryKind;
use App\Filament\Concerns\HasModuleGate;
use App\Filament\Mms\RelationManagers\DocumentsRelationManager;
use App\Filament\Mms\Resources\MoneyEntries\Schemas\MoneyEntryForm;
use App\Filament\Mms\Resources\MoneyEntries\Schemas\MoneyEntryInfolist;
use App\Filament\Mms\Resources\MoneyEntries\Tables\MoneyEntriesTable;
use App\Models\MoneyEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Money received, or paid (ReceiptResource, SupplierPaymentResource). */
abstract class MoneyEntryResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = MoneyEntry::class;

    protected static bool $isGloballySearchable = false;

    abstract public static function kind(): MoneyEntryKind;

    /** The screen an entry is seen on. */
    public static function urlOf(MoneyEntry $entry): string
    {
        return ($entry->kind === MoneyEntryKind::RECEIPT ? ReceiptResource::class : SupplierPaymentResource::class)::getUrl('view', ['record' => $entry->getKey()]);
    }

    /** The payments waiting for the reader's approval. */
    public static function getNavigationBadge(): ?string
    {
        if (static::kind() !== MoneyEntryKind::PAYMENT || ! auth()->user()?->can('Approve:MoneyEntry')) {
            return null;
        }

        $waiting = MoneyEntry::query()->where('status', BookEntryStatus::AWAITING_APPROVAL->value)->count();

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

    public static function moduleGateKey(): string
    {
        return 'mms_accounting';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Accounting');
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof MoneyEntry ? $record->displayNumber() : parent::getRecordTitle($record);
    }

    /** A draft only — a super administrator's too, whom the policy lets through everywhere. */
    public static function canEdit(Model $record): bool
    {
        return $record instanceof MoneyEntry && $record->isDraft() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof MoneyEntry && $record->isDraft() && parent::canDelete($record);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('money_entries.kind', static::kind()->value);
    }

    public static function form(Schema $schema): Schema
    {
        return MoneyEntryForm::configure($schema, static::kind());
    }

    public static function infolist(Schema $schema): Schema
    {
        return MoneyEntryInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MoneyEntriesTable::configure($table, static::kind());
    }

    public static function getRelations(): array
    {
        return [DocumentsRelationManager::class];
    }
}
