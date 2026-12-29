<?php

namespace App\Filament\Mms\Resources\Matters\RelationManagers;

use App\Filament\Concerns\GuardsSentDeletion;
use App\Filament\Concerns\HasRelationManagerPermission;
use App\Filament\Concerns\RefreshesMatterPage;
use App\Filament\Forms\Components\RichText;
use App\Filament\Mms\Resources\Matters\Pages\RecordMinutes;
use App\Filament\Mms\Resources\Matters\Schemas\MinutesRecordForm;
use App\Filament\Support\EmailSendFields;
use App\Filament\Support\EntryTable;
use App\Filament\Support\OwnWindow;
use App\Filament\Support\RegenerateFromTemplate;
use App\Models\Attachment;
use App\Models\CalendarEvent;
use App\Models\EmailTemplate;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\MinutesDelivery;
use App\Models\WhatsAppTemplate;
use App\Services\MMS\Letters\MinutesSender;
use App\Services\MMS\Letters\MinutesService;
use App\Services\MMS\Letters\SharedAttachments;
use App\Services\WhatsAppCloud;
use App\Support\Dates;
use App\Support\EmailGrouping;
use App\Support\Honorific;
use App\Support\RequestMemo;
use App\Support\ScreenPermissions;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * A matter's meeting minutes (محاضر): prepared with the questions to ask —
 * on the matter's calendar meeting, its date, time and Teams link — then
 * filled in at the meeting: who attended (their ID numbers and phones),
 * the answers, the template's own fields (deadlines…). Numbered per
 * matter, previewed and downloaded like letters; finalised, its PDF is
 * filed with the matter's attachments.
 */
class MinutesRelationManager extends RelationManager
{
    use GuardsSentDeletion;
    use HasRelationManagerPermission;
    use RefreshesMatterPage;

    protected static string $relationship = 'minutes';

    public static function viewPermission(): string
    {
        return ScreenPermissions::MATTER_MINUTES;
    }

    public static function getModelLabel(): string
    {
        return __('Minutes');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Meeting minutes');
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Meeting minutes');
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('number')
            // Each one's meeting with the rows: its Join button reads the link.
            ->modifyQueryUsing(fn ($query) => $query->with(['event', 'attachment']))
            ->defaultSort('number', 'desc')
            ->columns([
                TextColumn::make('number')->label(__('No.'))->formatStateUsing(fn ($state) => '('.$state.')')->weight('bold')->sortable(),
                TextColumn::make('meeting_at')->label(__('Meeting'))->dateTime()->sortable(),
                TextColumn::make('template.name')->toggledHiddenOnPhone()->label(__('Template'))->wrap(),
                TextColumn::make('answered')->toggledHiddenOnPhone()
                    ->label(__('Answered'))
                    ->state(fn (MatterMinutes $record) => $record->progress()['answered'].' / '.$record->progress()['total']),
                TextColumn::make('present')->toggledHiddenOnPhone()
                    ->label(__('Attended'))
                    ->state(fn (MatterMinutes $record) => collect($record->attendees ?? [])->where('present', true)->count()),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === MatterMinutes::FINAL ? __('Final') : __('Draft'))
                    ->color(fn (string $state) => $state === MatterMinutes::FINAL ? 'success' : 'warning'),
                TextColumn::make('signed')->toggledHiddenOnPhone()
                    ->label(__('Signed'))
                    ->state(fn (MatterMinutes $record) => self::signedCount($record))
                    ->placeholder('—'),
            ])
            ->headerActions([$this->newAction()])
            ->recordActions([
                ActionGroup::make([
                    // Into the meeting, from its minutes: the meeting's own link (Teams), when it has one.
                    Action::make('join')
                        ->label(__('Join the meeting'))
                        ->icon('heroicon-o-video-camera')
                        ->color('success')
                        ->visible(fn (MatterMinutes $record): bool => $record->joinUrl() !== null)
                        ->url(fn (MatterMinutes $record): ?string => $record->joinUrl(), shouldOpenInNewTab: true),
                    $this->recordAction(),
                    Action::make('live')
                        ->label(__('Live view'))
                        ->icon('heroicon-o-presentation-chart-bar')
                        ->color('gray')
                        ->visible(fn (MatterMinutes $record): bool => ! $record->isFinal())
                        ->url(fn (MatterMinutes $record) => route('minutes.live', $record), shouldOpenInNewTab: true)
                        // In a window of its own, to be put on the screen the attendees watch.
                        ->extraAttributes(fn (MatterMinutes $record): array => ['onclick' => OwnWindow::onclick('minutes-live-'.$record->getKey())]),
                    $this->previewAction(),
                    $this->sendAction(),
                    Action::make('print')
                        ->label(__('Print'))
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->url(fn (MatterMinutes $record) => route('minutes.print', $record), shouldOpenInNewTab: true),
                    Action::make('pdf')
                        ->label('PDF')
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(fn (MatterMinutes $record) => route('minutes.pdf', $record), shouldOpenInNewTab: true),
                    // Its PDF where finalising put it, in the matter's minutes folder in OneDrive.
                    Action::make('onedrive')
                        ->label(__('Open in OneDrive'))
                        ->icon('heroicon-o-cloud')
                        ->color('gray')
                        ->visible(fn (MatterMinutes $record): bool => $record->isFinal() && filled($record->attachment?->onedrive_url))
                        ->url(fn (MatterMinutes $record): ?string => $record->attachment?->onedrive_url, shouldOpenInNewTab: true),
                    ActionGroup::make([
                        Action::make('word')
                            ->label('Word')
                            ->icon('heroicon-o-document-text')
                            ->url(fn (MatterMinutes $record) => route('minutes.docx', $record)),
                        $this->signaturesAction(),
                        $this->finaliseAction(),
                        $this->reopenAction(),
                        // A super admin's: the template's current wording, the minutes' data kept.
                        RegenerateFromTemplate::action(),
                        RegenerateFromTemplate::undoAction(),
                        $this->deleteAction(),
                    ])->dropdown(false),
                ]),
            ]);
    }

    /**
     * The letterhead new minutes start with: the template's own, else the
     * default one.
     */
    private static function letterheadFor(mixed $templateId): ?int
    {
        $own = filled($templateId) ? LetterTemplate::query()->whereKey($templateId)->value('letterhead_id') : null;

        return $own ? (int) $own : Letterhead::default()?->getKey();
    }

    private function canChange(): bool
    {
        return auth()->user()?->can('update', $this->getOwnerRecord()) ?? false;
    }

    /**
     * The meeting new minutes are for, picked for the user (who can change
     * it): among the matter's meetings with no minutes yet, one on today's
     * date if there is — the nearest to the time now — otherwise the
     * closest in day and time, before or after.
     */
    public static function closestMeeting(Matter $matter): ?CalendarEvent
    {
        $now = now();

        $events = CalendarEvent::query()
            ->where(fn ($query) => $query->where('matter_id', $matter->getKey())
                ->orWhereHas('matters', fn ($q) => $q->whereKey($matter->getKey())))
            ->whereNotIn('id', MatterMinutes::query()->whereNotNull('calendar_event_id')->select('calendar_event_id'))
            ->whereNotNull('start_datetime')
            ->get();

        $distance = fn (CalendarEvent $event): int => abs($event->start_datetime->getTimestamp() - $now->getTimestamp());
        $today = $events->filter(fn (CalendarEvent $event) => $event->start_datetime->isSameDay($now));

        return ($today->isNotEmpty() ? $today : $events)->sortBy($distance)->first();
    }

    /**
     * New minutes: the template, the meeting (from the matter's calendar,
     * or a date and time), and the questions to ask.
     */
    private function newAction(): Action
    {
        $matter = $this->getOwnerRecord();

        return Action::make('newMinutes')
            ->label(__('New minutes'))
            ->icon('heroicon-o-clipboard-document-list')
            ->modalWidth('6xl')
            ->visible(fn (): bool => $this->canChange())
            ->fillForm(function () use ($matter): array {
                // The meeting of today closest to this time, else the closest one in day and time.
                $event = self::closestMeeting($matter);

                // The default minutes template for its type and court, and its letterhead (else the default one).
                $templateId = LetterTemplate::query()->minutesFor($matter)
                    ->orderByDesc('is_default')->oldest('id')->value('id');

                return [
                    'letter_template_id' => $templateId,
                    'letterhead_id' => self::letterheadFor($templateId),
                    'calendar_event_id' => $event?->getKey(),
                    'meeting_at' => $event?->start_datetime?->format('Y-m-d H:i:s'),
                    'meeting_link' => $event?->online_meeting_url,
                    'questions' => [],
                ];
            })
            ->schema([
                Section::make()
                    ->columns(2)
                    ->schema([
                        Select::make('letter_template_id')
                            ->label(__('Template'))
                            // Only those for the matter's type and court (and those for every one).
                            ->options(fn () => LetterTemplate::query()->minutesFor($matter)->orderBy('name')->pluck('name', 'id'))
                            ->required()
                            ->live()
                            // Another template: its letterhead.
                            ->afterStateUpdated(fn ($state, Set $set) => $set('letterhead_id', self::letterheadFor($state)))
                            ->columnSpanFull(),
                        // Picked from the matter's calendar: its date, time and link filled in.
                        MinutesRecordForm::meetingSelect($matter),
                        DateTimePicker::make('meeting_at')
                            ->label(__('Meeting date and time'))
                            ->seconds(false)
                            ->required(),
                        TextInput::make('meeting_link')
                            ->label(__('Meeting link'))
                            ->url(),
                        Select::make('letterhead_id')
                            ->label(__('Letterhead'))
                            ->options(fn () => Letterhead::query()->orderBy('name')->pluck('name', 'id'))
                            ->placeholder(__('The template\'s letterhead')),
                    ]),
                Section::make(__('Questions to ask'))
                    ->description(__('Prepared now; at the meeting each gets its answer, and more can be added.'))
                    ->schema([
                        Repeater::make('questions')
                            ->hiddenLabel()
                            ->schema([Textarea::make('text')->hiddenLabel()->rows(2)->required()])
                            ->addActionLabel(__('Add question'))
                            ->reorderable(),
                    ]),
            ])
            ->action(function (array $data) use ($matter): void {
                $event = MinutesRecordForm::meetingOf($matter, $data['calendar_event_id'] ?? null);

                $minutes = $matter->minutes()->create([
                    'letter_template_id' => $data['letter_template_id'],
                    'letterhead_id' => $data['letterhead_id'] ?? null,
                    'calendar_event_id' => $event?->getKey(),
                    'number' => MatterMinutes::nextNumber($matter),
                    'meeting_at' => Carbon::parse($data['meeting_at']),
                    'meeting_link' => ($data['meeting_link'] ?? null) ?: $event?->online_meeting_url,
                    'items' => collect($data['questions'] ?? [])->pluck('text')->filter(fn ($text) => filled($text))
                        ->map(fn ($text) => ['type' => 'question', 'text' => trim((string) $text), 'answer' => null])->values()->all(),
                    'status' => MatterMinutes::DRAFT,
                    'created_by' => auth()->id(),
                ]);

                Notification::make()->success()->title(__('Minutes (:number) prepared', ['number' => $minutes->number]))->send();
            });
    }

    /**
     * At the meeting: who attended, the answers, the template's own items —
     * on a page of its own, in steps (RecordMinutes).
     */
    private function recordAction(): Action
    {
        return Action::make('recordMeeting')
            ->label(__('Record the meeting'))
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (MatterMinutes $record): bool => ! $record->isFinal() && $this->canChange())
            ->url(fn (MatterMinutes $record): string => RecordMinutes::getUrl(['record' => $this->getOwnerRecord(), 'minutes' => $record]));
    }

    private function previewAction(): Action
    {
        return Action::make('preview')
            ->label(__('Preview'))
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->modalHeading(fn (MatterMinutes $record) => __('Minutes (:number)', ['number' => $record->number]))
            ->modalWidth('7xl')
            ->modalContent(fn (MatterMinutes $record) => view('filament.mms.letters.preview', [
                'url' => route('minutes.pdf', $record).'?v='.$record->updated_at?->timestamp,
                'title' => MinutesService::fileName($record),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }

    private function finaliseAction(): Action
    {
        return Action::make('finalise')
            ->label(__('Finalise'))
            ->icon('heroicon-o-lock-closed')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(__('Its wording is kept as it is now and its PDF filed with the matter\'s attachments. It can be reopened to correct it.'))
            ->visible(fn (MatterMinutes $record): bool => ! $record->isFinal() && $this->canChange())
            ->fillForm(fn (): array => ['ended_at' => now()->format('Y-m-d H:i:s')])
            ->schema([
                DateTimePicker::make('ended_at')
                    ->label(__('Meeting ended at'))
                    ->helperText(__('Fills {{minutes.end_time}} and {{minutes.end_date}}.'))
                    ->seconds(false)
                    ->required(),
            ])
            ->action(function (MatterMinutes $record, array $data): void {
                app(MinutesService::class)->finalise($record, auth()->id(), Carbon::parse($data['ended_at']));

                Notification::make()->success()->title(__('Minutes (:number) finalised and filed with the attachments', ['number' => $record->number]))->send();
            });
    }

    /**
     * "2 / 3": of the attendees sent the minutes, how many sent them back
     * signed. Nothing when none was sent.
     */
    private static function signedCount(MatterMinutes $record): ?string
    {
        $sent = $record->deliveries->where('status', '!=', MinutesDelivery::FAILED);

        return $sent->isEmpty() ? null
            : $sent->where('status', MinutesDelivery::SIGNED)->pluck('name')->unique()->count().' / '.$sent->pluck('name')->unique()->count();
    }

    /**
     * Whom the minutes go to (MinutesSender::recipients(): the matter's parties worked out again, each one's contact
     * looked up), once a request: the send screen asks three times as it opens, and again on every change in it.
     */
    private static function recipients(MatterMinutes $minutes): array
    {
        return RequestMemo::remember('minutes-send.recipients.'.$minutes->getKey(), fn (): array => MinutesSender::recipients($minutes));
    }

    /**
     * The recipients' addresses and parties.
     *
     * @param  list<array<string, mixed>>  $recipients
     * @return array{0: list<string>, 1: list<int>}
     */
    private static function reached(array $recipients): array
    {
        return [
            collect($recipients)->flatMap(fn (array $r): array => [...(array) ($r['emails'] ?? []), $r['email'] ?? null])->filter()->values()->all(),
            collect($recipients)->pluck('party_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /**
     * Finalised minutes to the attendees, to sign and send back: by email
     * and/or WhatsApp, each as ticked.
     */
    private function sendAction(): Action
    {
        return Action::make('sendForSignature')
            ->label(__('Send to attendees'))
            ->icon('heroicon-o-paper-airplane')
            ->color('success')
            ->modalWidth('7xl')
            ->modalSubmitActionLabel(__('Send'))
            ->visible(fn (MatterMinutes $record): bool => $record->isFinal() && $this->canChange())
            ->fillForm(function (MatterMinutes $record): array {
                $arabic = MinutesService::composer($record)->isArabic();
                $template = EmailTemplate::default(EmailTemplate::MINUTES_SIGNATURE, $arabic ? 'ar' : 'en');

                $recipients = self::recipients($record);

                return [
                    'recipients' => $recipients,
                    // On the email to each, whom they brought into the matter.
                    'contacts_cc' => EmailSendFields::startingContactsCc($record->matter, ...self::reached($recipients)),
                    'sender' => EmailSendFields::defaultSender(),
                    // …and the email template's own.
                    'cc' => EmailSendFields::startingCc($record->matter, $template?->getKey()),
                    'grouping' => EmailGrouping::SEPARATE,
                    'email_template_id' => $template?->getKey(),
                    'subject' => $template?->subject ?? MinutesSender::defaultSubject($arabic),
                    'body' => $template?->body ?? MinutesSender::defaultBody($arabic),
                    'whatsapp_template_id' => WhatsAppTemplate::default(WhatsAppTemplate::MINUTES_SIGNATURE)?->getKey(),
                ];
            })
            ->schema(fn (MatterMinutes $record): array => [
                Repeater::make('recipients')
                    ->label(__('Attendees'))
                    ->addActionLabel(__('Add recipient'))
                    ->columns(16)
                    ->schema([
                        TextInput::make('name')->label(__('Name'))->required()->columnSpan(3),
                        // Beside their name on the email's To and in its greeting ({{recipient.salutation}}).
                        TextInput::make('capacity')->label(__('Capacity'))->columnSpan(3),
                        TagsInput::make('emails')->label(__('Emails'))->nestedRecursiveRules(['email'])->columnSpan(4),
                        TextInput::make('phone')->label('WhatsApp')->tel()->columnSpan(2),
                        Toggle::make('by_email')->label(__('By email'))->inline(false)->columnSpan(2),
                        Toggle::make('by_whatsapp')->label(__('By WhatsApp'))->inline(false)->columnSpan(2),
                        Hidden::make('party_id'),
                        // The main party it goes with (sent by party).
                        Hidden::make('group'),
                    ]),
                Section::make(__('Email'))
                    ->collapsible()
                    ->schema([
                        EmailSendFields::sender(),
                        EmailSendFields::grouping(),
                        EmailSendFields::ccEntity(),
                        EmailSendFields::cc(),
                        EmailSendFields::contactsCc($record->matter, ...self::reached(self::recipients($record))),
                        // The matter's other contacts, to send the minutes to as well.
                        EmailSendFields::alsoTo($record->matter, self::reached(self::recipients($record))[0]),
                        // From Templates → Email templates ("Minutes for
                        // signature"); another one chosen starts the email again.
                        Select::make('email_template_id')
                            ->label(__('Email template'))
                            ->options(fn () => EmailTemplate::options(EmailTemplate::MINUTES_SIGNATURE))
                            ->placeholder(__('The standard email'))
                            ->live()
                            ->afterStateUpdated(function (?string $state, $old, Get $get, Set $set) use ($record): void {
                                $template = filled($state) ? EmailTemplate::find($state) : null;
                                // Its own CC in place of the one before's.
                                $set('cc', EmailTemplate::swapCc((array) ($get('cc') ?? []), $old, $state));
                                $arabic = MinutesService::composer($record)->isArabic();
                                $set('subject', $template?->subject ?? MinutesSender::defaultSubject($arabic));
                                $set('body', $template?->body ?? MinutesSender::defaultBody($arabic));
                            }),
                        TextInput::make('subject')->label(__('Subject'))->required()->maxLength(255)->live(onBlur: true),
                        RichText::make('body')
                            ->label(__('Email'))
                            ->helperText(__(':placeholder greets each by name; the minutes PDF is attached.', ['placeholder' => '{{recipient.name}}']))
                            ->email()
                            ->placeholders(['recipient.name' => __('Recipient name (separate emails)'), ...Honorific::catalog(), 'recipient.role' => __('Recipient capacity (separate emails)'), ...SharedAttachments::catalog()])
                            ->contentDirection(MinutesService::composer($record)->isArabic() ? 'rtl' : 'ltr')
                            ->live(onBlur: true),
                        // Files of this send's own, beside the minutes; shared by link at once past what an email takes.
                        EmailSendFields::attachments('minutes-attachments', __('Sent by email with the minutes, for this send only.'), EmailSendFields::shareWhenOver($record->matter, $record, MinutesService::fileName($record), fn (): array => [])),
                        EmailSendFields::oneDriveFiles($record->matter, EmailSendFields::shareWhenOver($record->matter, $record, MinutesService::fileName($record), fn (): array => [])),
                        // The files shared by link now, to copy the link into the email by hand.
                        ...EmailSendFields::sharedLink($record->matter, $record, MinutesService::fileName($record), fn (): array => []),
                    ]),
                // The first email as it will go, its placeholders filled for whom it goes to.
                Section::make(__('Preview'))
                    ->collapsible()
                    ->schema(function (Get $get) use ($record): array {
                        $preview = MinutesSender::preview($record, [...array_values((array) ($get('recipients') ?? [])), ...EmailSendFields::alsoToLines($record->matter, (array) ($get('also_to') ?? []))], (string) ($get('grouping') ?: EmailGrouping::SEPARATE), $get('subject'), is_string($get('body')) ? $get('body') : null, $get('sender'));
                        $to = $preview['to'] !== '' && $preview['others'] > 0
                            ? $preview['to'].' — '.__('and a separate email to each of the other :count', ['count' => $preview['others']])
                            : $preview['to'];

                        return EmailSendFields::previewEntries($to, implode(', ', (array) ($get('cc') ?? [])), $preview, [MinutesService::fileName($record).'.pdf'], EmailSendFields::sharedNote($record->matter, ['attachments' => $get('attachments'), 'onedrive_files' => $get('onedrive_files')], $record->shared_files));
                    }),
                Section::make('WhatsApp')
                    ->collapsible()
                    ->description(WhatsAppCloud::configured() ? null : __('WhatsApp is not set up (WHATSAPP_PHONE_ID and WHATSAPP_TOKEN in .env).'))
                    ->schema([
                        Select::make('whatsapp_template_id')
                            ->label(__('WhatsApp template'))
                            ->options(fn () => WhatsAppTemplate::query()->where('is_active', true)->where('purpose', WhatsAppTemplate::MINUTES_SIGNATURE)->pluck('name', 'id'))
                            ->live(),
                        Placeholder::make('whatsapp_preview')
                            ->label(__('Preview'))
                            ->content(function (Get $get) use ($record) {
                                $template = WhatsAppTemplate::find($get('whatsapp_template_id'));
                                $first = collect($get('recipients') ?? [])->first();

                                return $template
                                    ? new HtmlString('<div dir="auto" style="white-space: pre-line;">'.e($template->preview($template->parameterValues([
                                        ...MinutesService::composer($record)->values(),
                                        ...Honorific::values((string) ($first['name'] ?? ''), MinutesService::composer($record)->isArabic()),
                                    ]))).'</div>')
                                    : '—';
                            }),
                    ]),
            ])
            ->action(function (MatterMinutes $record, array $data): void {
                $result = app(MinutesSender::class)->send(
                    $record,
                    [...array_values((array) ($data['recipients'] ?? [])), ...EmailSendFields::alsoToLines($record->matter, (array) ($data['also_to'] ?? []))],
                    $data['sender'] ?? null,
                    $data['subject'] ?? null,
                    $data['body'] ?? null,
                    filled($data['whatsapp_template_id'] ?? null) ? WhatsAppTemplate::find($data['whatsapp_template_id']) : null,
                    auth()->id(),
                    EmailSendFields::uploaded($data, $record->matter),
                    array_values((array) ($data['cc'] ?? [])),
                    $data['grouping'] ?? EmailGrouping::SEPARATE,
                    array_values((array) ($data['contacts_cc'] ?? [])),
                );

                EmailSendFields::forget($data);

                $notification = Notification::make()
                    ->title(__('Sent: :sent, failed: :failed', ['sent' => $result['sent'], 'failed' => $result['failed']]))
                    ->body($result['errors'] ? implode("\n", $result['errors']) : null);

                match (true) {
                    $result['sent'] === 0 => $notification->danger(),
                    $result['failed'] > 0 => $notification->warning(),
                    default => $notification->success(),
                };

                $notification->send();
            });
    }

    /**
     * Who the minutes went to, how, and who sent them back signed — with
     * the signed copies and their OneDrive place.
     */
    private function signaturesAction(): Action
    {
        return Action::make('signatures')
            ->label(__('Signatures'))
            ->icon('heroicon-o-check-badge')
            ->visible(fn (MatterMinutes $record): bool => $record->deliveries->isNotEmpty())
            ->modalHeading(fn (MatterMinutes $record) => __('Minutes (:number)', ['number' => $record->number]).' — '.__('Signatures'))
            ->modalWidth('6xl')
            ->schema(fn (MatterMinutes $record): array => [
                self::signaturesTable(
                    $record->deliveries()->latest('id')->get(),
                    Attachment::query()->whereIn('id', $record->deliveries->flatMap(fn ($d) => $d->signed_attachments ?? []))->get()->keyBy('id'),
                ),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }

    /**
     * Minutes sent for signature: to whom, how, and what came back signed.
     *
     * @param  Collection<int, MinutesDelivery>  $deliveries
     * @param  Collection<int, Attachment>  $attachments  the signed copies, by id
     */
    private static function signaturesTable(Collection $deliveries, Collection $attachments): RepeatableEntry
    {
        $note = fn (string|Closure $text): Text => Text::make($text)->color('gray')->size(TextSize::ExtraSmall);

        return EntryTable::make('deliveries', [
            TextEntry::make('name')->label(__('Name')),
            TextEntry::make('channel')
                ->label(__('Sent by'))
                ->formatStateUsing(fn (string $state): string => $state === MinutesDelivery::WHATSAPP ? 'WhatsApp' : __('Email'))
                ->belowContent(fn (MinutesDelivery $record): Text => $note($record->address)->extraAttributes(['dir' => 'ltr'])),
            TextEntry::make('sent_at')
                ->label(__('Sent'))
                ->dateTime()
                ->placeholder('—'),
            TextEntry::make('status')
                ->label(__('Status'))
                ->badge()
                ->formatStateUsing(fn (string $state, MinutesDelivery $record): string => match ($state) {
                    MinutesDelivery::SIGNED => trim(__('Signed').' '.$record->signed_at?->format(Dates::dateTimeFormat())),
                    MinutesDelivery::FAILED => __('Failed'),
                    default => __('Awaiting signature'),
                })
                ->color(fn (string $state): string => match ($state) {
                    MinutesDelivery::SIGNED => 'success',
                    MinutesDelivery::FAILED => 'danger',
                    default => 'warning',
                })
                ->belowContent(fn (MinutesDelivery $record): ?Text => $record->status === MinutesDelivery::FAILED ? $note((string) $record->error) : null),
            // The signed copies kept, then where else it stands.
            __('Signed copy') => Group::make([
                TextEntry::make('signed_copies')
                    ->hiddenLabel()
                    ->state(fn (MinutesDelivery $record): array => collect($record->signed_attachments ?? [])
                        ->map(fn ($id) => $attachments->get($id))
                        ->filter()
                        ->map(fn (Attachment $attachment): array => ['name' => $attachment->name, 'url' => $attachment->url()])
                        ->values()
                        ->all())
                    ->formatStateUsing(fn (array $state): string => (string) $state['name'])
                    ->url(fn (array $state): string => $state['url'], shouldOpenInNewTab: true)
                    ->color('primary')
                    ->listWithLineBreaks()
                    ->visible(fn ($state): bool => filled($state)),
                TextEntry::make('onedrive_url')
                    ->hiddenLabel()
                    ->formatStateUsing(fn (): string => __('In OneDrive'))
                    ->url(fn (string $state): string => $state, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->visible(fn ($state): bool => filled($state)),
                $note(fn (MinutesDelivery $record): string => __('Not in OneDrive:').' '.$record->onedrive_error)
                    ->visible(fn (MinutesDelivery $record): bool => blank($record->onedrive_url) && filled($record->onedrive_error)),
                // What they wrote back instead of (or with) the file.
                RepeatableEntry::make('replies')
                    ->hiddenLabel()
                    ->schema([
                        TextEntry::make('text')
                            ->hiddenLabel()
                            ->aboveContent(fn (TextEntry $component): Text => $note(__('Their reply').' · '.Carbon::parse(EntryTable::row($component)['at'] ?? null)->timezone(config('app.timezone'))->format(Dates::dateTimeFormat())))
                            ->extraAttributes(['dir' => 'auto', 'class' => 'whitespace-pre-line']),
                    ])
                    ->visible(fn ($state): bool => filled($state)),
                $note(fn (MinutesDelivery $record): string => __('Answered with how to send the signed copy').' · '.$record->text_reply_sent_at?->format(Dates::dateTimeFormat()))
                    ->visible(fn (MinutesDelivery $record): bool => filled($record->text_reply_sent_at)),
                $note(__('A copy signed by email is added by hand, under the matter\'s attachments.'))
                    ->visible(fn (MinutesDelivery $record): bool => $record->channel === MinutesDelivery::EMAIL && $record->status !== MinutesDelivery::SIGNED),
            ])->dense(),
        ])->state($deliveries);
    }

    private function reopenAction(): Action
    {
        return Action::make('reopen')
            ->label(__('Reopen'))
            ->icon('heroicon-o-lock-open')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (MatterMinutes $record): bool => $record->isFinal() && $this->canChange())
            ->action(fn (MatterMinutes $record) => $record->update(['status' => MatterMinutes::DRAFT]));
    }

    private function deleteAction(): Action
    {
        return self::guardSentDeletion(Action::make('deleteMinutes'))
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('The PDF already filed with the attachments stays there.'))
            ->visible(fn (): bool => $this->canChange())
            ->action(function (MatterMinutes $record, Action $action): void {
                // Never, however it's asked for: sent, a super admin's to delete.
                if (! self::mayDeleteSent($record)) {
                    $action->halt();
                }

                $record->delete();
            });
    }
}
