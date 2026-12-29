<?php

namespace App\Filament\Mms\Resources\Matters\Schemas;

use App\Enums\FeeStatus;
use App\Enums\FeeType;
use App\Enums\RequestStatus;
use App\Filament\Mms\Actions\Fee\CollectFeeAction;
use App\Filament\Mms\Actions\Request\ApproveRequestAction;
use App\Filament\Mms\Actions\Request\CreateRequestAction;
use App\Filament\Mms\Actions\Request\EditRequestAction;
use App\Filament\Mms\Actions\Request\RejectRequestAction;
use App\Filament\Mms\Actions\Request\ReplaceRequestFileAction;
use App\Filament\Mms\Actions\Request\RequestChangesAction;
use App\Filament\Mms\Actions\Request\ResubmitRequestAction;
use App\Filament\Mms\RelationManagers\WhatsAppMessagesRelationManager;
use App\Filament\Mms\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Mms\Resources\Incentive\MatterTypeIncentiveConfigs\MatterTypeIncentiveConfigResource;
use App\Filament\Mms\Resources\MatterRequests\Schemas\RequestHistoryEntry;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\BulkMailRelationManager;
use App\Filament\Mms\Resources\Matters\RelationManagers\EmailsRelationManager;
use App\Filament\Mms\Resources\Matters\RelationManagers\LettersRelationManager;
use App\Filament\Mms\Resources\Matters\RelationManagers\MinutesRelationManager;
use App\Filament\Mms\Resources\Matters\RelationManagers\ProgressRelationManager;
use App\Filament\Support\AttachFilesAction;
use App\Filament\Support\AttachmentFields;
use App\Filament\Support\AttachmentList;
use App\Filament\Support\EntryTable;
use App\Filament\Support\FeeInvoiceFields;
use App\Filament\Support\FeeVatFields;
use App\Filament\Support\SignPdfAction;
use App\Livewire\MatterContacts;
use App\Livewire\MatterHistoryTab;
use App\Livewire\MatterOneDriveFiles;
use App\Models\CalendarEvent;
use App\Models\Fee;
use App\Models\FeeCreditNote;
use App\Models\IncentiveAssistantLine;
use App\Models\MarketingCommission;
use App\Models\Matter;
use App\Models\MatterExpense;
use App\Models\MatterOneDriveFolder;
use App\Models\Party;
use App\Models\Type;
use App\Services\MMS\Calendar\EventMatterLinker;
use App\Services\MMS\FeeCreditNotes;
use App\Services\MMS\IncentiveCalculatorService;
use App\Services\MMS\IncentiveReversals;
use App\Services\MMS\MarketingCommissions;
use App\Services\MMS\MatterOneDriveFolders;
use App\Services\MMS\OneDriveFolderLinker;
use App\Services\MMS\Requests\RequestHistory;
use App\Support\Currency;
use App\Support\Dates;
use App\Support\FinanceViewers;
use App\Support\RequestMemo;
use App\Support\ScreenPermissions;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class MatterInfolist
{
    // ── Shared helpers ────────────────────────────────────────────────────────
    private static function refreshComponent($component): void
    {
        $component->getLivewire()->dispatch('$refresh');
    }

    private static function refreshRecord($component): void
    {
        $component->getLivewire()->getRecord()->refresh();
        static::refreshComponent($component);
    }

    private static function formatType(string $state): string
    {
        return ucfirst(str_replace('_', ' ', $state));
    }

    private static function partyTypeColor(string $state): string
    {
        return match ($state) {
            'plaintiff' => 'success',
            'defendant' => 'danger',
            'implicate-litigant' => 'warning',
            default => 'gray',
        };
    }

    private static function expertTypeColor(string $state): string
    {
        return match ($state) {
            'certified' => 'success',
            'assistant' => 'info',
            'external' => 'warning',
            default => 'gray',
        };
    }

    // ── Main configure ────────────────────────────────────────────────────────

    public static function configure(Schema $schema): Schema
    {
        // A summary strip with what is looked for first, then everything
        // else in tabs — the page used to be two long columns of sections.
        // The open tab is kept in the address (?tab=), so a refresh or a
        // shared link opens the same tab.
        return $schema
            ->columns(1)
            ->components([
                static::summarySection(),
                // The open tab in the address (?tab=fees, ?tab=letters …), by a fixed key — the same in Arabic and English,
                // so a link opens the same tab for anyone.
                Tabs::make('matter')
                    ->persistTabInQueryString('tab')
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make(__('Overview'))->key('overview', isInheritable: false)
                            ->icon('heroicon-o-document-text')
                            ->visible(fn (): bool => ScreenPermissions::can(ScreenPermissions::MATTER_OVERVIEW_TAB))
                            // Side by side on a wide screen; one under the other below it, so the parties' rows
                            // get the whole width on a tablet or a phone.
                            ->columns(['default' => 1, 'xl' => 2])
                            ->schema([
                                Grid::make(1)->columnSpan(1)->schema([
                                    static::identitySection(),
                                    static::classificationSection(),
                                    static::datesSection(),
                                ]),
                                Grid::make(1)->columnSpan(1)->schema([
                                    static::expertsSection(),
                                    static::partiesSection(),
                                ]),
                            ]),
                        // Each step so far — letters, meetings, emails, reports …
                        Tab::make(__('Progress'))->key('progress', isInheritable: false)
                            ->icon('heroicon-o-queue-list')
                            ->visible(fn ($record): bool => ScreenPermissions::can(ScreenPermissions::MATTER_PROGRESS_TAB)
                                && ProgressRelationManager::canViewForRecord($record, ViewMatter::class))
                            ->schema([
                                Livewire::make(ProgressRelationManager::class, fn ($record) => [
                                    'ownerRecord' => $record,
                                    'pageClass' => ViewMatter::class,
                                ])->key('matter-progress'),
                            ]),
                        Tab::make(__('Sessions & Events'))->key('sessions', isInheritable: false)
                            ->icon('heroicon-o-calendar-days')
                            ->visible(fn (): bool => ScreenPermissions::can(ScreenPermissions::MATTER_SESSIONS_TAB))
                            ->badge(fn ($record) => $record ? ($record->linkedCalendarEvents()->where('start_datetime', '>=', now()->startOfDay())->count() ?: null) : null)
                            ->schema([static::eventsSection()]),
                        Tab::make(__('Fees & Incentive'))->key('fees', isInheritable: false)
                            ->icon('heroicon-o-banknotes')
                            ->visible(fn (): bool => ScreenPermissions::can(ScreenPermissions::MATTER_FEES_TAB))
                            ->schema([
                                static::feesSection(),
                                static::expensesSection(),
                                static::marketingSection(),
                                static::incentiveSection(),
                            ]),
                        Tab::make(__('Requests & Notes'))->key('requests', isInheritable: false)
                            ->icon('heroicon-o-chat-bubble-left-right')
                            ->visible(fn (): bool => ScreenPermissions::can(ScreenPermissions::MATTER_REQUESTS_TAB))
                            ->badge(fn ($record) => $record ? ($record->requests()->where('status', RequestStatus::PENDING->value)->count() ?: null) : null)
                            ->badgeColor('warning')
                            // Side by side; one under the other on a narrow screen.
                            ->columns(['default' => 1, 'lg' => 2])
                            ->schema([
                                static::requestsSection(),
                                static::notesSection(),
                            ]),
                        Tab::make(__('Files'))->key('files', isInheritable: false)
                            ->icon('heroicon-o-paper-clip')
                            ->visible(fn (): bool => ScreenPermissions::can(ScreenPermissions::MATTER_FILES_TAB))
                            ->columns(['default' => 1, 'lg' => 2])
                            ->schema([
                                static::attachmentsSection(),
                                static::oneDriveSection(),
                            ]),
                        // The letters table, in its own tab rather than below
                        // the page — the same relation manager, with its
                        // Issue letter action.
                        Tab::make(__('Letters'))->key('letters', isInheritable: false)
                            ->icon('heroicon-o-envelope')
                            ->visible(fn ($record): bool => ScreenPermissions::can(ScreenPermissions::MATTER_LETTERS_TAB)
                                && LettersRelationManager::canViewForRecord($record, ViewMatter::class)
                                && ScreenPermissions::can(ScreenPermissions::MATTER_LETTERS))
                            // Counted once (the badge is asked for more than once).
                            ->badge(fn ($record) => $record ? (($record->letters_count ?? $record->loadCount('letters')->letters_count) ?: null) : null)
                            ->schema([
                                Livewire::make(LettersRelationManager::class, fn ($record) => [
                                    'ownerRecord' => $record,
                                    'pageClass' => ViewMatter::class,
                                ])->key('matter-letters'),
                            ]),
                        // Meeting minutes (محاضر): prepared, filled in at the
                        // meeting, finalised.
                        Tab::make(__('Meeting minutes'))->key('minutes', isInheritable: false)
                            ->icon('heroicon-o-clipboard-document-list')
                            ->visible(fn ($record): bool => ScreenPermissions::can(ScreenPermissions::MATTER_MINUTES_TAB)
                                && MinutesRelationManager::canViewForRecord($record, ViewMatter::class)
                                && ScreenPermissions::can(ScreenPermissions::MATTER_MINUTES))
                            ->badge(fn ($record) => $record ? (($record->minutes_count ?? $record->loadCount('minutes')->minutes_count) ?: null) : null)
                            ->schema([
                                Livewire::make(MinutesRelationManager::class, fn ($record) => [
                                    'ownerRecord' => $record,
                                    'pageClass' => ViewMatter::class,
                                ])->key('matter-minutes'),
                            ]),
                        // Its bulk mail campaigns — to creditors, parties …
                        Tab::make(__('Bulk mail'))->key('bulk-mail', isInheritable: false)
                            ->icon('heroicon-o-megaphone')
                            ->visible(fn ($record): bool => ScreenPermissions::can(ScreenPermissions::MATTER_BULK_MAIL_TAB)
                                && BulkMailRelationManager::canViewForRecord($record, ViewMatter::class))
                            ->badge(fn ($record) => $record ? (($record->bulk_mail_campaigns_count ?? $record->loadCount('bulkMailCampaigns')->bulk_mail_campaigns_count) ?: null) : null)
                            ->schema([
                                Livewire::make(BulkMailRelationManager::class, fn ($record) => [
                                    'ownerRecord' => $record,
                                    'pageClass' => ViewMatter::class,
                                ])->key('matter-bulk-mail'),
                            ]),
                        // Its email log: sent from it, and came in from its parties.
                        Tab::make(__('Emails'))->key('emails', isInheritable: false)
                            ->icon('heroicon-o-inbox')
                            ->visible(fn ($record): bool => ScreenPermissions::can(ScreenPermissions::MATTER_EMAILS_TAB)
                                && EmailsRelationManager::canViewForRecord($record, ViewMatter::class))
                            ->schema([
                                Livewire::make(EmailsRelationManager::class, fn ($record) => [
                                    'ownerRecord' => $record,
                                    'pageClass' => ViewMatter::class,
                                ])->key('matter-emails'),
                            ]),
                        // The WhatsApp messages sent about its requests, and what became of each.
                        Tab::make(__('WhatsApp'))->key('whatsapp', isInheritable: false)
                            ->icon('heroicon-o-chat-bubble-oval-left-ellipsis')
                            ->visible(fn ($record): bool => WhatsAppMessagesRelationManager::canViewForRecord($record, ViewMatter::class))
                            ->schema([
                                Livewire::make(WhatsAppMessagesRelationManager::class, fn ($record) => [
                                    'ownerRecord' => $record,
                                    'pageClass' => ViewMatter::class,
                                ])->key('matter-whatsapp'),
                            ]),
                        // Everyone it dealt with, and how to reach them.
                        Tab::make(__('Contacts'))
                            ->icon('heroicon-o-identification')
                            ->visible(fn (): bool => ScreenPermissions::can(ScreenPermissions::MATTER_CONTACTS_TAB))
                            ->schema([
                                Livewire::make(MatterContacts::class, fn ($record) => ['matter' => $record])
                                    ->key('matter-contacts')
                                    ->lazyLoaded(),
                            ]),
                        // Last: everything done to it and to what is on it, who and when (each request keeps its own too).
                        Tab::make(__('History'))->key('history', isInheritable: false)
                            ->icon('heroicon-o-clock')
                            ->visible(fn (): bool => ScreenPermissions::can(ScreenPermissions::MATTER_HISTORY_TAB))
                            ->schema([
                                Livewire::make(MatterHistoryTab::class, fn ($record) => ['matterId' => (int) $record->getKey()])
                                    ->key('matter-history')
                                    ->lazyLoaded(),
                            ]),
                    ]),
            ]);
    }

    // ── Summary ───────────────────────────────────────────────────────────────

    /**
     * The facts people open a matter for, always in view above the tabs.
     */
    private static function summarySection(): Section
    {
        return Section::make()
            ->columns(['default' => 2, 'md' => 3, 'xl' => 6])
            ->schema([
                TextEntry::make('reference_summary')
                    ->label(__('Matter'))
                    ->state(fn ($record) => $record ? $record->number.'/'.$record->year : null)
                    ->weight(FontWeight::Bold)
                    ->size(TextSize::Large),
                TextEntry::make('status_summary')
                    ->label(__('Status'))
                    ->state(fn ($record) => $record?->status?->getLabel())
                    ->badge()
                    ->color(fn ($record) => $record?->status?->getColor() ?? 'gray'),
                TextEntry::make('court.name')
                    ->label(__('Court'))
                    ->icon('heroicon-o-building-library')
                    ->placeholder('—'),
                TextEntry::make('type.name')
                    ->label(__('Type'))
                    ->icon('heroicon-o-rectangle-stack')
                    ->placeholder('—'),
                TextEntry::make('phase')
                    ->label(__('Phase'))
                    ->icon('heroicon-o-queue-list')
                    ->badge()
                    ->visible(fn ($record): bool => filled($record?->phase)),
                // How its incentive is worked out, known before any calculation runs: its type's; a type linked to
                // none is left out of the calculation.
                TextEntry::make('incentive_calculation_type')
                    ->label(__('Incentive Calculation Type'))
                    ->icon('heroicon-o-calculator')
                    ->visible(fn (Matter $record): bool => $record->type !== null && ScreenPermissions::can(ScreenPermissions::MATTER_FEES_TAB))
                    ->state(fn (Matter $record): string => $record->type->incentiveConfig?->name ?? __('Not linked'))
                    ->color(fn (Matter $record): string => $record->type->incentiveConfig ? 'primary' : 'danger')
                    ->url(fn (Matter $record): ?string => $record->type->incentiveConfig && MatterTypeIncentiveConfigResource::canView($record->type->incentiveConfig)
                        ? MatterTypeIncentiveConfigResource::getUrl('view', ['record' => $record->type->incentiveConfig])
                        : null)
                    ->belowContent(fn (Matter $record): Text => Text::make($record->type->incentiveConfig?->calculationTypeLabel()
                        ?? __('The incentive calculation skips its fees until its type is linked to one.'))
                        ->color($record->type->incentiveConfig ? 'gray' : 'danger')
                        ->size(TextSize::ExtraSmall)),
                TextEntry::make('next_session_summary')
                    ->label(__('Next Session'))
                    ->icon('heroicon-o-calendar')
                    ->state(function ($record) {
                        $next = $record?->linkedCalendarEvents()->where('start_datetime', '>=', now())->orderBy('start_datetime')->value('start_datetime');

                        return $next ?? $record?->next_session_date;
                    })
                    ->dateTime()
                    ->placeholder('—')
                    ->color('primary'),
                // The latest step of its progress.
                TextEntry::make('progress_summary')
                    ->label(__('Latest progress'))
                    ->icon('heroicon-o-queue-list')
                    ->state(function ($record): ?string {
                        $step = $record?->progress()->latest('happened_at')->latest('id')->first();

                        return $step ? $step->type->getLabel().(trim($step->title) !== $step->type->getLabel() ? ': '.$step->title : '').' — '.$step->happened_at->format(Dates::dateFormat()) : null;
                    })
                    ->placeholder('—'),
                TextEntry::make('assistants_summary')
                    ->label(__('Assistants'))
                    ->icon('heroicon-o-user-group')
                    ->state(fn ($record) => $record?->assistantList()->pluck('party.name')->filter()->implode('، ') ?: null)
                    ->placeholder('—'),
            ]);
    }

    // ── Sessions & events ─────────────────────────────────────────────────────

    /**
     * Every calendar event for the matter — from Outlook or made in Wakeel,
     * linked as its only matter or among several — upcoming then past.
     */
    private static function eventsSection(): Section
    {
        return Section::make(__('Sessions & Events'))
            ->key('matter-events')
            ->icon('heroicon-o-calendar-days')
            ->description(__('Court sessions and meetings from the calendar. Events whose title names this matter (e.g. 639/2025) are linked automatically.'))
            ->headerActions([static::linkEventAction()])
            ->schema(function ($record): array {
                if (! $record) {
                    return [];
                }

                // Read once a draw of the page — the section is built twice a draw (ViewMatter::rendering() forgets it).
                [$upcoming, $past, $pastTotal] = RequestMemo::remember('matter-page:calendar:'.$record->getKey(), function () use ($record): array {
                    $today = now()->startOfDay();
                    $events = fn () => $record->linkedCalendarEvents()->with('matters:id');

                    return [
                        $events()->where('start_datetime', '>=', $today)->orderBy('start_datetime')->get(),
                        $events()->where('start_datetime', '<', $today)->orderByDesc('start_datetime')->limit(30)->get(),
                        $events()->where('start_datetime', '<', $today)->count(),
                    ];
                });

                return [
                    // Upcoming first (soonest at the top), then past (latest
                    // at the top) — when there are any.
                    static::eventsTable('upcoming_events', __('Upcoming'), $upcoming, upcoming: true),
                    static::eventsTable('past_events', __('Past'), $past, upcoming: false)
                        ->visible($past->isNotEmpty())
                        ->extraAttributes(['class' => 'opacity-80']),
                    Text::make(__('Showing the latest :shown of :total past events.', ['shown' => $past->count(), 'total' => $pastTotal]))
                        ->color('gray')
                        ->size(TextSize::ExtraSmall)
                        ->visible($pastTotal > $past->count()),
                ];
            });
    }

    /**
     * One group of a matter's events: when, what (opening on the Calendar,
     * for those who may see it) and where from — and, while it is still to
     * come, a link to join it online.
     *
     * @param  Collection<int, CalendarEvent>  $events
     */
    private static function eventsTable(string $name, string $heading, Collection $events, bool $upcoming): RepeatableEntry
    {
        // Each event opens on the Calendar, in its own details window (for whoever may see it — asked once).
        $canView = CalendarEventResource::canViewAny();
        $url = fn (CalendarEvent $event): ?string => $canView
            ? CalendarEventResource::getUrl('index', [
                'tableAction' => 'view',
                'tableActionRecord' => $event->getKey(),
                // The calendar lists upcoming events by default.
                ...($event->start_datetime?->isPast() ? ['filters' => ['upcoming' => ['isActive' => false]]] : []),
            ])
            : null;

        return EntryTable::make($name, [
            TextEntry::make('start_datetime')
                ->label(__('Date'))
                ->hiddenLabel()
                ->formatStateUsing(fn (CalendarEvent $record): ?string => $record->start_datetime?->format(Dates::dateFormat()))
                ->weight(FontWeight::SemiBold)
                ->helperText(fn (CalendarEvent $record): ?string => $record->is_all_day ? __('All day') : $record->start_datetime?->format(Dates::timeFormat())),
            TextEntry::make('title')
                ->label(__('Title'))
                ->hiddenLabel()
                ->url($url)
                ->color(fn (CalendarEvent $record): ?string => $url($record) ? 'primary' : null)
                ->tooltip(fn (CalendarEvent $record): ?string => $url($record) ? __('Open in the calendar') : null)
                ->helperText(fn (CalendarEvent $record): string => collect([
                    filled($record->location) ? $record->location : null,
                    $record->source()->getLabel(),
                    ($others = $record->matters->count() - 1) > 0
                        ? trans_choice('{1} with 1 other matter|[2,*] with :count other matters', $others, ['count' => $others])
                        : null,
                ])->filter()->implode(' · ')),
            TextEntry::make('online_meeting_url')
                ->label(__('Join'))
                ->hiddenLabel()
                ->visible($upcoming)
                ->alignEnd()
                ->formatStateUsing(fn (): string => __('Join'))
                ->url(fn (string $state): string => $state, shouldOpenInNewTab: true)
                ->badge()
                ->color('primary'),
        ])
            ->hiddenLabel(false)
            ->label($heading.' ('.$events->count().')')
            ->state($events)
            ->placeholder(__('No upcoming sessions or events.'));
    }

    /**
     * Links an existing calendar event to this matter — found by its title
     * or date.
     */
    private static function linkEventAction(): Action
    {
        return Action::make('linkCalendarEvent')
            ->label(__('Link event'))
            ->icon('heroicon-o-link')
            ->size('sm')
            ->visible(fn ($record) => auth()->user()?->can('update', $record))
            ->schema([
                Select::make('event_id')
                    ->label(__('Event'))
                    ->helperText(__('Search by title, or a date like 29/09/2026.'))
                    ->searchable()
                    ->required()
                    ->getOptionLabelUsing(fn ($value): ?string => ($event = CalendarEvent::find($value))
                        ? $event->start_datetime?->format(Dates::dateTimeFormat()).' — '.$event->title
                        : null)
                    ->getSearchResultsUsing(function (string $search): array {
                        $query = CalendarEvent::query()->orderByDesc('start_datetime')->limit(30);
                        $day = rescue(fn () => Carbon::createFromFormat('d/m/Y', trim($search)), null, false);

                        $day
                            ? $query->whereDate('start_datetime', $day)
                            : $query->where('title', 'like', '%'.$search.'%');

                        return $query->get()->mapWithKeys(fn (CalendarEvent $event) => [
                            $event->id => $event->start_datetime?->format(Dates::dateTimeFormat()).' — '.$event->title,
                        ])->all();
                    }),
            ])
            ->action(function (array $data, $record, $component) {
                $event = CalendarEvent::find($data['event_id']);

                if ($event) {
                    $event->matters()->syncWithoutDetaching([$record->getKey()]);
                    app(EventMatterLinker::class)->tidy($event->fresh());
                }

                Notification::make()->title(__('Event linked'))->success()->send();
                static::refreshComponent($component);
            });
    }

    // ── Left column sections ──────────────────────────────────────────────────

    private static function identitySection(): Section
    {
        return Section::make(__('Basic Information'))
            ->icon('heroicon-o-hashtag')
            ->columns(['default' => 2])
            ->schema([
                TextEntry::make('year')->label(__('Year')),
                TextEntry::make('number')->label(__('Number')),
                TextEntry::make('status')->label(__('Status'))
                    ->formatStateUsing(fn ($state) => $state->getLabel())
                    ->badge()->columnSpanFull(),
                TextEntry::make('collection_status')->label(__('Collection'))->badge(),
                IconEntry::make('has_court_penalty')->label(__('Has Court Penalty'))->boolean(),
                TextEntry::make('commissioning')->label(__('Commissioning'))
                    ->formatStateUsing(fn ($state) => __($state->getLabel())),
                IconEntry::make('is_office_work')
                    ->label(__('Is Office Work'))
                    ->default(false)
                    ->boolean(),
                TextEntry::make('review_count')->label(__('Review Count')),
                IconEntry::make('has_substantive_changes')->label(__('Has Substantive Changes'))->boolean(),
                TextEntry::make('parent_id')
                    ->label(__('Parent Matter'))
                    ->numeric()
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, $record) => $state
                        ? __('Matter')." #{$record->number}/{$record->year} [#{$state}]"
                        : null
                    )
                    ->url(fn ($state) => $state ? MatterResource::getUrl('view', ['record' => $state]) : null)
                    ->icon('heroicon-o-link')
                    ->color('primary')
                    ->iconPosition(IconPosition::After)
                    ->openUrlInNewTab(),
            ]);
    }

    private static function classificationSection(): Section
    {
        return Section::make(__('Classification'))
            ->icon('heroicon-o-tag')
            ->columns(['default' => 2])
            ->schema([
                TextEntry::make('court.name')->label(__('Court'))->icon('heroicon-o-building-library'),
                TextEntry::make('type.name')->label(__('Type'))->icon('heroicon-o-rectangle-stack'),
                TextEntry::make('phase')->label(__('Phase'))->icon('heroicon-o-queue-list')->badge()->visible(fn ($record): bool => filled($record?->phase)),
                TextEntry::make('level')->label(__('Level'))->badge(),
                TextEntry::make('difficulty')->label(__('Difficulty'))->badge(),
                Group::make()
                    ->schema(function ($record) {
                        if (! $record || ! $record->type_id) {
                            return [];
                        }

                        $type = $record->type;
                        if (! $type) {
                            return [];
                        }

                        $fields = $type->fieldDefinitions;
                        $entries = [];

                        foreach ($fields as $field) {
                            $value = $record->custom_fields[$field->label] ?? null;

                            if ($value === null) {
                                continue;
                            }

                            $entry = TextEntry::make("custom_fields.{$field->label}")
                                ->label($field->label);

                            if ($field->type === 'select_input') {
                                $entry->formatStateUsing(fn ($state) => $field->displayValue($state));
                            }

                            $entries[] = $entry;
                        }

                        return $entries;
                    })
                    ->columns(['default' => 2])
                    ->columnSpanFull(),
            ]);
    }

    private static function datesSection(): Section
    {
        return Section::make(__('Key Dates'))
            ->icon('heroicon-o-calendar-days')
            ->columns(['default' => 2])
            ->schema([
                TextEntry::make('received_at')->label(__('Court Assigning Date'))->date()
                    ->icon('heroicon-o-arrow-down-tray')->placeholder('—'),
                TextEntry::make('next_session_date')->label(__('Next Session'))->dateTime()
                    ->icon('heroicon-o-calendar')->placeholder('—'),
                TextEntry::make('distributed_at')->label(__('Assistant Assigning Date'))->date()
                    ->icon('heroicon-o-arrow-down-tray')->placeholder('—'),
                TextEntry::make('initial_report_at')->label(__('Initial Report'))->date()
                    ->icon('heroicon-o-document-check')->placeholder('—'),
                TextEntry::make('final_report_at')->label(__('Final Report'))->date()
                    ->icon('heroicon-o-paper-airplane')->placeholder('—'),
                TextEntry::make('final_report_memo_date')->label(__('Final Report Memo Date'))
                    ->date()->placeholder('—'),
                TextEntry::make('created_at')->label(__('Created'))->date()->placeholder('—'),
                TextEntry::make('updated_at')->label(__('Updated'))->date()->placeholder('—'),
            ]);
    }

    private static function requestsSection(): Section
    {
        return Section::make(__('Requests'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->headerActions([static::addRequestAction()])
            ->schema([
                RepeatableEntry::make('requests')
                    ->hiddenLabel()
                    // Newest first, however they were loaded.
                    ->state(function (Matter $record) {
                        // Their histories read together, not one by one as each is drawn.
                        RequestHistory::preload($record->requests);

                        return $record->requests->sortByDesc('id')->values();
                    })
                    ->columns(['default' => 2, 'md' => 4])
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('id')->color('primary')->icon(Heroicon::Hashtag)->default(0)->label(__('Number'))->url(fn ($record) => route('filament.mms.resources.matter-requests.view', $record)),
                        TextEntry::make('requestBy.display_name')
                            ->label(__('Requester'))
                            ->placeholder(__('The system'))
                            ->weight(FontWeight::SemiBold),
                        TextEntry::make('type')
                            ->label(__('Type'))
                            ->badge()
                            ->color('info'),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge(),
                        TextEntry::make('created_at')
                            ->label(__('Created At'))
                            ->dateTime()
                            ->since()
                            ->icon('heroicon-o-calendar'),

                        TextEntry::make('comment')->label(__('Comment'))->columnSpanFull(),
                        TextEntry::make('approvedBy.display_name')
                            ->label(__('Reviewed By'))
                            ->visible(fn ($record) => $record->status !== RequestStatus::PENDING && $record->status !== RequestStatus::DISPUTED),
                        TextEntry::make('approved_at')
                            ->label(__('Date'))
                            ->icon('heroicon-o-calendar')
                            ->dateTime()
                            ->since()
                            ->visible(fn ($record) => $record->status !== RequestStatus::PENDING && $record->status !== RequestStatus::DISPUTED),
                        TextEntry::make('approved_comment')
                            ->label(__('Reviewer Comment'))
                            ->columnSpanFull()
                            ->visible(fn ($record) => ! empty($record->approved_comment)),
                        // Its steps, when there was more than the asking.
                        RequestHistoryEntry::make()
                            ->visible(fn ($record) => $record->status !== RequestStatus::PENDING || filled($record->extra['rounds'] ?? null)),
                        RepeatableEntry::make('attachments')
                            ->label(__('Attachments'))
                            ->state(fn ($record) => RequestHistoryEntry::files($record))
                            ->columnSpanFull()
                            ->columns(['default' => 1, 'sm' => 3])
                            ->visible(fn ($record) => $record->attachments->isNotEmpty())
                            ->schema([
                                TextEntry::make('name')
                                    ->hiddenLabel()
                                    ->icon('heroicon-o-paper-clip')
                                    ->url(fn ($record) => $record->url())
                                    ->openUrlInNewTab()
                                    // Another file in its place — the super admin's.
                                    ->suffixAction(ReplaceRequestFileAction::make())
                                    ->color('primary')
                                    ->columnSpan(['default' => 1, 'sm' => 2]),
                                // The step of the request it came with.
                                RequestHistoryEntry::stage()->hiddenLabel(),
                            ]),
                        // The same as on the request's own page, for whoever works from the matter and has no
                        // Requests list: approve, ask for changes, reject — and the assistant's corrected report.
                        Actions::make([
                            static::approveRequestAction(),
                            RequestChangesAction::make(),
                            static::rejectRequestAction(),
                            ResubmitRequestAction::make(),
                            EditRequestAction::make(),
                        ])
                            ->columnSpanFull()
                            ->alignEnd(),
                    ]),
            ]);
    }

    private static function notesSection(): Section
    {
        return Section::make(__('Notes'))
            ->icon('heroicon-o-chat-bubble-bottom-center-text')
            ->headerActions([static::addNoteAction()])
            ->schema([
                RepeatableEntry::make('notes')
                    ->hiddenLabel()
                    // Newest first: by when it was written, then by when it was added.
                    ->state(fn (Matter $record) => $record->notes->sortBy([['datetime', 'desc'], ['id', 'desc']])->values())
                    ->columns(2)
                    ->columnSpanFull()
                    ->visible(fn ($record) => $record?->notes?->isNotEmpty())
                    ->schema([
                        TextEntry::make('text')->label(__('Note'))->columnSpanFull(),
                        TextEntry::make('user.display_name')->label(__('By'))
                            ->icon('heroicon-o-user')->size(TextSize::ExtraSmall),
                        TextEntry::make('datetime')->label(__('Date'))
                            ->since()
                            ->dateTime()->icon('heroicon-o-clock')->size(TextSize::ExtraSmall),
                        Actions::make([
                            static::editNoteAction(),
                            static::deleteNoteAction(),
                        ])->columnSpanFull(),
                    ]),
            ]);
    }

    // ── Right column sections ─────────────────────────────────────────────────

    private static function expertsSection(): Section
    {
        return Section::make(__('Experts'))
            ->icon('heroicon-o-academic-cap')
            ->description(__('Certified experts, assistants, and external appointments'))
            ->schema([
                RepeatableEntry::make('indexedExperts')
                    ->hiddenLabel()
                    ->columns(['default' => 2, 'md' => 7])
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('type')
                            ->label(__('Role'))
                            ->formatStateUsing(fn ($state) => __($state
                                ? ucfirst(str_replace('-', ' ', $state)) : ''))
                            ->badge()
                            ->color(fn ($state) => static::expertTypeColor($state)),
                        TextEntry::make('role_index')->label('#')->badge()->color('gray'),
                        TextEntry::make('party.name')
                            ->label(__('Name'))
                            ->icon('heroicon-o-user-circle')
                            ->weight(FontWeight::SemiBold)
                            // An external assistant with the external expert they assist.
                            ->formatStateUsing(fn ($state, $record) => $record?->type === 'external-assistant' && filled($record->assists_party_id) && ($expert = Party::rememberedName($record->assists_party_id))
                                ? $state.' ('.__('Assisting :name', ['name' => $expert]).')'
                                : $state)
                            ->columnSpan(['default' => 2, 'md' => 5]),
                    ]),
            ]);
    }

    private static function partiesSection(): Section
    {
        return Section::make(__('Parties'))
            ->icon('heroicon-o-scale')
            ->description(__('Plaintiffs, defendants, and litigants with their representatives'))
            ->schema([
                RepeatableEntry::make('indexedParties')
                    ->hiddenLabel()
                    ->columns(['default' => 2, 'md' => 7])
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('type')
                            ->label(__('Role'))
                            // As the matter's type calls the side (المتنازع, الطاعن …).
                            // The matter on screen's type: each party row loaded its matter and
                            // type again.
                            ->formatStateUsing(fn ($state, $record, $livewire) => $state ? Type::sideLabel((method_exists($livewire, 'getRecord') ? $livewire->getRecord() : $record?->matter)?->type, $state) : '')
                            ->badge()
                            ->color(fn ($state) => static::partyTypeColor($state)),
                        TextEntry::make('role_index')
                            ->label('#')
                            ->badge()
                            ->color('gray'),
                        TextEntry::make('party.name')
                            ->label(__('Name'))
                            ->icon('heroicon-o-user-circle')
                            ->weight(FontWeight::SemiBold)
                            ->columnSpan(['default' => 2, 'md' => 3])
                            ->grow(),
                        // The party's latest phone and email.
                        TextEntry::make('party_contact')
                            ->label(__('Contact'))
                            ->state(fn ($record): ?string => $record?->party?->contactLine())
                            ->placeholder('—')
                            ->extraAttributes(['dir' => 'ltr', 'style' => 'text-align: start;'])
                            ->copyable()
                            ->columnSpan(['default' => 2, 'md' => 2]),
                        RepeatableEntry::make('representatives')
                            ->label(__('Representatives'))
                            ->columns(['default' => 2, 'md' => 5])
                            ->columnSpanFull()
                            ->visible(fn ($record) => $record?->representatives?->isNotEmpty())
                            ->schema([
                                TextEntry::make('party.name')->label(__('Name'))
                                    ->icon('heroicon-o-user')->columnSpan(['default' => 2, 'md' => 3]),
                                TextEntry::make('party_contact')
                                    ->label(__('Contact'))
                                    ->state(fn ($record): ?string => $record?->party?->contactLine())
                                    ->placeholder('—')
                                    ->extraAttributes(['dir' => 'ltr', 'style' => 'text-align: start;'])
                                    ->copyable()
                                    ->columnSpan(['default' => 2, 'md' => 2]),
                            ]),
                    ]),
                // Added at the meetings' minutes.
                RepeatableEntry::make('attendeesOnly')
                    ->label(__('Meeting attendees'))
                    ->columns(['default' => 2, 'md' => 5])
                    ->columnSpanFull()
                    ->visible(fn ($record) => (bool) $record?->attendeesOnly->isNotEmpty())
                    ->schema([
                        TextEntry::make('party.name')->label(__('Name'))
                            ->icon('heroicon-o-user')->columnSpan(['default' => 2, 'md' => 3]),
                        TextEntry::make('party_contact')
                            ->label(__('Contact'))
                            ->state(fn ($record): ?string => $record?->party?->contactLine())
                            ->placeholder('—')
                            ->extraAttributes(['dir' => 'ltr', 'style' => 'text-align: start;'])
                            ->copyable()
                            ->columnSpan(['default' => 2, 'md' => 2]),
                    ]),
            ]);
    }

    private static function feesSection(): Section
    {
        return Section::make(__('Fees & Collections'))
            ->key('feesSection', isInheritable: false)
            ->icon('heroicon-o-banknotes')
            ->headerActions([
                Action::make('create_fee')
                    ->visible(fn ($record) => auth()->user()->can('CreateFee:Matter'))
                    ->label(__('Add Fee'))
                    ->icon('heroicon-o-plus')
                    ->schema(fn (Matter $record): array => [
                        Select::make('type')
                            ->label(__('Type'))
                            ->options(FeeType::newFeeOptions())
                            ->afterStateUpdated(FeeVatFields::typeChosen())
                            ->live()
                            ->required(),
                        TextInput::make('amount')
                            ->label(__('Amount'))
                            ->numeric()
                            ->prefix(fn (Get $get) => FeeType::of($get('type'))?->isNegative() ? '-' : '+')
                            ->live(debounce: 400)
                            ->required(),
                        FeeVatFields::exemptToggle(),
                        FeeVatFields::toggle(),
                        FeeVatFields::preview(),
                        // Optional: today when left empty (Fee).
                        DatePicker::make('date')
                            ->label(__('Date'))
                            ->live()
                            ->default(now()),
                        Textarea::make('description')
                            ->label(__('Description')),
                        ...FeeInvoiceFields::make($record),
                        // The invoice, the contract … with it, if there is one.
                        ...AttachmentFields::given(new Fee),
                    ])->action(function (array $data, $record, $component) {
                        $fee = $record->fees()->create([...Arr::except($data, [...AttachmentFields::GIVEN, ...FeeInvoiceFields::GIVEN, 'is_vat_included', 'is_vat_exempt']), ...FeeVatFields::attributes($data)]);
                        AttachmentFields::saveGiven($fee, $data);
                        FeeInvoiceFields::saveGiven($record, $fee, $data);
                        $record->updateCollectionStatus();
                        $record->refresh();
                        $component->getLivewire()->refresh();
                    }),
            ])
            ->schema([
                // The matter's fees in all — deductions taken off: what they come to before VAT, the VAT, and the
                // total billed.
                // On a phone: the basic amount and the VAT side by side, the total under them.
                Grid::make(['default' => 2, 'md' => 3])
                    ->visible(fn (Matter $record): bool => $record->fees->isNotEmpty())
                    ->schema([
                        TextEntry::make('fees_basic')->label(__('Basic amount'))->aed()
                            ->state(fn (Matter $record): float => (float) $record->fees->sum(fn (Fee $fee): float => $fee->basicCharged())),
                        TextEntry::make('fees_vat')->label(__('VAT amount'))->aed()
                            // The VAT rows of before (FeeType::VAT) are VAT too.
                            ->state(fn (Matter $record): float => (float) $record->fees->sum(fn (Fee $fee): float => $fee->vatCharged())),
                        TextEntry::make('fees_total')->label(__('Total amount'))->aed()->weight(FontWeight::Bold)
                            ->columnSpan(['default' => 2, 'md' => 1])
                            ->state(fn (Matter $record): float => (float) $record->fees->sum(fn (Fee $fee): float => $fee->total)),
                    ]),
                RepeatableEntry::make('fees')
                    ->label(__('Fees'))
                    // Newest first: by its date, then by when it was added.
                    ->state(fn (Matter $record) => $record->fees->sortBy([['date', 'desc'], ['id', 'desc']])->values())
                    ->columns(['default' => 2, 'md' => 5])
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('total')
                            ->label(__('Fee Amount'))
                            ->aed()
                            ->weight(FontWeight::SemiBold)
                            ->icon('heroicon-o-banknotes')
                            // The whole row on a phone, room for its "Basic · VAT" line.
                            ->columnSpan(['default' => 2, 'md' => 1])
                            ->color(fn ($state, Get $get) => $get('type')?->isNegative() ? 'danger' : null)
                            // Its VAT, when it has any: "Basic ⃁ 1,000.00 · VAT ⃁ 50.00".
                            ->helperText(fn (Fee $record): ?HtmlString => match (true) {
                                (float) $record->vat !== 0.0 => new HtmlString(e(__('Basic')).' '.Currency::format((float) $record->amount).' · '.e(__('VAT')).' '.Currency::format((float) $record->vat)),
                                // VAT not applicable to it: said so, not taken for a fee of before.
                                (bool) $record->is_vat_exempt => new HtmlString(e(__('No VAT'))),
                                default => null,
                            }),
                        TextEntry::make('collected_amount')
                            ->label(__('Collected'))
                            ->aed()
                            ->icon('heroicon-o-check-circle')
                            ->getStateUsing(fn ($record) => $record?->allocations?->sum('amount') ?? 0)
                            // As its status reads it: within a dirham of its total, paid.
                            ->color(fn ($state, Fee $record): string => match (Fee::statusOf((float) $record->total, (float) $state)) {
                                FeeStatus::PAID, FeeStatus::OVERPAID => 'success',
                                FeeStatus::PARTIAL => 'warning',
                                default => 'danger',
                            }),
                        TextEntry::make('type')->label(__('Type'))->badge(),

                        TextEntry::make('date')->label(__('Date'))
                            ->date()->icon('heroicon-o-calendar'),

                        Actions::make([
                            static::collectFeeAction(),
                            static::attachFilesAction('attachFeeFiles', fn () => auth()->user()->can('CreateFee:Matter') || auth()->user()->can('UpdateFee:Matter')),
                            static::creditNoteAction(),
                            static::editFeeAction(),
                            static::deleteFeeAction(),
                        ])->alignEnd()->columnSpan(['default' => 2, 'md' => 1]),
                        TextEntry::make('description')->label(__('Description'))
                            ->placeholder('—')->columnSpan(['default' => 2, 'md' => 2]),
                        FeeInvoiceFields::entry(),
                        AttachmentList::make(),
                        // What it was reduced by: each credit note, its document with it.
                        RepeatableEntry::make('creditNotes')
                            ->label(__('Credit notes'))
                            ->columns(['default' => 2, 'md' => 5])
                            ->columnSpanFull()
                            ->visible(fn (Fee $record): bool => $record->creditNotes->isNotEmpty())
                            ->schema([
                                TextEntry::make('total')->label(__('Amount'))->aed()->weight(FontWeight::SemiBold)->color('danger')
                                    ->columnSpan(['default' => 2, 'md' => 1])
                                    ->helperText(fn (FeeCreditNote $record): ?string => (float) $record->vat !== 0.0
                                        ? __('Basic').' '.number_format((float) $record->basic, 2).' · '.__('VAT').' '.number_format((float) $record->vat, 2)
                                        : null),
                                TextEntry::make('number')->label(__('Credit note number'))->placeholder('—'),
                                TextEntry::make('date')->label(__('Date'))->date(),
                                TextEntry::make('reason')->label(__('Reason'))->placeholder('—'),
                                Actions::make([
                                    static::attachFilesAction('attachCreditNoteFiles', fn () => auth()->user()->can('UpdateFee:Matter')),
                                    static::deleteCreditNoteAction(),
                                ])->alignEnd(),
                                AttachmentList::make()->label(__('Documents')),
                            ]),
                        RepeatableEntry::make('allocations')
                            ->label(__('Payment History'))
                            ->columns(['default' => 2, 'md' => 4])
                            ->columnSpanFull()
                            ->visible(fn ($record) => $record?->allocations?->isNotEmpty())
                            ->schema([
                                TextEntry::make('amount')->label(__('Amount'))
                                    ->aed()->weight(FontWeight::SemiBold)->color('success'),
                                TextEntry::make('date')->label(__('Date'))->date(),
                                TextEntry::make('description')->label(__('Notes'))
                                    ->placeholder('—')->columnSpan(['default' => 2, 'md' => 2]),
                                AttachmentList::make()->label(__('Receipts')),
                                Actions::make([
                                    static::attachFilesAction('attachPaymentFiles', fn () => auth()->user()->can('CollectFee:Matter')),
                                    static::editAllocationAction(),
                                    static::deleteAllocationAction(),
                                ])->columnSpanFull(),
                            ]),
                    ]),
            ]);
    }

    /**
     * The matter's expenses: what the client gave for its procedures (its fees of type "Matter expenses", collected
     * as any fee), what was paid out of it — each with its receipt — and the balance; not the office's revenue.
     */
    private static function expensesSection(): Section
    {
        return Section::make(__('Matter expenses'))
            ->key('expensesSection', isInheritable: false)
            ->icon('heroicon-o-receipt-refund')
            ->description(__('Received from the client for the matter\'s procedures — a fee of type "Matter expenses" — and paid out for them.'))
            ->visible(fn (Matter $record): bool => $record->expenses->isNotEmpty()
                || $record->fees->contains(fn (Fee $fee): bool => (bool) $fee->type?->isPassThrough())
                || auth()->user()->can('CreateFee:Matter'))
            ->collapsible()
            ->headerActions([static::addExpenseAction()])
            ->schema([
                Grid::make(['default' => 2, 'md' => 4])
                    ->schema([
                        TextEntry::make('expenses_charged')->label(__('Charged to the client'))->aed()
                            ->state(fn (Matter $record): float => $record->expensesSummary()['charged']),
                        TextEntry::make('expenses_received')->label(__('Received from the client'))->aed()->color('success')
                            ->state(fn (Matter $record): float => $record->expensesSummary()['received']),
                        TextEntry::make('expenses_spent')->label(__('Paid out'))->aed()->color('danger')
                            ->state(fn (Matter $record): float => $record->expensesSummary()['spent']),
                        TextEntry::make('expenses_balance')->label(__('Balance'))->aed()->weight(FontWeight::Bold)
                            ->state(fn (Matter $record): float => $record->expensesSummary()['balance'])
                            ->color(fn (float $state): string => $state < 0 ? 'danger' : ($state > 0 ? 'warning' : 'success'))
                            ->helperText(fn (float $state): ?string => match (true) {
                                $state < 0 => __('Paid out before it was received: to collect from the client.'),
                                $state > 0 => __('Received and not paid out yet: to spend, or to refund to the client.'),
                                default => null,
                            }),
                    ]),
                RepeatableEntry::make('expenses')
                    ->hiddenLabel()
                    // Newest first.
                    ->state(fn (Matter $record) => $record->expenses->sortBy([['date', 'desc'], ['id', 'desc']])->values())
                    ->visible(fn (Matter $record): bool => $record->expenses->isNotEmpty())
                    ->columns(['default' => 2, 'md' => 5])
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('amount')->label(__('Amount'))->aed()->weight(FontWeight::SemiBold)->color('danger'),
                        TextEntry::make('date')->label(__('Date'))->date()->icon('heroicon-o-calendar'),
                        TextEntry::make('payee')->label(__('Paid to'))->placeholder('—'),
                        TextEntry::make('description')->label(__('For'))->placeholder('—'),
                        Actions::make([
                            static::attachFilesAction('attachExpenseFiles', fn () => auth()->user()->can('CreateFee:Matter') || auth()->user()->can('UpdateFee:Matter')),
                            static::editExpenseAction(),
                            static::deleteExpenseAction(),
                        ])->alignEnd(),
                        AttachmentList::make()->label(__('Receipts')),
                    ]),
            ]);
    }

    /**
     * Who brought the matter in: each marketer, staff or a third party, their part of the share and what they have
     * earned of it so far — as the client paid (MarketingCommissions). An assistant of the matter sees no colleague
     * of the office who marketed it — what a colleague earns is not theirs to see — only a third party, and
     * themselves if they marketed it; none left to see, no section.
     */
    private static function marketingSection(): Section
    {
        return Section::make(__('Marketing'))
            ->key('marketingSection', isInheritable: false)
            ->icon('heroicon-o-megaphone')
            ->visible(fn (Matter $record): bool => static::marketingRows($record) !== [])
            ->collapsible()
            ->description(__('Each marketer\'s own share of the fees\' basic amount; a third party\'s comes off before an employee\'s percentage.'))
            ->schema([
                RepeatableEntry::make('marketing_rows')
                    ->hiddenLabel()
                    ->state(fn (Matter $record): array => static::marketingRows($record))
                    ->columns(['default' => 2, 'md' => 5])
                    ->schema([
                        TextEntry::make('name')->label(__('Marketer'))->weight(FontWeight::SemiBold),
                        TextEntry::make('kind')->label(__('Kind'))->badge(),
                        TextEntry::make('share')->label(__('Share')),
                        TextEntry::make('earned')->label(__('Earned so far'))->aed(),
                        TextEntry::make('settled')->label(__('Paid so far'))->aed()->color('success'),
                    ]),
            ]);
    }

    /**
     * The section's rows, those the viewer may see (marketingSection()).
     *
     * @return list<array<string, mixed>>
     */
    private static function marketingRows(Matter $record): array
    {
        $marketers = $record->marketers->keyBy('party_id');
        $earned = $record->marketingCommissions->groupBy('party_id');
        $kind = fn ($partyId): ?string => $marketers->has($partyId) ? MarketingCommissions::kindOf($marketers[$partyId]) : $earned->get($partyId)?->first()?->kind;

        // The viewer an assistant of this matter: its staff marketers hidden, but for themselves.
        $viewer = auth()->user()?->party?->getKey();
        $assistant = $viewer !== null && $record->assistantList()->contains('party_id', $viewer);

        return $marketers->keys()->merge($earned->keys())->unique()
            ->reject(fn ($partyId): bool => $assistant && $kind($partyId) === MarketingCommission::STAFF && (int) $partyId !== (int) $viewer)
            ->map(fn ($partyId): array => [
                'name' => $marketers->get($partyId)?->party?->name ?? $earned->get($partyId)?->first()?->party?->name ?? '—',
                'kind' => MarketingCommission::kindLabel($kind($partyId)),
                'share' => $marketers->has($partyId) ? MarketingCommissions::shareLabel($marketers[$partyId]) : '—',
                'earned' => (float) $earned->get($partyId, collect())->sum('amount'),
                // Staff: paid in a calculation; external: marked paid.
                'settled' => (float) $earned->get($partyId, collect())->filter(fn (MarketingCommission $c): bool => $c->paid_at !== null || ($c->calculation?->isFinalized() ?? false))->sum('amount'),
            ])->values()->all();
    }

    /** The fields of an expense paid out, as added and as changed. */
    private static function expenseFields(): array
    {
        return [
            TextInput::make('amount')->label(__('Amount'))->numeric()->minValue(0.01)->required()->prefix(Currency::symbol()),
            DatePicker::make('date')->label(__('Date'))->default(now())->required(),
            TextInput::make('payee')->label(__('Paid to'))->maxLength(255),
            Textarea::make('description')->label(__('For'))->rows(2),
        ];
    }

    private static function addExpenseAction(): Action
    {
        return Action::make('addExpense')
            ->label(__('Record expense paid'))
            ->icon('heroicon-o-plus')
            ->visible(fn () => auth()->user()->can('CreateFee:Matter'))
            ->modalHeading(__('Record expense paid'))
            ->schema([
                ...static::expenseFields(),
                // The receipt with it, if there is one.
                ...AttachmentFields::given(new MatterExpense),
            ])
            ->action(function (array $data, Matter $record, $component) {
                $expense = $record->expenses()->create(Arr::only($data, ['amount', 'date', 'payee', 'description']));
                AttachmentFields::saveGiven($expense, $data);
                static::refreshRecord($component);
            });
    }

    private static function editExpenseAction(): Action
    {
        return Action::make('editExpense')
            ->label(__('Edit'))
            ->iconButton()
            ->icon('heroicon-o-pencil')
            ->visible(fn () => auth()->user()->can('UpdateFee:Matter'))
            ->modalHeading(__('Edit expense paid'))
            ->schema(static::expenseFields())
            ->fillForm(fn (MatterExpense $record): array => $record->only(['amount', 'date', 'payee', 'description']))
            ->action(function (array $data, MatterExpense $record, $component) {
                $record->update(Arr::only($data, ['amount', 'date', 'payee', 'description']));
                static::refreshRecord($component);
            });
    }

    private static function deleteExpenseAction(): Action
    {
        return Action::make('deleteExpense')
            ->label(__('Delete'))
            ->iconButton()
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn () => auth()->user()->can('DeleteFee:Matter'))
            ->requiresConfirmation()
            ->action(function (MatterExpense $record, $component) {
                $record->delete();
                static::refreshRecord($component);
            });
    }

    private static function incentiveSection(): Section
    {
        return Section::make(__('Incentive'))
            ->icon('heroicon-o-calculator')
            ->description(__('Finalized incentive calculations for this matter'))
            ->visible(fn ($record) => $record && static::visibleIncentiveLines($record)->isNotEmpty())
            ->schema(function ($record) {
                if (! $record) {
                    return [];
                }

                $service = app(IncentiveCalculatorService::class);

                return static::visibleIncentiveLines($record)
                    ->groupBy(fn (IncentiveAssistantLine $al) => $al->incentiveLine->incentive_calculation_id)
                    ->map(function (Collection $assistantLines, int $calculationId) use ($record, $service) {
                        // A matter with several fees has one line per fee in a
                        // calculation; the assistants hang off the first.
                        $feeLines = $record->incentiveLines()->where('incentive_calculation_id', $calculationId)->fromFees()->with('deductions')->get();
                        // The matter's own line: not a paid share taken back beside it (calculated again there).
                        $line = ($assistantLines->first(fn (IncentiveAssistantLine $al): bool => $al->isMatterShare()) ?? $assistantLines->first())->incentiveLine;

                        $rows = $assistantLines->map(function (IncentiveAssistantLine $al) use ($service, $calculationId) {
                            $fixed = (float) ($service->fixedDeductionByLine($calculationId, $al->party_id)[$al->id] ?? 0);

                            return [
                                'name' => ($al->party?->name ?? '—').($al->incentive_reversal_id !== null ? ' — '.__('Paid before, taken back') : ''),
                                'override' => $al->percentage_override !== null,
                                'share' => (float) $al->share_amount,
                                'extra' => (float) $al->extra_amount,
                                'extra_pct' => (float) $al->extra_percentage,
                                'penalty' => (float) $al->minimum_penalty_amount,
                                'penalty_pct' => (float) $al->minimum_penalty_pct,
                                'fixed' => $fixed,
                                'net' => $al->isMatterShare() ? max(0.0, round((float) $al->total_amount - $fixed, 2)) : (float) $al->total_amount,
                            ];
                        })->values()->all();

                        $deductionTypes = $feeLines->flatMap->deductions
                            ->map(fn ($d) => '−'.$d->percentage.'% '.$d->typeLabel())
                            ->unique()->implode(' · ');

                        return Group::make()
                            ->columns(['default' => 2, 'md' => 6])
                            ->columnSpanFull()
                            ->schema([
                                TextEntry::make("incentive_{$calculationId}_calc")
                                    ->label(__('Calculation'))
                                    ->state($line->calculation?->name ?? '—'),
                                TextEntry::make("incentive_{$calculationId}_difficulty")
                                    ->label(__('Difficulty'))
                                    ->badge()
                                    ->state($line->difficulty ?: '—'),
                                TextEntry::make("incentive_{$calculationId}_days")
                                    ->label(__('Days'))
                                    ->state($line->completion_days ?? '—'),
                                TextEntry::make("incentive_{$calculationId}_rate")
                                    ->label(__('Rate %'))
                                    ->state($line->effective_percentage.'%'),
                                TextEntry::make("incentive_{$calculationId}_deductions")
                                    ->label(__('Deductions'))
                                    ->color('danger')
                                    ->state($line->total_deduction_pct > 0 ? '-'.$line->total_deduction_pct.'%' : '—')
                                    ->helperText($deductionTypes ?: null),
                                // These two figures are DIFFERENT stages of the
                                // same calculation, not the same number twice:
                                // the base is the office's fee × rate −
                                // deductions; each assistant's figures below
                                // apply their own rate and any monthly bonus,
                                // shortfall penalty or fixed deduction.
                                TextEntry::make("incentive_{$calculationId}_net")
                                    ->label(__('Incentive Base'))
                                    ->helperText(__('The fee at this rate, before the assistant rate is applied — not the amount paid out.'))
                                    ->state(Currency::label(number_format((float) $feeLines->sum('net_amount'), 2).' AED')),
                                static::incentiveBreakdown("incentive_{$calculationId}_assistants", $rows)
                                    ->label(__('Paid to Assistants'))
                                    ->columnSpanFull()
                                    ->helperText(__('Each assistant\'s rate on the incentive base above, plus any monthly bonus, less any shortfall penalty and their fixed deduction (spread over their matters) — so it will not equal the base.')),
                            ]);
                    })->values()->all();
            });
    }

    /**
     * Each assistant's incentive on one matter: share, then what was added
     * and taken off, then what is paid — totalled when there are several.
     *
     * @param  list<array{name: string, override: bool, share: float, extra: float, extra_pct: float, penalty: float, penalty_pct: float, fixed: float, net: float}>  $rows
     */
    private static function incentiveBreakdown(string $name, array $rows): RepeatableEntry
    {
        $money = fn (float $v): string => number_format($v, 2);
        // An amount added or taken off, with its percentage: "+50.00 (10%)";
        // in the totals row the plain sum.
        $change = fn (string $sign, string $pct) => fn (float $state, TextEntry $component): string => match (true) {
            EntryTable::isTotal($component) => $money($state),
            $state <= 0 => '—',
            default => $sign.$money($state).(($p = (float) (EntryTable::row($component)[$pct] ?? 0)) > 0 ? ' ('.($p + 0).'%)' : ''),
        };
        $color = fn (string $color) => fn (TextEntry $component): ?string => EntryTable::isTotal($component) ? null : $color;

        if (count($rows) > 1) {
            $rows[] = [
                'total' => true,
                'name' => __('Total'),
                ...collect(['share', 'extra', 'penalty', 'fixed', 'net'])->mapWithKeys(fn (string $key) => [$key => array_sum(array_column($rows, $key))])->all(),
            ];
        }

        return EntryTable::make($name, [
            TextEntry::make('name')
                ->label(__('Assistant'))
                ->formatStateUsing(fn (string $state, TextEntry $component): string => $state.(EntryTable::row($component)['override'] ?? false ? ' ('.__('override').')' : ''))
                ->weight(EntryTable::totalWeight(...)),
            EntryTable::amount('share', __('Share')),
            TextEntry::make('extra')->label(__('Extra'))->alignEnd()->formatStateUsing($change('+', 'extra_pct'))->color($color('success'))->weight(EntryTable::totalWeight(...)),
            TextEntry::make('penalty')->label(__('Penalty'))->alignEnd()->formatStateUsing($change('−', 'penalty_pct'))->color($color('danger'))->weight(EntryTable::totalWeight(...)),
            TextEntry::make('fixed')
                ->label(__('Fixed Deduction'))
                ->alignEnd()
                ->formatStateUsing(fn (float $state, TextEntry $component): string => EntryTable::isTotal($component) ? $money($state) : ($state > 0 ? '−'.$money($state) : '—'))
                ->color($color('danger'))
                ->weight(EntryTable::totalWeight(...)),
            TextEntry::make('net')->label(__('Net'))->alignEnd()->aed()->weight(FontWeight::Bold),
        ])
            ->hiddenLabel(false)
            ->state($rows);
    }

    /**
     * The finalized assistant lines on this matter the viewer may see: every assistant's for a super admin,
     * otherwise the viewer's own and their administered assistants' (User::ownMatterPartyIds()).
     *
     * @return Collection<int, IncentiveAssistantLine>
     */
    private static function visibleIncentiveLines($record): Collection
    {
        $user = auth()->user();
        $seesAll = $user?->isSuperAdmin() ?? false;
        $parties = $user?->ownMatterPartyIds() ?? [];

        // Kept to the finance viewers, when some are chosen (Settings → General) — the super admin too.
        if (! FinanceViewers::allows($user) || (! $seesAll && $parties === [])) {
            return collect();
        }

        // Asked for by three sections on each render: once a request.
        return RequestMemo::remember('matter_incentive_lines_'.$record->getKey().'_'.($user?->getKey() ?? 0), fn (): Collection => IncentiveAssistantLine::query()
            ->whereHas('incentiveLine', fn ($q) => $q->where('matter_id', $record->getKey())
                ->whereHas('calculation', fn ($q) => $q->where('status', 'finalized')))
            ->when(! $seesAll, fn ($q) => $q->whereIn('party_id', $parties))
            ->with(['party', 'incentiveLine.calculation'])
            ->orderBy('id')
            ->get());
    }

    /**
     * The matter's folders in its assistants' OneDrive: a super admin sees every assistant's, anyone else
     * their own and their administered assistants'. "Create folders" makes
     * any missing or failed one again — folders already made stay as they
     * are.
     */
    private static function visibleOneDriveFolders($record): Collection
    {
        // Read once a draw of the page: asked for by the section's visibility and its entries alike.
        return RequestMemo::remember('matter-page:onedrive-folders:'.$record->getKey().':'.(auth()->id() ?? 0), fn (): Collection => MatterOneDriveFolders::visibleTo($record, auth()->user()));
    }

    private static function showsOneDrive($record): bool
    {
        return $record && (
            static::visibleOneDriveFolders($record)->isNotEmpty()
            || (MatterOneDriveFolders::enabled() && auth()->user()?->can('update', $record) && $record->assistantList()->isNotEmpty())
        );
    }

    private static function oneDriveSection(): Section
    {
        return Section::make(__('OneDrive'))
            ->key('matter-onedrive')
            ->icon('heroicon-o-cloud')
            ->collapsible()
            ->visible(fn ($record) => static::showsOneDrive($record))
            ->headerActions([
                Action::make('createOneDriveFolders')
                    ->label(__('Create folders'))
                    ->icon('heroicon-o-folder-plus')
                    ->size('sm')
                    ->visible(fn ($record) => auth()->user()?->can('update', $record) && $record->assistantList()->isNotEmpty())
                    ->requiresConfirmation()
                    ->modalDescription(__('Makes the folder in each assistant\'s OneDrive where it is missing or failed. Folders already made are not changed.'))
                    ->action(function ($record, $livewire) {
                        $queued = $record->assistantList()->pluck('party_id')->unique()
                            ->map(fn ($partyId) => MatterOneDriveFolders::queue($record, (int) $partyId))
                            ->filter(fn ($folder) => ! $folder->isCreated())
                            ->count();

                        Notification::make()
                            ->title($queued ? __(':count folder(s) queued — they appear here within a minute.', ['count' => $queued]) : __('Every assistant already has the folder.'))
                            ->success()
                            ->send();

                        // The file manager shows them as they now are.
                        $livewire->dispatch('onedrive-folders-changed');
                    }),
                // The super admin's: each folder of the matter made right even when made already — every subfolder
                // of its structure there (made, or renamed from another spelling of its name), and its standard name.
                Action::make('fixOneDriveFolders')
                    ->label(__('Fix folders'))
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->color('gray')
                    ->size('sm')
                    ->visible(fn ($record): bool => (auth()->user()?->isSuperAdmin() ?? false)
                        && MatterOneDriveFolders::enabled()
                        && $record->oneDriveFolders()->where('status', MatterOneDriveFolder::CREATED)->whereNotNull('drive_item_id')->exists())
                    ->modalHeading(__('Fix the matter\'s folders'))
                    ->modalDescription(__('In each assistant\'s folder of this matter: every subfolder of its structure (the matter type\'s, and its phase\'s) is made where missing, and one there under another spelling of its name is renamed to it — the emails and files kept in it stay linked. Nothing is deleted.'))
                    ->schema([
                        Toggle::make('rename_main')
                            ->label(__('Give the matter\'s folder its standard name too'))
                            ->helperText(fn ($record): string => __('":name". Not for a folder shared with another matter of the case.', ['name' => MatterOneDriveFolders::folderName($record)]))
                            ->default(true),
                    ])
                    ->modalSubmitActionLabel(__('Fix'))
                    ->action(function ($record, array $data, $livewire): void {
                        abort_unless(auth()->user()?->isSuperAdmin() ?? false, 403);
                        @set_time_limit(300);

                        try {
                            $done = app(MatterOneDriveFolders::class)->repair($record, (bool) ($data['rename_main'] ?? true));
                        } catch (\Throwable $e) {
                            report($e);
                            Notification::make()->danger()->title(__('The folders could not be fixed'))->body($e->getMessage())->persistent()->send();

                            return;
                        }

                        $lines = [
                            ...array_map(fn (string $line): string => __('Renamed: :what', ['what' => $line]), [...$done['main'], ...$done['renamed']]),
                            ...array_map(fn (string $line): string => __('Made: :what', ['what' => $line]), $done['created']),
                            ...$done['notes'],
                        ];

                        Notification::make()
                            ->success()
                            ->title($lines === [] ? __('The folders were already right.') : __('The matter\'s folders fixed'))
                            ->body(implode("\n", $lines) ?: null)
                            ->persistent($lines !== [])
                            ->send();

                        $livewire->dispatch('onedrive-folders-changed');
                    }),
                // A matter from before: its folder already in OneDrive, as it
                // is named, linked — once for each assistant.
                Action::make('linkOneDriveFolder')
                    ->label(__('Link existing folder'))
                    ->icon('heroicon-o-link')
                    ->color('gray')
                    ->size('sm')
                    ->visible(fn ($record) => auth()->user()?->can('update', $record) && OneDriveFolderLinker::unlinked($record)->isNotEmpty())
                    ->modalDescription(__('Choose the folder already in the assistant\'s OneDrive for this matter — any name, anywhere. It is linked as it is: not renamed, nothing made in it.'))
                    ->modalSubmitActionLabel(__('Link'))
                    ->fillForm(fn ($record): array => ['party_id' => OneDriveFolderLinker::unlinked($record)->first()?->getKey()])
                    ->schema(fn ($record): array => [
                        Select::make('party_id')
                            ->label(__('Assistant'))
                            ->options(fn () => OneDriveFolderLinker::unlinked($record)->pluck('name', 'id')->all())
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn ($set) => $set('drive_item_id', null)),
                        Select::make('drive_item_id')
                            ->label(__('Folder'))
                            ->helperText(__('★ has the matter\'s number and year. Type to search the whole OneDrive.'))
                            ->searchable()
                            ->options(fn (Get $get): array => ($assistant = Party::find($get('party_id')))
                                ? rescue(fn () => app(OneDriveFolderLinker::class)->choices($record, $assistant), [], false) : [])
                            ->getSearchResultsUsing(fn (Get $get, string $search): array => ($assistant = Party::find($get('party_id')))
                                ? rescue(fn () => app(OneDriveFolderLinker::class)->search($assistant, $search), [], false) : [])
                            ->getOptionLabelUsing(fn (Get $get, $value): ?string => ($assistant = Party::find($get('party_id')))
                                ? app(OneDriveFolderLinker::class)->label($assistant, (string) $value) : null)
                            ->required(),
                    ])
                    ->action(function ($record, array $data, $livewire): void {
                        try {
                            $folder = app(OneDriveFolderLinker::class)->link($record, Party::findOrFail($data['party_id']), (string) $data['drive_item_id']);
                        } catch (\Throwable $e) {
                            Notification::make()->danger()->title(__('The folder could not be linked'))->body($e->getMessage())->persistent()->send();

                            return;
                        }

                        Notification::make()->success()->title(__('":name" linked to this matter.', ['name' => $folder->folder_name]))->send();
                        $livewire->dispatch('onedrive-folders-changed');
                    }),
            ])
            // Its folders as a file manager — each assistant's, with how
            // one not yet made is going.
            ->schema([
                // After the page: OneDrive takes a moment (a spinner meanwhile).
                Livewire::make(MatterOneDriveFiles::class, fn ($record) => ['matter' => $record])
                    ->key('matter-onedrive-files')
                    ->lazyLoaded(),
            ]);
    }

    private static function attachmentsSection(): Section
    {
        return Section::make(__('Attachments'))
            ->icon('heroicon-o-paper-clip')
            // Beside OneDrive; the whole width when it isn't shown.
            ->columnSpan(fn ($record) => static::showsOneDrive($record) ? 1 : 'full')
            ->headerActions([static::addAttachmentsAction()])
            ->schema([
                RepeatableEntry::make('attachments')
                    ->hiddenLabel()
                    // On a phone three short rows: the name; its buttons, type and extension; its size and date.
                    ->columns(['default' => 3, 'md' => 5])
                    ->columnSpanFull()
                    ->visible(fn ($record) => $record?->attachments?->isNotEmpty())
                    ->schema([
                        TextEntry::make('name')
                            ->label(__('Name'))
                            ->weight(FontWeight::SemiBold)
                            ->columnSpan(['default' => 3, 'md' => 4])
                            ->alignStart()
                            ->icon('heroicon-o-document-text')
                            ->url(fn ($record) => $record->url())
                            ->openUrlInNewTab()
                            ->alignJustify(),
                        Actions::make([
                            static::downloadAttachmentAction(),
                            SignPdfAction::make('signAttachment'),
                            static::deleteAttachmentAction(),
                        ])->alignEnd(),
                        TextEntry::make('type')
                            ->label(__('Type'))
                            ->badge()
                            ->color('info')
                            ->formatStateUsing(fn ($state) => $state
                                ? __($state
                                        |> __(...)
                                        |> (fn ($x) => str_replace('_', ' ', $x))
                                        |> ucfirst(...)) : ''),
                        TextEntry::make('extension')->label(__('Extension'))->badge()->color('gray'),
                        TextEntry::make('size')
                            ->label(__('Size'))
                            ->formatStateUsing(fn ($state) => number_format($state / (1024 * 1024), 2).' MB'),
                        TextEntry::make('created_at')
                            ->label(__('Date'))
                            ->dateTime(format: 'M, d Y - H:i A')
                            ->columnSpan(['default' => 2, 'md' => 2])
                            ->icon('heroicon-o-calendar'),
                    ]),
            ]);
    }

    // ── Actions ───────────────────────────────────────────────────────────────

    private static function addRequestAction(): Action
    {
        return CreateRequestAction::make();

    }

    private static function approveRequestAction(): Action
    {
        return ApproveRequestAction::make();
    }

    private static function rejectRequestAction(): Action
    {
        return RejectRequestAction::make();
    }

    private static function addNoteAction(): Action
    {
        return Action::make('addNote')
            ->label(__('Add Note'))
            ->icon('heroicon-o-plus')
            ->visible(fn ($record) => auth()->user()->can('CreateNote:Matter'))
            ->modalHeading(__('Add New Note'))
            ->schema([
                Textarea::make('text')->label(__('Content'))->required()->rows(3),
            ])
            ->action(function (array $data, $record, $component) {
                $record->notes()->create([
                    'text' => $data['text'],
                    'user_id' => auth()->id(),
                    'datetime' => now(),
                ]);

                $record->refresh();
                $record->unsetRelation('notes');
                static::refreshComponent($component);
            })
            ->successNotificationTitle(__('Note added successfully.'));
    }

    private static function editNoteAction(): Action
    {
        return Action::make('editNote')
            ->label(__('Edit'))
            ->iconButton()
            ->icon('heroicon-o-pencil')
            ->visible(fn ($record) => auth()->user()->can('UpdateNote:Matter'))
            ->modalHeading(__('Edit Note'))
            ->schema([
                Textarea::make('text')->label(__('Content'))->required()->rows(3),
            ])
            ->fillForm(fn ($record) => ['text' => $record->text])
            ->action(function (array $data, $record, $component) {
                $record->update(['text' => $data['text']]);
                $record->refresh();
                static::refreshComponent($component);
            });
    }

    private static function deleteNoteAction(): Action
    {
        return Action::make('deleteNote')
            ->label(__('Delete'))
            ->iconButton()
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn ($record) => auth()->user()->can('DeleteNote:Matter'))
            ->requiresConfirmation()
            ->action(function ($record, $component) {
                $record->delete();
                static::refreshComponent($component);
            });
    }

    private static function collectFeeAction(): Action
    {
        return CollectFeeAction::make()->after(function ($component) {
            static::refreshRecord($component);
        });

    }

    /** Files for the fee or the payment the button is on (its own categories), by whoever deals with fees. */
    private static function attachFilesAction(string $name, Closure $visible): Action
    {
        return AttachFilesAction::make($name)
            ->iconButton()
            ->tooltip(__('Attach files'))
            ->visible($visible)
            ->after(fn ($component) => static::refreshRecord($component));
    }

    private static function editFeeAction(): Action
    {
        return Action::make('editFee')
            ->label(__('Edit'))
            ->iconButton()
            ->icon('heroicon-o-pencil')
            ->visible(fn ($record) => auth()->user()->can('UpdateFee:Matter'))
            ->modalHeading(__('Edit Fee'))
            // Its incentive already paid: a corrected amount settles the difference in the next calculation.
            ->modalDescription(fn (Fee $record): ?string => IncentiveReversals::isPaid($record)
                ? __('This fee\'s incentive has already been paid. Changing its amount takes the difference\'s part back from its assistants in the next incentive calculation, or pays it when it goes up.')
                : null)
            ->schema([
                TextInput::make('amount')->label(__('Fee Amount'))
                    ->numeric()->required()->prefix(Currency::symbol())->live(debounce: 400),
                FeeVatFields::exemptToggle(),
                FeeVatFields::toggle(),
                FeeVatFields::preview(),
                // Both optional; a fee left without a date is dated today (Fee).
                DatePicker::make('date')->label(__('Date')),
                Textarea::make('description')->label(__('Description'))->rows(2),
            ])
            ->fillForm(fn ($record) => [
                ...FeeVatFields::fill($record),
                'date' => $record->date,
                'description' => $record->description,
            ])
            ->action(function (array $data, $record, $component) {
                $record->update([
                    ...FeeVatFields::attributes($data, $record),
                    'date' => $data['date'] ?? null,
                    'description' => $data['description'] ?? null,
                ]);
                $record->refresh();
                static::refreshRecord($component);
            });
    }

    /** A credit note on the fee: it reduces the fee by its amount, its VAT split as the fee's is. */
    private static function creditNoteAction(): Action
    {
        return Action::make('creditNote')
            ->label(__('Credit note'))
            ->iconButton()
            ->icon('heroicon-o-receipt-percent')
            ->color('warning')
            ->tooltip(__('Credit note'))
            // On a fee of the office's: not a deduction, a VAT row of before, nor the matter's expenses.
            ->visible(fn (Fee $record): bool => auth()->user()->can('UpdateFee:Matter') && ! $record->type?->isNegative() && ! FeeType::isVat($record->type) && ! $record->type?->isPassThrough())
            ->modalHeading(__('Credit note'))
            ->modalDescription(fn (Fee $record): string => __('It takes its amount off this fee (:total now) — its VAT too.', ['total' => Currency::text($record->total)])
                .(IncentiveReversals::isPaid($record) ? ' '.__('This fee\'s incentive has already been paid: its assistants\' part of the credit note is taken back in the next incentive calculation.') : ''))
            ->schema(fn (Fee $record): array => [
                TextInput::make('amount')->label(__('Amount'))->numeric()->minValue(0.01)->required()->prefix(Currency::symbol()),
                Toggle::make('is_vat_included')->label(__('Including VAT'))->default(true)->inline(false)
                    ->visible(FeeCreditNotes::withVat($record)),
                TextInput::make('number')->label(__('Credit note number'))->maxLength(255),
                DatePicker::make('date')->label(__('Date'))->default(now())->required(),
                Textarea::make('reason')->label(__('Reason'))->rows(2),
                ...AttachmentFields::given(new FeeCreditNote),
            ])
            ->action(function (array $data, Fee $record, $component) {
                $note = app(FeeCreditNotes::class)->add($record, $data);
                AttachmentFields::saveGiven($note, $data);
                static::refreshRecord($component);
            });
    }

    private static function deleteCreditNoteAction(): Action
    {
        return Action::make('deleteCreditNote')
            ->label(__('Delete'))
            ->iconButton()
            ->icon('heroicon-o-trash')
            ->color('danger')
            // Not once its tax credit note was issued in Accounting.
            ->visible(fn (FeeCreditNote $record): bool => auth()->user()->can('UpdateFee:Matter') && FeeCreditNotes::canRemove($record))
            ->requiresConfirmation()
            ->modalDescription(__('The fee is given back what the credit note took off it.'))
            ->action(function (FeeCreditNote $record, $component) {
                app(FeeCreditNotes::class)->remove($record);
                static::refreshRecord($component);
            });
    }

    private static function deleteFeeAction(): Action
    {
        return Action::make('deleteFee')
            ->label(__('Delete'))
            ->iconButton()
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn ($record) => auth()->user()->can('DeleteFee:Matter'))
            ->requiresConfirmation()
            // Its incentive already paid: said before it goes (IncentiveReversals).
            ->modalDescription(fn ($record): string => IncentiveReversals::deleteWarning($record))
            ->action(function ($record, $component) {
                $record->delete();
                static::refreshRecord($component);
            });
    }

    /**
     * The matter on screen — for a payment's or attachment's buttons, asked
     * for every row: each row loaded its matter again otherwise.
     */
    private static function pageMatter(mixed $record, mixed $livewire): ?Matter
    {
        $matter = method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;

        return $matter instanceof Matter && (int) $matter->getKey() === (int) $record?->matter_id ? $matter : $record?->matter;
    }

    private static function editAllocationAction(): Action
    {
        return Action::make('editAllocation')
            ->label(__('Edit'))
            ->iconButton()
            ->icon('heroicon-o-pencil')
            ->visible(fn ($record, $livewire) => auth()->user()->can('updateAllocation', static::pageMatter($record, $livewire)))
            ->modalHeading(__('Edit Payment'))
            ->schema([
                TextInput::make('amount')->label(__('Amount'))
                    ->numeric()->required()->prefix(Currency::symbol()),
                DatePicker::make('date')->label(__('Payment Date'))->required(),
                Textarea::make('description')->label(__('Notes / Reference'))->rows(2),
            ])
            ->fillForm(fn ($record) => [
                'amount' => $record->amount,
                'date' => $record->date,
                'description' => $record->description,
            ])
            ->action(function (array $data, $record, $component) {
                $record->update([
                    'amount' => $data['amount'],
                    'date' => $data['date'],
                    'description' => $data['description'],
                ]);
                // Moved before the fee's date: the fee now dated from it — said so.
                $record->tellIfFeeDateMoved();
                $record->refresh();
                static::refreshRecord($component);
            });
    }

    private static function deleteAllocationAction(): Action
    {
        return Action::make('deleteAllocation')
            ->label(__('Delete'))
            ->iconButton()
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn ($record, $livewire) => auth()->user()->can('deleteAllocation', static::pageMatter($record, $livewire)))
            ->requiresConfirmation()
            ->action(function ($record, $component) {
                $record->delete();
                static::refreshRecord($component);
            });
    }

    private static function addAttachmentsAction(): Action
    {
        // The matter's own categories; it may be asked of whoever may add attachments to a matter.
        return AttachFilesAction::make('addAttachments')
            ->label(__('Add Attachments'))
            ->icon('heroicon-o-plus')
            ->visible(fn ($record) => auth()->user()->can('createAttachment', $record))
            ->modalHeading(__('Add New Attachments'))
            ->after(function ($record, $component) {
                $record->refresh();
                $record->unsetRelation('attachments');
                static::refreshComponent($component);
            });
    }

    private static function downloadAttachmentAction(): Action
    {
        return Action::make('download')
            ->icon('heroicon-o-arrow-down-tray')
            ->iconButton()
            ->tooltip(__('Download'))
            ->url(fn ($record) => route('attachment.download', $record))
            ->openUrlInNewTab(false);
    }

    private static function deleteAttachmentAction(): Action
    {
        return Action::make('deleteAttachment')
            ->label(__('Delete'))
            ->iconButton()
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn ($record, $livewire) => auth()->user()->can('deleteAttachment', static::pageMatter($record, $livewire)))
            ->requiresConfirmation()
            ->action(function ($record, $component) {
                $record->delete();
                $component->getLivewire()->getRecord()->refresh();
                $component->getLivewire()->getRecord()->unsetRelation('attachments');
                static::refreshComponent($component);
            });
    }
}
