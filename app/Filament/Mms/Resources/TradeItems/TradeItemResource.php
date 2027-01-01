<?php

namespace App\Filament\Mms\Resources\TradeItems;

use App\Filament\Concerns\HasModuleGate;
use App\Filament\Support\TradeItemFields;
use App\Models\TradeItem;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** What the office sells, or what it buys: the same list from either side (SalesItemResource, PurchaseItemResource). */
abstract class TradeItemResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = TradeItem::class;

    protected static bool $isGloballySearchable = false;

    abstract public static function sale(): bool;

    public static function moduleGateKey(): string
    {
        return 'mms_accounting';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->ofSide(static::sale())->with('account');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(TradeItemFields::form(static::sale()))->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Name'))->description(fn (TradeItem $record): ?string => $record->description)->searchable(['name', 'description'])->sortable()->wrap(),
                TextColumn::make('account')->label(__('Account'))->state(fn (TradeItem $record): ?string => $record->account?->label())->placeholder(__('No account'))->wrap(),
                TextColumn::make('vat_code')->toggledHiddenOnPhone()->label(__('VAT'))->placeholder('—'),
                TextColumn::make('unit_price')->toggledHiddenOnPhone()->label(__('Unit price'))->aed()->placeholder('—')->alignEnd(),
                IconColumn::make('is_active')->toggledHiddenOnPhone()->label(__('Active'))->boolean(),
            ])
            ->defaultSort('name')
            ->filters([TernaryFilter::make('is_active')->label(__('Active'))])
            ->recordActions([EditAction::make()->iconButton(), DeleteAction::make()->iconButton()])
            ->emptyStateHeading(__('No items yet'))
            ->emptyStateDescription(static::sale()
                ? __('Choose one on a line of an invoice and its account, description and VAT are filled in.')
                : __('Choose one on a line of a bill and its account, description and VAT are filled in.'));
    }
}
