<?php

namespace App\Filament\Mms\Resources\Types\RelationManagers;

use App\Filament\Concerns\HasRelationManagerPermission;
use App\Support\ScreenPermissions;
use Filament\Actions\ActionGroup;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class FieldDefinitionsRelationManager extends RelationManager
{
    use HasRelationManagerPermission;

    public static function viewPermission(): string
    {
        return ScreenPermissions::TYPE_FIELD_DEFINITIONS;
    }

    protected static string $relationship = 'fieldDefinitions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Field Definitions');
    }

    public static function getModelLabel(): string
    {
        return __('Field Definition');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Field Definitions');
    }

    protected static ?string $recordTitleAttribute = 'label';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('label')
                    ->label(__('Label'))
                    ->required(),
                Select::make('type')
                    ->label(__('Type'))
                    ->options([
                        'text_input' => __('text_input'),
                        'select_input' => __('select_input'),
                        'date_input' => __('date_input'),
                        'toggle_input' => __('toggle_input'),
                    ])
                    ->required()
                    ->live(),
                Toggle::make('required')
                    ->label(__('Required')),
                // Asked for when a supplementary matter is added from a parent matter.
                Toggle::make('show_in_supplementary')
                    ->label(__('Show when adding a supplementary matter'))
                    ->helperText(__('The field is shown in the form that adds a supplementary matter from its parent, to be filled for the new matter. A field not shown keeps the parent\'s value.')),
                // Beside the matter's number where matters are picked or searched: its phase, say.
                Toggle::make('show_with_number')
                    ->label(__('Show beside the matter\'s number'))
                    ->helperText(__('Shown with the matter\'s number wherever matters are picked or searched (filing an email, the search …), to tell apart matters of one number — its phase, for one.')),
                KeyValue::make('options')
                    ->label(__('Options'))
                    ->visible(fn (Get $get) => $get('type') === 'select_input'),
            ]);
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('label')
                    ->label(__('Label')),
                TextEntry::make('type')
                    ->label(__('Type'))
                    ->formatStateUsing(fn ($state) => __($state)),
                IconEntry::make('required')
                    ->label(__('Required'))
                    ->boolean(),
                IconEntry::make('show_in_supplementary')
                    ->label(__('Show when adding a supplementary matter'))
                    ->boolean(),
                IconEntry::make('show_with_number')
                    ->label(__('Show beside the matter\'s number'))
                    ->boolean(),
                KeyValueEntry::make('options')
                    ->label(__('Options'))
                    ->visible(fn ($record) => $record->type === 'select'),
                TextEntry::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('label')
            // The types each field is on, read with the list.
            ->modifyQueryUsing(fn ($query) => $query->with('types:id,name'))
            ->columns([
                TextColumn::make('label')
                    ->label(__('Label'))
                    ->searchable(),
                // A field is one, shared: changed here, it changes on each of these types too.
                TextColumn::make('shared_with')->toggledHiddenOnPhone()
                    ->label(__('Also on'))
                    ->state(fn ($record): string => $record->types->reject(fn ($type) => $type->is($this->getOwnerRecord()))->pluck('name')->implode('، '))
                    ->placeholder(__('This type only'))
                    ->tooltip(__('The field is shared: a change to it is a change on these types too.'))
                    ->wrap(),
                TextColumn::make('type')
                    ->label(__('Type'))
                    ->formatStateUsing(fn ($state) => __($state))
                    ->searchable(),
                IconColumn::make('required')
                    ->label(__('Required'))
                    ->boolean(),
                IconColumn::make('show_in_supplementary')->toggledHiddenOnPhone()
                    ->label(__('Supplementary matter'))
                    ->tooltip(__('Shown when adding a supplementary matter'))
                    ->boolean(),
                IconColumn::make('show_with_number')->toggledHiddenOnPhone()
                    ->label(__('With the number'))
                    ->tooltip(__('Shown beside the matter\'s number where matters are picked or searched'))
                    ->boolean(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make(),
                AttachAction::make()->preloadRecordSelect(),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    DetachAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DetachBulkAction::make(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
