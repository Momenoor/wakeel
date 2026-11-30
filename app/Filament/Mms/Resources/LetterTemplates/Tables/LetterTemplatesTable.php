<?php

namespace App\Filament\Mms\Resources\LetterTemplates\Tables;

use App\Enums\LetterTemplateCategories;
use App\Enums\MatterCommissiong;
use App\Filament\Mms\Resources\LetterTemplates\Actions\CloneLetterTemplateAction;
use App\Models\Court;
use App\Models\LetterTemplate;
use App\Models\Type;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LetterTemplatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('slug')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('subject')->toggledHiddenOnPhone()
                    ->searchable()
                    ->limit(40),
                TextColumn::make('locale')->toggledHiddenOnPhone()
                    ->searchable(),
                IconColumn::make('is_active')
                    ->boolean(),
                IconColumn::make('is_default')->toggledHiddenOnPhone()
                    ->boolean(),
                TextColumn::make('category')->toggledHiddenOnPhone()
                    ->badge()
                    ->searchable(),
                TextColumn::make('types.name')->toggledHiddenOnPhone()
                    ->label(__('Matter types'))
                    ->badge()
                    // A type it is left out of says so: "All except: Civil".
                    ->formatStateUsing(fn ($state, LetterTemplate $record): string => $record->types->firstWhere('name', $state)?->pivot?->excluded ? __('All except').': '.$state : (string) $state)
                    ->color(fn ($state, LetterTemplate $record): string => $record->types->firstWhere('name', $state)?->pivot?->excluded ? 'danger' : 'primary')
                    ->placeholder(__('All matter types'))
                    ->listWithLineBreaks()
                    ->limitList(5)
                    ->expandableLimitedList(),
                TextColumn::make('commissioning')->toggledHiddenOnPhone()
                    ->label(__('For matters'))
                    ->badge()
                    ->placeholder(__('Committee and individual')),
                TextColumn::make('courts.name')->toggledHiddenOnPhone()
                    ->label(__('Courts'))
                    ->badge()
                    ->color('gray')
                    ->listWithLineBreaks()
                    ->placeholder(__('All courts'))
                    ->limitList(5)
                    ->expandableLimitedList(),
                TextColumn::make('entities.name')->toggledHiddenOnPhone()
                    ->label(__('External entities'))
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->limitList(5)
                    ->expandableLimitedList(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            // A court or a type: the templates for it — those for every one included.
            ->filters([
                SelectFilter::make('category')
                    ->label(__('Category'))
                    ->options(LetterTemplateCategories::class)
                    ->multiple(),
                SelectFilter::make('type')
                    ->label(__('Matter type'))
                    ->options(fn () => Type::query()->orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->offeredForType((int) $data['value'])
                        : $query),
                // Committee or individual: the templates for it, and those for both.
                SelectFilter::make('commissioning')
                    ->label(__('For matters'))
                    ->options(MatterCommissiong::class)
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->forCommissioning(MatterCommissiong::from($data['value']))
                        : $query),
                SelectFilter::make('court')
                    ->label(__('Court'))
                    ->options(fn () => Court::query()->orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->forCourt((int) $data['value']) : $query),
                // Written to these entities (police, the central bank …).
                SelectFilter::make('entities')
                    ->label(__('External entity'))
                    ->relationship('entities', 'name', fn (Builder $query) => $query->withRole('external'))
                    ->multiple()
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    CloneLetterTemplateAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
