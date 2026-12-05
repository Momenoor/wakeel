<?php

namespace App\Filament\Mms\Resources\Types\RelationManagers;

use App\Enums\ProcedureDirection;
use App\Enums\ProgressType;
use App\Filament\Concerns\HasRelationManagerPermission;
use App\Models\LetterTemplate;
use App\Models\Procedure;
use App\Services\MMS\ProcedureLinker;
use App\Support\ScreenPermissions;
use Filament\Actions\ActionGroup;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A matter type's procedures, by section in the order they happen: each one's direction, what to note of it and the
 * wording for the report. Shared with the other types linked to them — changed here, changed there too. Offered when
 * a step is added to the progress of a matter of the type.
 */
class ProceduresRelationManager extends RelationManager
{
    use HasRelationManagerPermission;

    protected static string $relationship = 'procedures';

    protected static ?string $recordTitleAttribute = 'name';

    public static function viewPermission(): string
    {
        return ScreenPermissions::TYPE_PROCEDURES;
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Procedures');
    }

    public static function getModelLabel(): string
    {
        return __('Procedure');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Procedures');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('section')
                ->label(__('Section'))
                ->datalist(fn (): array => Procedure::query()->distinct()->orderBy('section')->pluck('section')->all())
                ->required()
                ->maxLength(255),
            TextInput::make('report_clause')
                ->label(__('Report clause'))
                ->helperText(__('The clause of the report its wording goes in.'))
                ->datalist(fn (): array => Procedure::query()->whereNotNull('report_clause')->distinct()->orderBy('report_clause')->pluck('report_clause')->all())
                ->maxLength(255),
            TextInput::make('name')
                ->label(__('Procedure'))
                ->required()
                ->maxLength(500)
                ->columnSpanFull(),
            Select::make('direction')
                ->label(__('Direction'))
                ->options(ProcedureDirection::class),
            Select::make('progress_type')
                ->label(__('Progress step type'))
                ->helperText(__('The type of the progress step added as this procedure.'))
                ->options(ProgressType::class),
            // Done by a step Wakeel records by itself: such a step is put down as it.
            Select::make('system_step')
                ->label(__('Done by Wakeel when'))
                ->helperText(__('A step Wakeel records by itself that is this procedure: once recorded on a matter, it is put down as it. Leave empty for a procedure added by hand only.'))
                ->options(Procedure::systemStepOptions())
                ->live(),
            Select::make('letter_templates')
                ->label(__('Only for these letter templates'))
                ->helperText(__('A letter sent of one of these templates is this procedure. Leave empty for any letter — only when no other procedure is done by a letter sent.'))
                ->options(fn (): array => LetterTemplate::query()->orderBy('name')->pluck('name', 'id')->all())
                ->multiple()
                ->searchable()
                ->visible(fn (Get $get): bool => ($get('system_step') instanceof ProgressType ? $get('system_step') : ProgressType::tryFrom((string) $get('system_step'))) === ProgressType::LETTER_SENT),
            Textarea::make('summary')
                ->label(__('Summary'))
                ->helperText(__('What to note of it.'))
                ->rows(2)
                ->columnSpanFull(),
            Textarea::make('wording')
                ->label(__('Suggested wording'))
                ->helperText(__('What goes in the report for it; what is to be filled in [in brackets]. The date it opens with — "بتاريخ [التاريخ]" — is written as the step\'s date.'))
                ->rows(3)
                ->columnSpanFull(),
            TextInput::make('sort_order')
                ->label(__('Order'))
                ->numeric()
                ->default(fn (): int => (int) Procedure::query()->max('sort_order') + 10),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('types:id,name')->orderBy('procedures.sort_order')->orderBy('procedures.id'))
            ->defaultGroup(Group::make('section')->label(__('Section'))->collapsible())
            ->columns([
                TextColumn::make('name')
                    ->label(__('Procedure'))
                    ->weight('bold')
                    ->description(fn (Procedure $record): ?string => $record->summary)
                    ->wrap()
                    ->searchable(['name', 'summary', 'wording']),
                TextColumn::make('direction')
                    ->label(__('Direction'))
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('wording')->toggledHiddenOnPhone()
                    ->label(__('Suggested wording'))
                    ->wrap(),
                TextColumn::make('system_step')->toggledHiddenOnPhone()
                    ->label(__('Done by Wakeel when'))
                    ->badge()
                    ->description(fn (Procedure $record): ?string => $record->letterTemplateIds() === [] ? null
                        : LetterTemplate::query()->whereKey($record->letterTemplateIds())->orderBy('name')->pluck('name')->implode('، '))
                    ->placeholder('—'),
                TextColumn::make('progress_type')->toggleable(isToggledHiddenByDefault: true)
                    ->label(__('Progress step type'))
                    ->badge(),
                // A procedure is one, shared: changed here, it changes on each of these types too.
                TextColumn::make('shared_with')->toggleable(isToggledHiddenByDefault: true)
                    ->label(__('Also on'))
                    ->state(fn (Procedure $record): string => $record->types->reject(fn ($type) => $type->is($this->getOwnerRecord()))->pluck('name')->implode('، '))
                    ->placeholder(__('This type only'))
                    ->tooltip(__('The procedure is shared: a change to it is a change on these types too.'))
                    ->wrap(),
            ])
            ->headerActions([
                CreateAction::make()->after(fn () => ProcedureLinker::linkAll()),
                AttachAction::make()->multiple()->preloadRecordSelect()->recordSelectSearchColumns(['name', 'section']),
            ])
            ->recordActions([
                ActionGroup::make([
                    // The matters' automatic steps not linked yet, linked as it now says.
                    EditAction::make()->after(fn () => ProcedureLinker::linkAll()),
                    DetachAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DetachBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading(__('No procedures'))
            ->emptyStateDescription(__('Add the procedures of this type\'s work, or attach those another type has; they are offered when a step is added to a matter\'s progress.'));
    }
}
