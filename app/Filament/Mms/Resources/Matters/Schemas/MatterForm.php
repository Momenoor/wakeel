<?php

namespace App\Filament\Mms\Resources\Matters\Schemas;

use App\Enums\FeeType;
use App\Enums\MatterDifficulty;
use App\Enums\MatterLevel;
use App\Filament\Mms\Resources\Parties\Schemas\PartyForm;
use App\Filament\Support\CustomFieldInput;
use App\Filament\Support\FeeVatFields;
use App\Filament\Support\InvoiceTo;
use App\Models\Fee;
use App\Models\MarketingCommission;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\Type;
use App\Services\MMS\IncentiveReversals;
use App\Services\MMS\MarketingCommissions;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class MatterForm
{
    public static function configure(Schema $schema): Schema
    {
        // Editing: the parties loaded with the matter remembered, so each row finds its own (Party::remembered()).
        if (($record = $schema->getRecord()) instanceof Matter) {
            Party::rememberLoaded($record);
        }

        return $schema
            ->components([
                Grid::make(3)
                    ->schema([
                        Group::make()
                            ->schema([
                                Section::make(__('Basic Data'))->schema([
                                    TextInput::make('year')
                                        ->label(__('Year'))
                                        // A new matter: of the last five years; one being edited keeps its year, however old.
                                        ->minValue(fn (string $operation): ?int => $operation === 'create' ? now()->subYears(5)->year : null)
                                        ->maxValue(now()->year)
                                        ->length(4)
                                        ->numeric()
                                        ->rules(['digits:4'])
                                        ->required(),
                                    TextInput::make('number')
                                        ->label(__('Number'))
                                        ->required(),

                                    DatePicker::make('received_at')
                                        ->label(__('Court Assigning Date'))
                                        ->required(),
                                    DatePicker::make('distributed_at')
                                        ->label(__('Assistant Assigning Date'))
                                        ->afterOrEqual('received_at')
                                        ->required(),
                                    DateTimePicker::make('next_session_date')
                                        ->required()
                                        ->format('Y-m-d H:i')
                                        ->seconds(false)
                                        ->afterOrEqual('received_at')
                                        ->label(__('Next Session Date'))
                                        ->live(),
                                    // Set when the matter is made; changed after only with a permission of its own.
                                    Toggle::make('is_office_work')
                                        ->label(__('Is Office Work'))
                                        ->default(false)
                                        ->disabled(fn (string $operation): bool => $operation === 'edit' && ! auth()->user()->can('UpdateOfficeWork:Matter')),
                                    DatePicker::make('initial_report_at')
                                        ->label(__('Initial Report Date'))
                                        ->visible(fn (string $operation, $record) => $operation === 'edit'
                                            && $record->initial_report_at !== null
                                            && auth()->user()->can('UpdateInitialReportDate:Matter')
                                        ),
                                    DatePicker::make('final_report_at')
                                        ->label(__('Final Report Date'))
                                        ->visible(fn (string $operation, $record) => $operation === 'edit'
                                            && $record->final_report_at !== null
                                            && auth()->user()->can('UpdateFinalReportDate:Matter')
                                        ),
                                    DatePicker::make('final_report_memo_date')
                                        ->label(__('Final Report Memo Date'))
                                        ->visible(fn (string $operation, $record) => $operation === 'edit'
                                            && $record->final_report_memo_date !== null
                                            && auth()->user()->can('UpdateFinalReportDate:Matter')
                                        ),
                                    TextInput::make('review_count')
                                        ->label(__('Review Count'))
                                        ->numeric()
                                        ->visible(fn (string $operation, $record) => $operation === 'edit'
                                            && $record->review_count !== null
                                            && auth()->user()->can('Update:Matter')
                                        )
                                        ->default(0),
                                    Toggle::make('has_substantive_changes')
                                        ->label(__('Has Substantive Changes'))
                                        ->visible(fn (string $operation, $record) => $operation === 'edit'
                                            && $record->review_count !== null
                                            && auth()->user()->can('Update:Matter')
                                        ),
                                    Toggle::make('has_court_penalty')
                                        ->label(__('Has Court Penalty'))
                                        ->visible(fn (string $operation, $record) => $operation === 'edit'
                                            && $record->review_count !== null
                                            && auth()->user()->can('Update:Matter')
                                        ),
                                ]),
                                Section::make(__('Court Data'))->schema([
                                    Select::make('court_id')
                                        ->label(__('Court'))
                                        ->relationship('court', 'name')
                                        ->searchable()
                                        ->preload()
                                        ->required()
                                        // Live: offered in "Invoice to", which follows it.
                                        ->live()
                                        ->afterStateUpdated(fn (Get $get, Set $set, $old) => InvoiceTo::courtChanged($get, $set, $old))
                                        ->columnSpanFull(),
                                    Select::make('level')
                                        ->label(__('Level'))
                                        ->options(MatterLevel::class)
                                        ->required(),
                                    Select::make('type_id')
                                        ->label(__('Type'))
                                        ->relationship('type', 'name', modifyQueryUsing: function ($query) {
                                            $query->where('active', true);
                                        })
                                        ->searchable()
                                        ->preload()
                                        ->required()
                                        ->live(),
                                    // A type with phases: the one the matter is in — {{matter.phase}} in letters and folders.
                                    Select::make('phase')
                                        ->label(__('Phase'))
                                        ->options(fn (Get $get, ?Matter $record): array => Type::remembered($get('type_id'))?->phaseOptions($record?->phase) ?? [])
                                        ->visible(fn (Get $get): bool => (bool) Type::remembered($get('type_id'))?->has_phases)
                                        ->required(),
                                    Group::make()
                                        ->schema(function (Get $get, Set $set) {
                                            $typeId = $get('type_id');
                                            if (! $typeId) {
                                                return [];
                                            }

                                            $type = Type::remembered($typeId);
                                            if (! $type) {
                                                return [];
                                            }

                                            return CustomFieldInput::components(
                                                $type->fieldDefinitions,
                                                (array) ($get('custom_fields') ?? []),
                                                fn (array $slots) => $set('custom_fields', $slots),
                                            );
                                        })
                                        ->columns(2)
                                        ->columnSpanFull(),
                                    // Set when the matter is made; changed after only with a permission of its own (it weighs on the incentives).
                                    Select::make('difficulty')
                                        ->label(__('Difficulty'))
                                        ->options(MatterDifficulty::class)
                                        ->required()
                                        ->disabled(fn (string $operation): bool => $operation === 'edit' && ! auth()->user()->can('UpdateDifficulty:Matter')),
                                    // live() is needed here so expert type options
                                    // re-evaluate when commissioning changes
                                    Toggle::make('is_committee')
                                        ->label(__('Is Committee?'))
                                        ->live()
                                        ->afterStateHydrated(function ($state, Set $set, Get $get) {
                                            $set('is_committee', $get('commissioning') === 'committee');
                                        })
                                        ->afterStateUpdated(function ($state, Set $set) {
                                            $set('commissioning', $state ? 'committee' : 'individual');
                                        })
                                        ->inline(false),
                                    Select::make('commissioning')
                                        ->label(__('Commissioning'))
                                        ->options([
                                            'individual' => __('Individual'),
                                            'committee' => __('Committee'),
                                        ])
                                        ->required()
                                        ->live()
                                        ->afterStateHydrated(function ($state, Set $set) {
                                            $set('is_committee', $state === 'committee');
                                        })
                                        ->afterStateUpdated(function ($state, Set $set) {
                                            $set('is_committee', $state === 'committee');
                                        }),
                                ]),
                            ])
                            ->columns(1)
                            ->columnSpan(1),

                        Group::make()
                            ->schema([
                                Section::make(__('Parties & Experts'))
                                    ->schema([
                                        Repeater::make('expertsOnly')
                                            ->relationship('expertsOnly')
                                            ->label(__('Experts'))
                                            ->columns(3)
                                            ->table([
                                                Repeater\TableColumn::make(__('Type'))->width('28%'),
                                                Repeater\TableColumn::make(__('Name'))->width('40%'),
                                                Repeater\TableColumn::make(__('Commission %'))->wrapHeader()->width('14%'),
                                                Repeater\TableColumn::make(__('Assists'))->width('18%'),
                                            ])
                                            ->defaultItems(1)
                                            ->default([['type' => 'certified', 'party_id' => 7358]])
                                            ->compact()
                                            ->schema([
                                                Select::make('type')
                                                    ->label(__('Type'))
                                                    ->options(function (Get $get, $livewire) {
                                                        // Layout components (Grid/Group/Section) are transparent
                                                        // to Filament's data tree — commissioning lives flat on $livewire->data
                                                        $commissioning = $livewire->data['commissioning'] ?? 'individual';
                                                        $isCommittee = $commissioning === 'committee';
                                                        $options = [
                                                            'certified' => __('Certified Expert'),
                                                            'assistant' => __('Assistant Expert'),
                                                        ];
                                                        if ($isCommittee) {
                                                            $options['external'] = __('External Expert');
                                                            $options['external-assistant'] = __('External Assistant');
                                                        }

                                                        return $options;
                                                    })
                                                    ->required()
                                                    ->live(onBlur: true) // onBlur — only re-render when leaving the field
                                                    ->afterStateUpdated(function (Set $set) {
                                                        $set('role', 'expert');
                                                        $set('party_id', null);
                                                        $set('assists_party_id', null);
                                                    })
                                                    ->columnSpan(1),

                                                // No ->live() — nothing downstream reads party_id changes
                                                self::addsParty(fn (Get $get): array => ['role' => ['expert'], 'type' => [$get('type')]], Select::make('party_id')
                                                    ->label(__('Expert Name'))
                                                    ->relationship('party', 'name', function ($query, Get $get) {
                                                        $type = $get('type');
                                                        if ($type) {
                                                            $query->withRole('expert', $type);
                                                        } else {
                                                            $query->withRole('expert');
                                                        }
                                                    })
                                                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                                    ->columnSpan(2)
                                                    ->searchable()
                                                    ->preload()
                                                    ->required(), editable: false),

                                                TextInput::make('commission_percentage')
                                                    ->label(__('Commission %'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->maxValue(100)
                                                    ->suffix('%')
                                                    ->visible(fn (Get $get) => in_array($get('type'), ['assistant', 'external-assistant'])),

                                                // An external assistant assists one of the matter's external experts: shown with them in the minutes.
                                                Select::make('assists_party_id')
                                                    ->label(__('Assists'))
                                                    ->placeholder('—')
                                                    ->options(fn (Get $get): array => self::externalExpertOptions((array) ($get('../../expertsOnly') ?? [])))
                                                    ->visible(fn (Get $get) => $get('type') === 'external-assistant'),

                                                Hidden::make('matter_id'),
                                                Hidden::make('role')->default('expert'),
                                                Hidden::make('id'),
                                            ])
                                            ->addActionLabel(__('Add Expert'))
                                            ->itemLabel(function (array $state): ?string {
                                                $type = $state['type'] ?? '';
                                                $role = $state['role'] ?? '';

                                                return $type ? "{$type} ({$role})" : null;
                                            })
                                            ->addAction(
                                                fn (Action $action) => $action
                                                    ->color('warning')
                                                    ->icon('heroicon-m-plus-circle')
                                            )
                                            ->addActionAlignment(Alignment::Start),

                                        Repeater::make('mainPartiesOnly')
                                            ->relationship('mainPartiesOnly')
                                            ->label(__('Parties'))
                                            ->columns(3)
                                            ->itemNumbers()
                                            ->schema([
                                                // Named as the matter's type calls each side (المتنازع, الطاعن …).
                                                Select::make('type')
                                                    ->label(__('Type'))
                                                    ->options(fn (Get $get) => Type::sideOptions(Type::remembered($get('../../type_id'))))
                                                    ->required()
                                                    ->live(onBlur: true) // onBlur reduces round-trips
                                                    ->afterStateUpdated(function (Get $get, Set $set) {
                                                        $party = $get('party_id');
                                                        $set('role', 'party');
                                                        $set('party_id', null);
                                                        $set('representatives', []);
                                                        InvoiceTo::partyGone($get, $set, $party, '../../');
                                                    }),

                                                // Live: the party's latest phone and email show under it.
                                                self::addsParty(['role' => ['party']], Select::make('party_id')
                                                    ->label(__('Party Name'))
                                                    ->relationship('party', 'name', function ($query) {
                                                        $query->withRole('party');
                                                    })
                                                    ->searchable()
                                                    // Not preloaded: found by typing. 50 names fetched for every row of
                                                    // the form (thousands of parties) made each open of a matter slow.
                                                    ->live()
                                                    ->helperText(fn (Get $get): ?string => self::contactLine($get('party_id')))
                                                    ->afterStateUpdated(fn (Get $get, Set $set, $old) => InvoiceTo::partyGone($get, $set, $old, '../../'))
                                                    ->columnSpan(2)
                                                    ->required()),

                                                Hidden::make('matter_id'),
                                                Hidden::make('role')->default('party'),
                                                Hidden::make('id'),

                                                Repeater::make('representatives')
                                                    ->relationship('representatives')
                                                    ->label(__('Representatives / Lawyers'))
                                                    ->table([
                                                        Repeater\TableColumn::make(__('Name'))->width('42%'),
                                                        Repeater\TableColumn::make(__('Email'))->width('33%'),
                                                        Repeater\TableColumn::make(__('Phone'))->width('25%'),
                                                    ])
                                                    ->columns(2)
                                                    // ->compact()
                                                    ->schema([
                                                        self::addsParty(['role' => ['representative']], Select::make('party_id')
                                                            ->label(__('Representative'))
                                                            ->relationship('party', 'name', function ($query) {
                                                                $query->withRole('representative');
                                                            })
                                                            ->afterStateUpdated(function (Get $get, Set $set) {
                                                                $party = Party::remembered($get('party_id'));
                                                                $set('party_email', $party?->latestEmail());
                                                                $set('party_phone', $party?->latestPhone());
                                                            })
                                                            ->live(onBlur: true)
                                                            // Not preloaded: found by typing. 50 names fetched for every row of
                                                            // the form (thousands of parties) made each open of a matter slow.
                                                            ->required()
                                                            ->searchable()
                                                            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                                            ->columnSpanFull()),
                                                        // The representative's latest email and phone — shown, not saved
                                                        // here (they're kept on the party).
                                                        TextInput::make('party_email')
                                                            ->disabled()
                                                            ->dehydrated(false)
                                                            ->afterStateHydrated(fn (TextInput $component, Get $get) => $component->state(Party::remembered($get('party_id'))?->latestEmail()))
                                                            ->extraInputAttributes(['dir' => 'ltr']),
                                                        TextInput::make('party_phone')
                                                            ->disabled()
                                                            ->dehydrated(false)
                                                            ->afterStateHydrated(fn (TextInput $component, Get $get) => $component->state(Party::remembered($get('party_id'))?->latestPhone()))
                                                            ->extraInputAttributes(['dir' => 'ltr']),
                                                        Hidden::make('role')->default('representative'),

                                                        Hidden::make('type')
                                                            ->dehydrateStateUsing(fn (Get $get) => $get('../../type')),

                                                        Hidden::make('parent_id')
                                                            ->dehydrateStateUsing(fn (Get $get) => $get('../../id')),

                                                        Hidden::make('matter_id')
                                                            ->dehydrateStateUsing(fn (Get $get, $state) => $state ?: $get('../../matter_id')),
                                                    ])
                                                    ->addAction(
                                                        fn (Action $action) => $action
                                                            ->color('warning')
                                                            ->icon('heroicon-m-plus-circle')
                                                    )
                                                    ->addActionLabel(__('Add Representative'))
                                                    ->compact()
                                                    ->columnSpanFull(),
                                            ])
                                            ->addActionLabel(__('Add Party'))
                                            // One removed: the whole form drawn again, "Invoice to" with it.
                                            ->partiallyRenderAfterActionsCalled(false)
                                            ->deleteAction(fn (Action $action) => $action->before(fn (array $arguments, Get $get, Set $set) => InvoiceTo::partyGone(
                                                $get, $set, $get('mainPartiesOnly')[$arguments['item'] ?? '']['party_id'] ?? null, exceptRow: $arguments['item'] ?? null,
                                            )))
                                            ->itemLabel(function (array $state): ?string {
                                                $type = $state['type'] ?? '';
                                                $role = $state['role'] ?? '';

                                                return $type ? __($role).' ('.__($type).')' : null;
                                            })
                                            ->addActionAlignment(Alignment::Start)
                                            ->addAction(
                                                fn (Action $action) => $action
                                                    ->color('warning')
                                                    ->icon('heroicon-m-plus-circle')
                                            ),
                                    ]),

                                // Who brought it in, and their share of it (MarketingCommissions).
                                Section::make(__('Marketing'))
                                    ->icon('heroicon-o-megaphone')
                                    ->description(__('Each marketer has a share of their own: a percentage of the fees\' basic amount, or a fixed amount. A third party\'s comes off first and is owed as a commission; an employee\'s percentage is of what is left, paid in their incentive. Earned as the client pays.'))
                                    ->collapsible()
                                    ->schema([
                                        Repeater::make('marketers')
                                            ->relationship('marketers')
                                            ->hiddenLabel()
                                            ->table([
                                                Repeater\TableColumn::make(__('Marketer')),
                                                Repeater\TableColumn::make(__('Share (%)'))->width(130),
                                                Repeater\TableColumn::make(__('Or a fixed amount'))->width(160),
                                            ])
                                            ->compact()
                                            ->defaultItems(0)
                                            // Staff or a third party, from the party itself: an employee is staff.
                                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [...$data, ...self::marketerKind($data)])
                                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => [...$data, ...self::marketerKind($data)])
                                            ->schema([
                                                self::addsParty(['role' => ['marketer']], Select::make('party_id')
                                                    ->label(__('Marketer'))
                                                    ->relationship('party', 'name', fn ($query) => $query->where(fn ($q) => $q->withRole('marketer')->orWhere(fn ($e) => $e->withRole('employee'))))
                                                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                                    ->searchable()
                                                    ->preload()
                                                    ->required()),
                                                // Of the fees' basic amount; empty: the setting's. A fixed amount typed instead wins.
                                                TextInput::make('marketing_rate')
                                                    ->label(__('Share (%)'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->maxValue(100)
                                                    ->suffix('%')
                                                    ->placeholder(fn (): string => (string) MarketingCommissions::defaultShare()),
                                                TextInput::make('marketing_fixed')
                                                    ->label(__('Or a fixed amount'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->placeholder('—'),
                                                Hidden::make('role')->default('marketer'),
                                            ])
                                            ->addActionLabel(__('Add Marketer'))
                                            ->addActionAlignment(Alignment::Start),
                                    ]),

                                Section::make(__('Fees'))
                                    ->visible(fn () => auth()->user()->can('CreateFee:Matter') || auth()->user()->can('UpdateFee:Matter'))
                                    ->schema([
                                        InvoiceTo::field(),
                                        Repeater::make('fees')
                                            ->label(__('Fees'))
                                            ->relationship('fees')
                                            // Fixed shares of the width, whatever is typed (wk-fixed-columns, the theme); long
                                            // headings and the split wrap. The rest of the width for the move and delete buttons.
                                            ->table([
                                                Repeater\TableColumn::make(__('Type'))->width('20%')->wrapHeader(),
                                                Repeater\TableColumn::make(__('Amount'))->width('21%')->wrapHeader(),
                                                Repeater\TableColumn::make(__('VAT not applicable'))
                                                    ->width('11%')
                                                    ->wrapHeader()
                                                    ->alignment(Alignment::Center),
                                                Repeater\TableColumn::make(__('Including VAT'))
                                                    ->width('11%')
                                                    ->wrapHeader()
                                                    ->alignment(Alignment::Center),
                                                Repeater\TableColumn::make(__('Basic · VAT · Total'))->width('28%')->wrapHeader(),
                                            ])
                                            ->extraAttributes(['class' => 'wk-fixed-columns'])
                                            ->compact()
                                            // Each fee's VAT on the fee itself (FeeVatFields): shown as entered, kept split.
                                            ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => [
                                                ...$data,
                                                'amount' => Fee::entered((float) $data['amount'], (float) ($data['vat'] ?? 0), (bool) ($data['is_vat_included'] ?? false)),
                                            ])
                                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [...$data, ...FeeVatFields::attributes($data)])
                                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data, Fee $record): array => [...$data, ...FeeVatFields::attributes($data, $record)])
                                            ->schema([
                                                Select::make('type')
                                                    ->label(__('Type'))
                                                    // A VAT row of before keeps its type; a new fee carries its own VAT.
                                                    ->options(fn ($state): array => FeeType::newFeeOptions($state))
                                                    ->disabled(fn ($state): bool => FeeType::isVat($state))
                                                    ->dehydrated()
                                                    ->afterStateUpdated(FeeVatFields::typeChosen())
                                                    ->live()
                                                    ->required(),

                                                TextInput::make('amount')
                                                    ->label(__('Amount'))
                                                    ->numeric()
                                                    ->required()
                                                    ->prefix(fn (Get $get) => FeeType::of($get('type'))?->isNegative() ? '-' : '+')
                                                    ->live(debounce: 400),

                                                FeeVatFields::exemptToggle()
                                                    ->extraAttributes(['class' => 'mx-4']),

                                                FeeVatFields::toggle()
                                                    ->extraAttributes(['class' => 'mx-4']),

                                                FeeVatFields::preview(),
                                            ])
                                            ->columns(1)
                                            ->addActionLabel(__('Add Fee'))
                                            // A fee whose incentive was already paid says so before it goes (IncentiveReversals).
                                            ->deleteAction(fn (Action $action) => $action
                                                ->requiresConfirmation()
                                                ->modalDescription(fn (array $arguments): string => IncentiveReversals::deleteWarning(
                                                    str_starts_with((string) ($arguments['item'] ?? ''), 'record-') ? Fee::find((int) substr($arguments['item'], 7)) : null
                                                ))),
                                    ]),
                            ])
                            ->columnSpan(2),
                    ])->columnSpanFull(),
            ]);
    }

    /** The lists of copyOf(): set on the form after it is filled — a fill reads them from the matter's (none yet). */
    public const COPIED_LISTS = ['expertsOnly', 'mainPartiesOnly', 'marketers'];

    /**
     * A new matter's form as a copy of another (Duplicate): its year, court, level, type with its phase and custom
     * fields, difficulty, commissioning, office work, and its experts, parties with their representatives and
     * marketers — as new rows, each with every field of its row. Its own are not copied: the number, the dates,
     * the next session and the fees.
     *
     * @return array<string, mixed>
     */
    public static function copyOf(Matter $source): array
    {
        $source->loadMissing(['expertsOnly', 'mainPartiesOnly.representatives.party', 'marketers']);

        $rows = fn (iterable $rows, Closure $row): array => collect($rows)
            ->mapWithKeys(fn (MatterParty $record): array => [(string) Str::uuid() => $row($record)])
            ->all();

        return [
            ...Arr::only($source->attributesToArray(), ['year', 'court_id', 'level', 'type_id', 'phase', 'custom_fields', 'difficulty', 'is_committee', 'commissioning', 'is_office_work']),
            'expertsOnly' => $rows($source->expertsOnly, fn (MatterParty $expert): array => [
                'type' => $expert->type,
                'party_id' => $expert->party_id,
                'commission_percentage' => $expert->commission_percentage,
                'matter_id' => null,
                'role' => 'expert',
                'id' => null,
            ]),
            'mainPartiesOnly' => $rows($source->mainPartiesOnly, fn (MatterParty $party): array => [
                'type' => $party->type,
                'party_id' => $party->party_id,
                'matter_id' => null,
                'role' => 'party',
                'id' => null,
                'representatives' => $rows($party->representatives, fn (MatterParty $representative): array => [
                    'party_id' => $representative->party_id,
                    'party_email' => $representative->party?->latestEmail(),
                    'party_phone' => $representative->party?->latestPhone(),
                    'role' => 'representative',
                    'type' => $party->type,
                    'parent_id' => null,
                    'matter_id' => null,
                ]),
            ]),
            'marketers' => $rows($source->marketers, fn (MatterParty $marketer): array => [
                'party_id' => $marketer->party_id,
                'marketing_rate' => $marketer->marketing_rate,
                'marketing_fixed' => $marketer->marketing_fixed,
                'role' => 'marketer',
            ]),
        ];
    }

    /**
     * The external experts picked on the form, party id => name: whom an external assistant can assist.
     *
     * @param  array<array-key, mixed>  $experts  the experts' rows as on the form
     * @return array<int, string>
     */
    public static function externalExpertOptions(array $experts): array
    {
        $ids = collect($experts)
            ->filter(fn ($row): bool => is_array($row) && ($row['type'] ?? null) === 'external' && filled($row['party_id'] ?? null))
            ->map(fn (array $row): int => (int) $row['party_id'])
            ->unique()
            ->values();

        return $ids->mapWithKeys(fn (int $id): array => [$id => (string) Party::rememberedName($id)])->filter()->all();
    }

    /**
     * "📞 0501234567 · ✉ name@example.com" — a party's latest phone and email,
     * under its name on the form.
     */
    private static function contactLine(mixed $partyId): ?string
    {
        if (blank($partyId)) {
            return null;
        }

        // Asked for on every redraw of every party row: the party read once a request (Party::remembered()).
        $party = Party::remembered($partyId);
        $parts = array_filter(['📞 '.($party?->latestPhone() ?? ''), '✉ '.($party?->latestEmail() ?? '')], fn (string $part): bool => mb_strlen($part) > 2);

        return $parts !== [] ? implode(' · ', $parts) : __('No phone or email yet');
    }

    /**
     * A party chosen in the form, and added there when it is not in the system yet: the add form finds one already
     * there by its name (only) and uses it (PartyForm::createOrUse()), with the role it is added for.
     *
     * @param  array<string, mixed>|Closure(Get): array<string, mixed>  $role  the role (and type) it is added with
     */
    private static function addsParty(array|Closure $role, Select $select, bool $editable = true): Select
    {
        return $select
            // The chosen party named whatever its roles: looked up among those of the list's role only, one without
            // it (added before it had the role, or given it in another way) showed as its id.
            ->getOptionLabelUsing(fn ($value): ?string => Party::rememberedName($value))
            ->createOptionForm(fn (Schema $schema) => PartyForm::configure($schema, picking: true))
            ->when($editable, fn (Select $select) => $select->editOptionForm(fn (Schema $schema) => PartyForm::configure($schema)))
            ->createOptionAction(fn (Action $action, Get $get) => $action->fillForm(['role' => $role instanceof Closure ? $role($get) : $role]))
            ->createOptionUsing(fn (array $data): int => PartyForm::createOrUse($data));
    }

    /**
     * A marketer row as kept: of the role "marketer", and staff when the party is an employee (paid in their
     * incentive), else external (owed a commission) — MarketingCommissions.
     *
     * @return array{role: string, type: string}
     */
    private static function marketerKind(array $data): array
    {
        $party = Party::remembered($data['party_id'] ?? null);

        return ['role' => 'marketer', 'type' => $party?->isEmployee() ? MarketingCommission::STAFF : MarketingCommission::EXTERNAL];
    }
}
