<?php

namespace App\Filament\Mms\Resources\TradeDocuments;

use App\Filament\Concerns\HasModuleGate;
use App\Filament\Mms\RelationManagers\DocumentsRelationManager;
use App\Filament\Mms\Resources\TradeDocuments\Schemas\TradeDocumentForm;
use App\Filament\Mms\Resources\TradeDocuments\Schemas\TradeDocumentInfolist;
use App\Filament\Mms\Resources\TradeDocuments\Tables\TradeDocumentsTable;
use App\Models\TradeDocument;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** What the office sold, or what it bought: the same document from either side (TaxInvoiceResource, SupplierBillResource). */
abstract class TradeDocumentResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = TradeDocument::class;

    protected static bool $isGloballySearchable = false;

    /** Issued by the office, not received by it. */
    abstract public static function sale(): bool;

    /** The screen a document is seen on. */
    public static function urlOf(TradeDocument $document): string
    {
        return ($document->kind->isSale() ? TaxInvoiceResource::class : SupplierBillResource::class)::getUrl('view', ['record' => $document->getKey()]);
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
        return $record instanceof TradeDocument ? $record->displayNumber() : parent::getRecordTitle($record);
    }

    /** A draft only — a super administrator's too, whom the policy lets through everywhere. */
    public static function canEdit(Model $record): bool
    {
        return $record instanceof TradeDocument && $record->isDraft() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof TradeDocument && $record->isDraft() && parent::canDelete($record);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->ofSide(static::sale())->withOpen();
    }

    public static function form(Schema $schema): Schema
    {
        return TradeDocumentForm::configure($schema, static::sale());
    }

    public static function infolist(Schema $schema): Schema
    {
        return TradeDocumentInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TradeDocumentsTable::configure($table, static::sale());
    }

    public static function getRelations(): array
    {
        return [DocumentsRelationManager::class];
    }
}
