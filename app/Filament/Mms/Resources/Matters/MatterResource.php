<?php

namespace App\Filament\Mms\Resources\Matters;

use App\Filament\Mms\Resources\Matters\Pages\CreateMatter;
use App\Filament\Mms\Resources\Matters\Pages\EditMatter;
use App\Filament\Mms\Resources\Matters\Pages\ListMatters;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\Schemas\MatterForm;
use App\Filament\Mms\Resources\Matters\Schemas\MatterInfolist;
use App\Filament\Mms\Resources\Matters\Tables\MattersTable;
use App\Models\Matter;
use App\Support\ContactSearch;
use App\Support\MatterSearch;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MatterResource extends Resource
{
    protected static ?string $model = Matter::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-scale';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user->can('ViewAny:Matter') || $user->can('ViewOwn:Matter') || $user->can('ViewAdministered:Matter');
    }

    public static function canView(Model $record): bool
    {
        return auth()->user()->can('view', $record);
    }

    public static function getModelLabel(): string
    {
        return __('Matter');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Matters');
    }

    protected static ?string $recordTitleAttribute = 'number';

    protected static bool $isGloballySearchable = true;

    protected static int $globalSearchResultsLimit = 10;

    /** Matters first in the global search, before every other kind (the rest unsorted, 0). */
    protected static ?int $globalSearchSort = -1;

    /**
     * Each word (a "/" splits too, so "123/2024" works) must match the
     * matter's year or number, a main party, or the court.
     */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        // An email or a phone number: the matters it is a main party's of.
        if ($contact = ContactSearch::parse($search)) {
            $query->whereHas('mainPartiesOnly.party', fn (Builder $party) => ContactSearch::apply($party, $contact));

            return;
        }

        $words = preg_split('/[\s\/\\\\-]+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($words as $word) {
            $query->where(function (Builder $q) use ($word) {
                if (is_numeric($word)) {
                    $q->where('year', $word)
                        ->orWhere('number', $word)
                        ->orWhere('number', 'like', "%{$word}%");
                } else {
                    $q->where('number', 'like', "%{$word}%");
                }

                $q->orWhereHas('mainPartiesOnly.party', fn (Builder $p) => $p->where('name', 'like', "%{$word}%"))
                    ->orWhereHas('court', fn (Builder $c) => $c->where('name', 'like', "%{$word}%"));
            });
        }
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        // The list's scoping, without its heavy eager loads or deleted matters.
        return static::getEloquentQuery()
            ->withoutTrashed()
            ->setEagerLoads([])
            ->with(['court', 'type', 'mainPartiesOnly.party'])
            ->reorder();
    }

    /** In the order of the matters list searched: the closest to what was typed first, then newest first. Only the first few are shown. */
    public static function modifyGlobalSearchQuery(Builder $query, string $search): void
    {
        MattersTable::newestFirst(MattersTable::closestFirst($query, $search));
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->year.'/'.$record->number;
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        // With its degree, nature, phase and whether it is finished: two of one number told apart.
        return array_filter([
            __('Court') => $record->court?->name,
            __('Type') => $record->type?->name,
            __('Parties') => $record->mainPartiesOnly->pluck('party.name')->filter()->take(3)->implode('، '),
            ...MatterSearch::details($record),
        ]);
    }

    /**
     * Duplicate: the create page opened filled from this matter (CreateMatter, MatterForm::copyOf()) — nothing
     * is made until that form is saved. For whoever may add a matter.
     */
    public static function duplicateAction(): Action
    {
        return Action::make('duplicate')
            ->label(__('Duplicate'))
            ->tooltip(__('Open a new matter filled from this one'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->visible(fn (): bool => static::canCreate())
            ->url(fn (Matter $record): string => static::getUrl('create', ['copy' => $record->getKey()]));
    }

    public static function form(Schema $schema): Schema
    {
        return MatterForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return MatterInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MattersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\LettersRelationManager::class,
            RelationManagers\MinutesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMatters::route('/'),
            'create' => CreateMatter::route('/create'),
            'view' => ViewMatter::route('/{record}'),
            'edit' => EditMatter::route('/{record}/edit'),
            // Recording a meeting's minutes, in steps.
            'record-minutes' => Pages\RecordMinutes::route('/{record}/minutes/{minutes}/record'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        // Deleted matters: only for whoever has the Deleted tab — there, and
        // on a deleted matter's own page (to restore it). Every other tab
        // and every search leaves them out. Without it, never.
        $query = parent::getEloquentQuery()
            ->when(auth()->user()?->can('ViewTrashed:Matter'), fn (Builder $q) => $q->withTrashed())
            ->with([
                // The parties once, with their representatives: the main ones, the experts, the assistants … are
                // taken from them (Matter::getRelationValue()), not read again a relation each.
                'matterParties.party',
                'matterParties.representatives.party',
                'fees.allocations',
                'court',
                'type',
            ]);

        // Fail CLOSED. canViewAny() admits anyone holding ViewOwn:Matter, so a
        // user restricted to their own matters whose Party link is missing must
        // see nothing — previously the scoping clause additionally required
        // $user->party, and without it the query was left completely unscoped,
        // exposing every matter in the office.
        return $query->visibleTo(auth()->user());
    }
}
