<?php

namespace App\Filament\Mms\Resources\Matters\Tables;

use App\Enums\FeeStatus;
use App\Enums\MatterCollectionStatus;
use App\Filament\Mms\Concerns\HasMultiWordSearch;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Models\Court;
use App\Models\Fee;
use App\Models\Matter;
use App\Models\Party;
use App\Models\Type;
use App\Support\Dates;
use App\Support\MatterSearch;
use App\Support\RequestMemo;
use Carbon\Carbon;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class MattersTable
{
    use HasMultiWordSearch;

    public static function configure(Table $table): Table
    {
        return $table
            // Searched, the matters closest to what was typed first (closestFirst()). Then, and with nothing searched,
            // newest first, each supplementary matter right after its own. After a column chosen to sort by, the same
            // order breaks its ties.
            ->defaultSort(fn (Builder $query, HasTable $livewire): Builder => static::newestFirst(
                static::closestFirst($query, (string) $livewire->getTableSearch()),
            ))
            // One search for the whole table (search()), not one per column.
            ->searchUsing(fn (Builder $query, string $search) => static::search($query, $search))
            ->striped()
            ->extraAttributes([
                'class' => 'custom-compact-table [&_td]:py-1 [&_th]:py-1 [&_table]:text-sm [&_table]:w-full',
            ])
            ->columns([

                // ── Reference ─────────────────────────────────────────────────
                TextColumn::make('reference')
                    ->label(__('Matter'))
                    ->getStateUsing(fn ($record) => $record->year.'/'.$record->number)
                    ->weight(FontWeight::Bold)
                    ->description(fn ($record) => $record->status->getLabel())
                    ->color(fn ($record) => $record->parent_id ? 'primary' : null)
                    // ps-6 (padding-inline-start), not pl-6: this indents child
                    // matters under their parent, and the panel's default locale
                    // is Arabic, where a physical `pl` indents the wrong side.
                    // The logical property also removes the need for the old
                    // locale-branching arrow prefix ('↳' vs '↲').
                    ->extraAttributes(fn ($record) => $record->parent_id
                        ? ['class' => 'ps-6 opacity-90']
                        : []
                    )
                    ->searchable(query: function (Builder $query, string $search) {
                        $tokens = static::splitSearch($search);
                        if (count($tokens) === 2 && is_numeric($tokens[0]) && is_numeric($tokens[1])) {
                            return $query->where(function ($q) use ($tokens) {
                                foreach ($tokens as $token) {
                                    $q->where(function ($inner) use ($token) {
                                        $inner->orWhere('year', $token)
                                            ->orWhere('number', $token)
                                            ->orWhere('number', '0'.$token);
                                    });
                                }
                            });
                        }

                        return static::applyMultiWordSearch($query, $search, ['year', 'number']);
                    })
                    ->toggleable()
                    ->grow(false)
                    ->width('7%'),

                // ── Court / Type ───────────────────────────────────────────────
                TextColumn::make('court.name')
                    ->label(__('Court / Type'))
                    // Its phase beside its type, for a type with phases.
                    ->description(fn ($record) => implode(' — ', array_filter([$record->type?->name, $record->phase])))
                    ->searchable(query: fn (Builder $query, string $search) => static::applyMultiWordSearch($query, $search, ['court.name', 'type.name'])
                    )
                    ->wrap()
                    ->toggleable()
                    ->grow(false)
                    ->width('12%'),

                // ── Level ──────────────────────────────────────────────────────
                TextColumn::make('level')->toggledHiddenOnPhone()
                    ->label(__('Level'))
                    ->badge()
                    ->description(fn ($record) => collect([
                        $record->difficulty?->getLabel(),
                        $record->commissioning?->getLabel(),
                    ])->filter()->join(' · '))
                    ->searchable(query: fn (Builder $query, string $search) => static::applyMultiWordSearch($query, $search, ['level', 'difficulty', 'commissioning'])
                    )
                    ->sortable()
                    ->grow(false)
                    ->width('10%'),

                // ── Parties — hidden for child rows ────────────────────────────
                TextColumn::make('indexedParties')
                    ->label(__('Parties'))
                    ->getStateUsing(fn ($record) => $record->indexedParties
                        ->map(fn ($mp) => [
                            // The side as the matter's type calls it (appellant, landlord …), as on the matter's page;
                            // shown on every screen.
                            'label' => $mp->type ? Type::sideLabel($record->type, $mp->type) : '',
                            'alwaysLabelled' => true,
                            'index' => $mp->role_index,
                            'name' => $mp->party?->name ?? '—',
                            'color' => match ($mp->type) {
                                'plaintiff' => 'success',
                                'defendant' => 'danger',
                                'implicate-litigant' => 'warning',
                                default => 'gray',
                            },
                        ])
                        ->all()
                    )
                    ->view('filament.tables.columns.party-badges')
                    ->grow()
                    ->searchable(query: function (Builder $query, string $search) {
                        $tokens = static::splitSearch($search);
                        foreach ($tokens as $token) {
                            $query->whereHas('mainPartiesOnly.party', fn ($q) => $q->where('name', 'like', "%{$token}%")
                            );
                        }

                        return $query;
                    })
                    ->wrap()
                    ->width('26%')
                    // Never narrower than a badge and a name: on a phone the table scrolls sideways
                    // instead of squeezing the parties into the dates beside them.
                    ->extraHeaderAttributes(['style' => 'min-width: 18rem'])
                    ->extraCellAttributes(['style' => 'min-width: 18rem'])
                    ->toggleable(),

                // ── Experts ────────────────────────────────────────────────────
                TextColumn::make('indexedExperts')->toggledHiddenOnPhone()
                    ->label(__('Experts'))
                    ->getStateUsing(fn ($record) => $record->indexedExperts
                        ->map(fn ($mp) => [
                            'label' => __($mp->type ? ucfirst(str_replace('-', ' ', $mp->type)) : ''),
                            'index' => $mp->role_index,
                            'name' => $mp->party?->name ?? '—',
                            'color' => match ($mp->type) {
                                'certified' => 'primary',
                                'assistant' => 'success',
                                'external' => 'warning',
                                'external-assistant' => 'danger',
                                default => 'gray',
                            },
                        ])
                        ->all()
                    )
                    ->view('filament.tables.columns.party-badges')
                    ->searchable(query: function (Builder $query, string $search) {
                        $tokens = static::splitSearch($search);
                        foreach ($tokens as $token) {
                            $query->whereHas('expertsOnly.party', fn ($q) => $q->where('name', 'like', "%{$token}%")
                            );
                        }

                        return $query;
                    })
                    ->wrap()
                    ->width('20%'),

                // ── Fees ───────────────────────────────────────────────────────
                // What is billed, VAT included (Fee::total) — the collected under it.
                TextColumn::make('fees_summary')->toggledHiddenOnPhone()
                    ->label(__('Fees (incl. VAT)'))
                    ->getStateUsing(fn ($record) => number_format($record->fees->sum('total'), 2))
                    ->description(fn ($record) => number_format(
                        $record->fees->sum(fn ($fee) => $fee->allocations->sum('amount')), 2
                    ))
                    // As the matter's collection status reads it: in whole fils, within a dirham paid.
                    ->color(function ($record) {
                        $total = (float) $record->fees->sum('total');
                        $collected = (float) $record->fees->sum(fn ($fee) => $fee->allocations->sum('amount'));

                        return $total <= 0 ? 'gray' : match (Fee::statusOf($total, $collected)) {
                            FeeStatus::UNPAID => 'danger',
                            FeeStatus::PARTIAL => 'warning',
                            default => 'success',
                        };
                    })
                    // Hovered: each fee that makes up the total.
                    ->tooltip(fn ($record) => self::feesBreakdown($record))
                    ->searchable(false)
                    ->grow(false)
                    ->width('10%'),

                // ── Next Session ───────────────────────────────────────────────
                TextColumn::make('next_session_date')
                    ->label(__('Next Session'))
                    ->date()
                    ->description(fn ($record) => $record->distributed_at
                        ? __('Report').': '.Carbon::parse($record->distributed_at)->format(Dates::dateFormat())
                        : null
                    )
                    ->sortable()
                    ->grow(false)
                    ->width('10%')
                    // A date and its "Report: …" line each kept on one line.
                    ->extraHeaderAttributes(['style' => 'min-width: 8rem'])
                    ->extraCellAttributes(['style' => 'min-width: 8rem; white-space: nowrap']),

                TextColumn::make('initial_report_at')
                    ->date()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('final_report_at')
                    ->date()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->dateTime()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->dateTime()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes.text')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([

                // The phases matters are in (their types' phases).
                SelectFilter::make('phase')
                    ->label(__('Phase'))
                    ->options(fn (): array => Matter::query()->whereNotNull('phase')->distinct()->orderBy('phase')->pluck('phase', 'phase')->all())
                    ->multiple()
                    ->visible(fn (): bool => Type::anyWithPhases()),

                SelectFilter::make('collection_status')
                    ->label(__('Collection Status'))
                    ->options(MatterCollectionStatus::class)
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->columnSpan(2),

                SelectFilter::make('commissioning')
                    ->label(__('Commissioning'))
                    ->options([
                        'individual' => __('Individual'),
                        'committee' => __('Committee'),
                    ])
                    ->multiple()
                    ->columnSpan(2),

                SelectFilter::make('assistant_expert')
                    ->label(__('Assistant Expert'))
                    ->options(function () {
                        return Party::query()
                            ->whereExists(function ($query) {
                                $query->select('party_id')
                                    ->from('matter_party')
                                    ->whereColumn('matter_party.party_id', 'parties.id')
                                    ->whereIn('matter_party.type', ['assistant', 'external-assistant']);
                            })
                            ->orderBy('name')
                            ->pluck('name', 'id');
                    })
                    ->query(function (Builder $query, array $data) {
                        if (empty($data['values'])) {
                            return $query;
                        }

                        return $query->whereHas('matterParties', function ($q) use ($data) {
                            $q->whereIn('party_id', $data['values'])
                                ->whereIn('type', ['assistant', 'external-assistant']);
                        });
                    })
                    ->searchable()
                    ->multiple()
                    ->preload()
                    ->columnSpan(2),
                Filter::make('type')
                    ->label(__('Type'))
                    ->Schema([
                        Radio::make('type_filter_mode')
                            ->label(__('Filter Mode'))
                            ->options([
                                'only_selected' => __('Only selected type'),
                                'all_except_selected' => __('All without selected'),
                            ])
                            ->default('only_selected')
                            ->inline(),

                        Select::make('type_id')
                            ->label(__('Matter Type'))
                            ->options(fn () => Type::orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->preload()
                            ->multiple()
                            ->placeholder(__('Select a type')),
                    ])
                    ->query(function (Builder $query, array $data) {
                        if (empty($data['type_id'])) {
                            return $query;
                        }

                        $mode = $data['type_filter_mode'] ?? 'only_selected';

                        return $mode === 'all_except_selected'
                            ? $query->whereNotIn('type_id', $data['type_id'])
                            : $query->whereIn('type_id', $data['type_id']);
                    })
                    ->indicateUsing(function (array $data): array {
                        if (empty($data['type_id'])) {
                            return [];
                        }

                        $typeNames = Type::whereIn('id', (array) $data['type_id'])
                            ->pluck('name')
                            ->join(', ');

                        $mode = $data['type_filter_mode'] ?? 'only_selected';

                        return [
                            $mode === 'all_except_selected'
                                ? __('Type').': '.__('All without').' '.$typeNames
                                : __('Type').': '.$typeNames,
                        ];
                    })
                    ->columnSpan(3),

                Filter::make('distributed_at')
                    ->label(__('Received Date'))
                    ->schema([
                        Fieldset::make(__('Received Date'))->schema([
                            DatePicker::make('received_from')->label(__('From')),
                            DatePicker::make('received_until')->label(__('Until')),
                        ])->columns(2),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return $query
                            ->when($data['received_from'], fn ($q, $v) => $q->whereDate('distributed_at', '>=', $v))
                            ->when($data['received_until'], fn ($q, $v) => $q->whereDate('distributed_at', '<=', $v));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['received_from']) {
                            $indicators[] = __('Received from').': '.$data['received_from'];
                        }
                        if ($data['received_until']) {
                            $indicators[] = __('Received until').': '.$data['received_until'];
                        }

                        return $indicators;
                    })
                    ->columnSpan(3),

                Filter::make('next_session_date')
                    ->label(__('Next Session Date'))
                    ->schema([
                        Fieldset::make(__('Next Session Date'))->schema([
                            DatePicker::make('next_session_from')->label(__('From')),
                            DatePicker::make('next_session_until')->label(__('Until')),
                        ])->columns(2),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return $query
                            ->when($data['next_session_from'], fn ($q, $v) => $q->whereDate('next_session_date', '>=', $v))
                            ->when($data['next_session_until'], fn ($q, $v) => $q->whereDate('next_session_date', '<=', $v));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['next_session_from']) {
                            $indicators[] = __('Next session from').': '.$data['next_session_from'];
                        }
                        if ($data['next_session_until']) {
                            $indicators[] = __('Next session until').': '.$data['next_session_until'];
                        }

                        return $indicators;
                    })
                    ->columnSpan(3),

                Filter::make('initial_report_at')
                    ->label(__('Initial Report Date'))
                    ->schema([
                        Fieldset::make(__('Initial Report Date'))->schema([
                            DatePicker::make('reported_from')->label(__('From')),
                            DatePicker::make('reported_until')->label(__('Until')),
                        ])->columns(2),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return $query
                            ->when($data['reported_from'], fn ($q, $v) => $q->whereDate('initial_report_at', '>=', $v))
                            ->when($data['reported_until'], fn ($q, $v) => $q->whereDate('initial_report_at', '<=', $v));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['reported_from']) {
                            $indicators[] = __('Reported from').': '.$data['reported_from'];
                        }
                        if ($data['reported_until']) {
                            $indicators[] = __('Reported until').': '.$data['reported_until'];
                        }

                        return $indicators;
                    })
                    ->columnSpan(3),

                Filter::make('final_report_at')
                    ->label(__('Final Report Date'))
                    ->schema([
                        Fieldset::make(__('Final Report Date'))->schema([
                            DatePicker::make('submitted_from')->label(__('From')),
                            DatePicker::make('submitted_until')->label(__('Until')),
                        ])->columns(2),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return $query
                            ->when($data['submitted_from'], fn ($q, $v) => $q->whereDate('final_report_at', '>=', $v))
                            ->when($data['submitted_until'], fn ($q, $v) => $q->whereDate('final_report_at', '<=', $v));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['submitted_from']) {
                            $indicators[] = __('Submitted from').': '.$data['submitted_from'];
                        }
                        if ($data['submitted_until']) {
                            $indicators[] = __('Submitted until').': '.$data['submitted_until'];
                        }

                        return $indicators;
                    })
                    ->columnSpan(3),

                Filter::make('fees_amount')
                    ->label(__('Fees Amount'))
                    ->schema([
                        Fieldset::make(__('Fees Amount'))->schema([
                            TextInput::make('fees_from')
                                ->label(__('Min Amount'))
                                ->numeric()
                                ->prefix('$')
                                ->placeholder('0.00'),
                            TextInput::make('fees_until')
                                ->label(__('Max Amount'))
                                ->numeric()
                                ->prefix('$')
                                ->placeholder('∞'),
                        ])->columns(2),
                    ])
                    ->query(function (Builder $query, array $data) {
                        return $query
                            ->when($data['fees_from'], fn ($q, $v) => $q->whereHas('fees', fn ($f) => $f->havingRaw('SUM('.Fee::totalSql().') >= ?', [(float) $v])
                                ->groupBy('matter_id')
                                ->select('matter_id')
                            ))
                            ->when($data['fees_until'], fn ($q, $v) => $q->whereHas('fees', fn ($f) => $f->havingRaw('SUM('.Fee::totalSql().') <= ?', [(float) $v])
                                ->groupBy('matter_id')
                                ->select('matter_id')
                            ));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['fees_from']) {
                            $indicators[] = __('Fees min').': $'.number_format((float) $data['fees_from'], 2);
                        }
                        if ($data['fees_until']) {
                            $indicators[] = __('Fees max').': $'.number_format((float) $data['fees_until'], 2);
                        }

                        return $indicators;
                    })
                    ->columnSpan(3),

                // Both plain toggles (no schema), matching the AttentionNeededWidget
                // dashboard stats exactly so each stat's ->url() can link straight
                // into the filtered list behind its own count.
                Filter::make('awaiting_final_report')
                    ->label(__('Awaiting final report'))
                    ->query(fn (Builder $query) => $query
                        ->whereNotNull('final_report_memo_date')
                        ->whereNull('final_report_at')),

                Filter::make('unassigned')
                    ->label(__('Unassigned, still open'))
                    ->query(fn (Builder $query) => $query
                        ->whereDoesntHave('assistantsOnly')
                        ->whereNull('final_report_at')),

            ])
            ->filtersFormColumns(6)
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormWidth(Width::FourExtraLarge)
            ->deselectAllRecordsWhenFiltered(true)
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()->visible(fn ($record) => auth()->user()->can('View:Matter')),
                    EditAction::make()->visible(fn ($record) => auth()->user()->can('Update:Matter')),
                    MatterResource::duplicateAction(),
                    DeleteAction::make()->visible(fn ($record) => auth()->user()->can('Delete:Matter')),
                    RestoreAction::make()
                        ->visible(fn ($record) => $record->trashed() && auth()->user()->can('Restore:Matter')),
                    ForceDeleteAction::make()
                        ->visible(fn ($record) => $record->trashed() && auth()->user()->can('ForceDelete:Matter')),
                ]),
            ]);
    }

    /**
     * The matters list's search box. The text is split into words on spaces
     * and / - : _ \ | + (searchWords()), then:
     *
     *  - numbers: one is found in the number, the year or a fee amount; two
     *    or more are the reference — (number contains any of them) AND (year
     *    contains any of them) — so "571/2009" and "2009/571" find that
     *    matter, not one whose fee or party happens to hold 2009;
     *  - words: each belongs to the field it is found in (court, type,
     *    party). Words of the same field are OR'd ("دبي الشارقة": either
     *    court), different fields AND'd ("دبي المهاد": Dubai matters of
     *    المهاد). A word found in no field finds nothing.
     *
     * "Found" is always "contains".
     */
    public static function search(Builder $query, string $search): Builder
    {
        $words = self::searchWords($search);
        $numbers = array_values(array_filter($words, fn (string $w): bool => preg_match('/^\d[\d,.]*$/', $w) === 1));
        $texts = array_values(array_diff($words, $numbers));

        if (count($numbers) === 1) {
            $like = '%'.$numbers[0].'%';
            $amount = '%'.str_replace(',', '', $numbers[0]).'%';

            $query->where(fn (Builder $q) => $q
                ->where('number', 'like', $like)
                ->orWhere('year', 'like', $like)
                ->orWhereHas('fees', fn (Builder $f) => $f->where('amount', 'like', $amount)));
        } elseif (count($numbers) > 1) {
            foreach (['number', 'year'] as $column) {
                $query->where(function (Builder $q) use ($column, $numbers) {
                    foreach ($numbers as $number) {
                        $q->orWhere($column, 'like', '%'.$number.'%');
                    }
                });
            }
        }

        // Each word to the fields it is found in; a word in one field only
        // joins that field's OR, one in several is its own OR across them.
        $only = ['court' => [], 'type' => [], 'party' => []];
        $several = [];

        foreach ($texts as $word) {
            // Asked once a request for each word: the table builds its query several times (the rows, their count,
            // the filters), and each asked the courts, types and parties again (once() forgets in a static method).
            $in = RequestMemo::remember('matter-search-fields:'.$word, fn (): array => self::fieldsFound($word));

            match (count($in)) {
                0 => $query->whereRaw('1 = 0'),
                1 => $only[$in[0]][] = $word,
                default => $several[] = [$word, $in],
            };
        }

        foreach ($only as $field => $fieldWords) {
            if ($fieldWords !== []) {
                $query->where(fn (Builder $q) => self::fieldContains($q, $field, $fieldWords));
            }
        }

        foreach ($several as [$word, $in]) {
            $query->where(function (Builder $q) use ($word, $in) {
                foreach ($in as $field) {
                    $q->orWhere(fn (Builder $q) => self::fieldContains($q, $field, [$word]));
                }
            });
        }

        return $query;
    }

    /**
     * The fields a word is found in: courts, types, parties.
     *
     * @return list<string>
     */
    private static function fieldsFound(string $word): array
    {
        $like = '%'.$word.'%';

        return array_keys(array_filter([
            'court' => Court::query()->where('name', 'like', $like)->exists(),
            'type' => Type::query()->where('name', 'like', $like)->exists(),
            'party' => Party::query()->where('name', 'like', $like)->exists(),
        ]));
    }

    /**
     * The field contains any of the words.
     *
     * @param  list<string>  $words
     */
    private static function fieldContains(Builder $query, string $field, array $words): void
    {
        $any = function (Builder $q) use ($words): void {
            $q->where(function (Builder $q) use ($words) {
                foreach ($words as $word) {
                    $q->orWhere('name', 'like', '%'.$word.'%');
                }
            });
        };

        match ($field) {
            'court' => $query->whereHas('court', $any),
            'type' => $query->whereHas('type', $any),
            'party' => $query->whereHas('matterParties.party', $any),
        };
    }

    /**
     * The matters found (search()) in order of how close each is to the text searched:
     *
     *  - a number and a year ("5/2026" or "2026/5"): that very matter (its number written with leading zeros or
     *    not), then those of that year whose number starts with it (57, 503), then those whose number has it
     *    elsewhere (85, 26511) — the shorter number first — then the rest;
     *  - one number: the matters of that number, then of that year, then the numbers starting with it and those
     *    with it elsewhere, the shorter first, then the rest (found by a fee);
     *  - several words: the more of them in one party's name, the court's and the type's, the closer.
     *
     * Those equally close are left to the order that follows.
     */
    public static function closestFirst(Builder $query, string $search): Builder
    {
        $words = self::searchWords($search);
        $numbers = array_values(array_unique(array_filter($words, fn (string $w): bool => ctype_digit($w))));
        $texts = array_values(array_filter($words, fn (string $w): bool => preg_match('/^\d[\d,.]*$/', $w) !== 1));

        self::closestNumberFirst($query, $numbers);

        if (count($texts) > 1) {
            self::mostWordsFirst($query, $texts);
        }

        return $query;
    }

    /**
     * Each matter scored by its number and year, the lowest first: 0 the matter itself, from 1000 a number that
     * starts with the one searched, from 2000 one that has it elsewhere (each plus its length), 9999 any other.
     *
     * @param  list<string>  $numbers
     */
    private static function closestNumberFirst(Builder $query, array $numbers): void
    {
        $exact = $starts = $contains = [];
        $isYear = fn (string $number): bool => preg_match('/^(19|20)\d{2}$/', $number) === 1;

        // Each number read as the matter's, with each other one that can be a year as its year ("2009/2021": either
        // way round); a number alone, whatever the year.
        foreach ($numbers as $i => $number) {
            $years = count($numbers) === 1
                ? [null]
                : array_filter($numbers, fn (string $year, int $j): bool => $j !== $i && $isYear($year), ARRAY_FILTER_USE_BOTH);

            foreach ($years as $year) {
                $ofYear = $year === null ? '' : 'matters.year = ? and ';
                $bindings = $year === null ? [] : [(int) $year];
                $bare = ltrim($number, '0') ?: '0';

                $exact[] = ["when {$ofYear}matters.number in (?, ?, ?, ?) then 0", [...$bindings, $number, $bare, '0'.$bare, '00'.$bare]];
                $starts[] = ["when {$ofYear}matters.number like ? then 1000 + length(matters.number)", [...$bindings, $number.'%']];
                $contains[] = ["when {$ofYear}matters.number like ? then 2000 + length(matters.number)", [...$bindings, '%'.$number.'%']];
            }
        }

        if ($exact === []) {
            return;
        }

        if (count($numbers) === 1 && $isYear($numbers[0])) {
            $exact[] = ['when matters.year = ? then 1', [(int) $numbers[0]]];
        }

        $cases = [...$exact, ...$starts, ...$contains];

        $query->orderByRaw(
            'case '.implode(' ', array_column($cases, 0)).' else 9999 end',
            array_merge(...array_column($cases, 1)),
        );
    }

    /**
     * The matters with the most of the words first: those in the one party's name that has the most of them, with
     * those in the court's name and the type's.
     *
     * @param  list<string>  $words
     */
    private static function mostWordsFirst(Builder $query, array $words): void
    {
        $likes = array_map(fn (string $word): string => '%'.$word.'%', $words);
        $count = fn (string $column): string => implode(' + ', array_fill(0, count($words), "(case when {$column} like ? then 1 else 0 end)"));

        $query->orderByRaw(
            '(coalesce((select max('.$count('parties.name').') from matter_party'
            .' inner join parties on parties.id = matter_party.party_id where matter_party.matter_id = matters.id), 0)'
            .' + coalesce((select '.$count('courts.name').' from courts where courts.id = matters.court_id), 0)'
            .' + coalesce((select '.$count('types.name').' from types where types.id = matters.type_id), 0)) desc',
            [...$likes, ...$likes, ...$likes],
        );
    }

    /**
     * Newest first by when each matter was created, a supplementary matter right after the one it belongs to:
     * ordered by its own matter's creation (the matter itself, or the one it is supplementary to), then that
     * matter before its supplementary ones, these oldest first.
     */
    public static function newestFirst(Builder $query): Builder
    {
        return $query
            ->orderByRaw('(select owner.created_at from matters as owner where owner.id = coalesce(matters.parent_id, matters.id)) desc')
            ->orderByRaw('coalesce(matters.parent_id, matters.id) desc')
            ->orderByRaw('matters.parent_id is not null')
            ->orderBy('matters.id');
    }

    /**
     * The search split into its words.
     *
     * @return list<string>
     */
    public static function searchWords(string $search): array
    {
        $words = preg_split('~[\s/\-:_\\\\|+–]+~u', strtr($search, MatterSearch::DIGITS), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn (string $word): bool => ! in_array(mb_strtolower($word), ['لسنة', 'لعام', 'سنة', 'of'], true)));
    }

    /**
     * A matter's fees one by one — type, date, amount, collected — and
     * their total: the fees column's tooltip. Its fees and their payments
     * are already loaded with the list.
     */
    public static function feesBreakdown(Matter $record): ?HtmlString
    {
        if ($record->fees->isEmpty()) {
            return null;
        }

        $cell = 'padding:2px 6px;white-space:nowrap';
        $rows = $record->fees->sortBy('date')->map(function ($fee) use ($cell): string {
            $collected = (float) $fee->allocations->sum('amount');
            $note = filled($fee->description) ? '<div style="opacity:.7;font-size:11px;white-space:normal;max-width:16rem">'.e(Str::limit((string) $fee->description, 60)).'</div>' : '';

            return '<tr>'
                .'<td style="'.$cell.'">'.e($fee->type?->getLabel() ?? '—').$note.'</td>'
                .'<td style="'.$cell.'">'.e($fee->date?->format(Dates::dateFormat()) ?? '—').'</td>'
                .'<td style="'.$cell.';text-align:end;font-weight:600">'.number_format($fee->total, 2).'</td>'
                .'<td style="'.$cell.';text-align:end;opacity:.8">'.number_format($collected, 2).'</td>'
                .'</tr>';
        })->implode('');

        $total = (float) $record->fees->sum('total');
        $collected = (float) $record->fees->sum(fn ($fee) => $fee->allocations->sum('amount'));
        $head = 'padding:2px 6px;font-weight:600;opacity:.7;font-size:11px';

        return new HtmlString(
            // wakeel-fees-tip: the tooltip as wide as its table (theme.css).
            '<div class="wakeel-fees-tip"><table style="border-collapse:collapse;font-size:12px">'
            .'<thead><tr>'
            .'<th style="'.$head.';text-align:start">'.e(__('Type')).'</th>'
            .'<th style="'.$head.';text-align:start">'.e(__('Date')).'</th>'
            .'<th style="'.$head.';text-align:end">'.e(__('Amount')).'</th>'
            .'<th style="'.$head.';text-align:end">'.e(__('Collected')).'</th>'
            .'</tr></thead>'
            .'<tbody>'.$rows.'</tbody>'
            .'<tfoot><tr style="border-top:1px solid currentColor">'
            .'<td colspan="2" style="'.$cell.';font-weight:700">'.e(__('Total')).'</td>'
            .'<td style="'.$cell.';text-align:end;font-weight:700">'.number_format($total, 2).'</td>'
            .'<td style="'.$cell.';text-align:end;font-weight:700">'.number_format($collected, 2).'</td>'
            .'</tr></tfoot>'
            .'</table></div>'
        );
    }
}
