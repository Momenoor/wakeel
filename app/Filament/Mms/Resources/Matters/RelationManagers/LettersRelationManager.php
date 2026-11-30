<?php

namespace App\Filament\Mms\Resources\Matters\RelationManagers;

use App\Enums\LetterSendChannel;
use App\Filament\Concerns\GuardsSentDeletion;
use App\Filament\Concerns\HasRelationManagerPermission;
use App\Filament\Concerns\RefreshesMatterPage;
use App\Filament\Forms\Components\RichText;
use App\Filament\Support\EmailSendFields;
use App\Filament\Support\LetterSendFields;
use App\Filament\Support\OverlapConfirmation;
use App\Filament\Support\RegenerateFromTemplate;
use App\Filament\Support\SameDayMeetings;
use App\Models\CalendarEvent;
use App\Models\EmailTemplate;
use App\Models\Letterhead;
use App\Models\LetterItem;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\MatterLetterRecipient;
use App\Models\MatterMinutes;
use App\Models\Party;
use App\Services\MMS\Letters\LetterComposer;
use App\Services\MMS\Letters\LetterIssuer;
use App\Services\MMS\Letters\LetterMailer;
use App\Services\MMS\Letters\LetterMeeting;
use App\Services\MMS\Letters\LetterSendRequests;
use App\Support\Addresses;
use App\Support\Dates;
use App\Support\EmailGrouping;
use App\Support\RequestMemo;
use App\Support\ScreenPermissions;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * A matter's letters, and issuing a new one: pick a template, tick who it
 * goes to, fill in the template's fields (items ticked from the library),
 * and it's numbered JPA/{year}/{number}/{n} and ready as PDF or Word.
 */
class LettersRelationManager extends RelationManager
{
    use GuardsSentDeletion;
    use HasRelationManagerPermission;
    use RefreshesMatterPage;

    public static function viewPermission(): string
    {
        return ScreenPermissions::MATTER_LETTERS;
    }

    protected static string $relationship = 'letters';

    public static function getModelLabel(): string
    {
        return __('Letter');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Letters');
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Letters');
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('reference')
            // Asked of the administrator to send: read with the letters, not once a row.
            ->modifyQueryUsing(fn (Builder $query) => $query->with('sendRequest'))
            ->columns([
                TextColumn::make('reference')->label(__('Reference'))->weight('bold')->searchable(),
                TextColumn::make('letter_date')->toggledHiddenOnPhone()->label(__('Date'))->date()->sortable(),
                TextColumn::make('subject')->label(__('Subject'))->wrap()->searchable(),
                TextColumn::make('recipients.name')->toggledHiddenOnPhone()->label(__('To'))->listWithLineBreaks()->limitList(3)->expandableLimitedList(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->description(fn (MatterLetter $record) => $record->sent_at?->format(Dates::dateTimeFormat())),
                // Asked of the administrator to send, and not all done yet: the ways still to do.
                TextColumn::make('to_send')
                    ->label(__('To be sent by'))
                    ->state(fn (MatterLetter $record): array => $record->sendRequest?->isOpen()
                        ? array_map(fn (string $channel): string => LetterSendChannel::from($channel)->label(), $record->sendRequest->pendingChannels())
                        : [])
                    ->badge()
                    ->color('warning'),
                TextColumn::make('template.name')->label(__('Template'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sentBy.name')->label(__('By'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                $this->issueAction(),
                $this->writeAction(),
            ])
            ->recordActions([
                ActionGroup::make([
                    $this->previewAction(),
                    Action::make('print')
                        ->label(__('Print'))
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->url(fn (MatterLetter $record) => route('letters.print', $record), shouldOpenInNewTab: true),
                    Action::make('pdf')
                        ->label('PDF')
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(fn (MatterLetter $record) => route('letters.pdf', $record), shouldOpenInNewTab: true),
                    Action::make('word')
                        ->label('Word')
                        ->icon('heroicon-o-document-text')
                        ->color('gray')
                        ->url(fn (MatterLetter $record) => route('letters.docx', $record)),
                    $this->emailAction(),
                    LetterSendFields::whatsappAction(),
                    LetterSendFields::action(),
                    ActionGroup::make([
                        $this->editAction(),
                        // A super admin's: the template's current wording, the letter's data kept.
                        RegenerateFromTemplate::action(),
                        RegenerateFromTemplate::undoAction(),
                        $this->deleteAction(),
                    ])->dropdown(false),
                ]),
            ]);
    }

    /**
     * Its recipients' addresses and parties.
     *
     * @return array{0: list<string>, 1: list<int>}
     */
    private static function reached(MatterLetter $letter): array
    {
        return [
            $letter->recipients->flatMap(fn ($r) => $r->allEmails())->values()->all(),
            $letter->recipients->pluck('recipient_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /**
     * Email an issued letter: as an attachment under a covering email, or
     * as the email body; to everyone at once or separately.
     */
    private function emailAction(): Action
    {
        return Action::make('email')
            ->label(__('Send by email'))
            ->icon('heroicon-o-paper-airplane')
            ->color('success')
            ->modalWidth('5xl')
            ->modalSubmitActionLabel(__('Send'))
            ->fillForm(fn (MatterLetter $record) => [
                // The mailbox this matter's letters last went from.
                // The default mailbox (Settings), chosen again each time.
                'sender' => EmailSendFields::defaultSender(),
                'mode' => LetterMailer::ATTACHMENT,
                'email_template_id' => self::coverEmail($record)?->getKey(),
                'formats' => ['pdf'],
                'recipients' => $record->recipients->pluck('id')->all(),
                'grouping' => EmailGrouping::ALL,
                // The matter's experts of the kinds Settings → Letters & emails names.
                // …and the covering email's own.
                'cc' => EmailSendFields::startingCc($record->matter, self::coverEmail($record)?->getKey()),
                // …and, on the email to each, whom they brought in.
                'contacts_cc' => EmailSendFields::startingContactsCc($record->matter, ...self::reached($record)),
                ...app(LetterMailer::class)->draft($record, LetterMailer::ATTACHMENT, self::coverEmail($record)),
            ])
            ->schema(function (MatterLetter $record): array {
                // Whom the email goes to, for the folder the files shared by link go in.
                $to = fn (Get $get): array => $record->recipients->whereIn('id', array_map('intval', (array) ($get('recipients') ?? [])))->flatMap(fn (MatterLetterRecipient $r): array => $r->allEmails())->all();
                $shareWhenOver = EmailSendFields::shareWhenOver($record->matter, $record, LetterIssuer::fileName($record), $to);

                return [
                    EmailSendFields::sender(),
                    Radio::make('mode')
                        ->label(__('Send the letter'))
                        ->options([
                            LetterMailer::ATTACHMENT => __('As an attachment, with a covering email'),
                            LetterMailer::BODY => __('As the email itself'),
                        ])
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set) => self::redraft($record, $get, $set)),
                    Select::make('email_template_id')
                        ->label(__('Covering email'))
                        ->options(fn () => EmailTemplate::options(EmailTemplate::LETTER))
                        ->placeholder(__('A short standard note'))
                        ->live()
                        ->afterStateUpdated(function ($old, Get $get, Set $set) use ($record): void {
                            self::redraft($record, $get, $set);
                            // Its own CC in place of the one before's.
                            $set('cc', EmailTemplate::swapCc((array) ($get('cc') ?? []), $old, $get('email_template_id')));
                        })
                        ->visible(fn (Get $get) => $get('mode') === LetterMailer::ATTACHMENT),
                    CheckboxList::make('formats')
                        ->label(__('Attach as'))
                        ->options(['pdf' => 'PDF', 'docx' => 'Word'])
                        ->required(fn (Get $get) => $get('mode') === LetterMailer::ATTACHMENT)
                        ->visible(fn (Get $get) => $get('mode') === LetterMailer::ATTACHMENT)
                        ->columns(2),
                    CheckboxList::make('recipients')
                        ->label(__('To'))
                        // Nobody ticked is nobody (not everybody): then the copy addresses must say who it goes to.
                        ->required(fn (Get $get): bool => blank($get('cc')))
                        ->validationMessages(['required' => __('Tick whom it goes to, or add copy addresses.')])
                        ->options($record->recipients->mapWithKeys(fn ($r) => [$r->id => trim($r->name.($r->role ? ' ('.$r->role.')' : ''))]))
                        ->descriptions($record->recipients->mapWithKeys(fn ($r) => [$r->id => collect($r->addressed())->map(fn (array $a): string => trim($a['name'].' <'.$a['email'].'>', ' <>'))->implode(' · ') ?: __('No email')]))
                        ->bulkToggleable()
                        ->live(),
                    EmailSendFields::ccEntity(),
                    EmailSendFields::cc(),
                    EmailSendFields::contactsCc($record->matter, ...self::reached($record)),
                    // The matter's other contacts, to send the letter to as well.
                    EmailSendFields::alsoTo($record->matter, self::reached($record)[0]),
                    // Files of this send's own, beside the letter — whichever way it goes; shared by link at once past what an email takes.
                    EmailSendFields::attachments('letter-attachments', __('Sent with the letter, for this email only.'), $shareWhenOver),
                    EmailSendFields::oneDriveFiles($record->matter, $shareWhenOver),
                    // The files shared by link now, to copy the link into the email or the letter by hand.
                    ...EmailSendFields::sharedLink($record->matter, $record, LetterIssuer::fileName($record), $to),
                    EmailSendFields::grouping(),

                    // This email's own wording: starts from the template, with the
                    // letter's details filled in; changed here, for this send only.
                    Section::make(__('The email'))
                        ->description(__('Changes here are for this email only — the email template stays as it is.'))
                        ->schema([
                            TextInput::make('subject')
                                ->label(__('Subject'))
                                ->required()
                                ->maxLength(255)
                                ->live(onBlur: true),
                            RichText::make('body')
                                ->label(__('Email'))
                                ->email()
                                ->contentDirection(LetterIssuer::composerFor($record)->isArabic() ? 'rtl' : 'ltr')
                                ->live(onBlur: true)
                                ->visible(fn (Get $get) => $get('mode') === LetterMailer::ATTACHMENT),
                            Placeholder::make('as_body')
                                ->hiddenLabel()
                                ->content(__('The letter itself is the email. To change its wording, use Edit on the letter.'))
                                ->visible(fn (Get $get) => $get('mode') === LetterMailer::BODY),
                        ]),
                    Section::make(__('Preview'))
                        ->collapsible()
                        ->schema(fn (Get $get): array => self::emailPreview($record, $get)),
                ];
            })
            ->action(function (MatterLetter $record, array $data) {
                $result = app(LetterMailer::class)->send(
                    $record,
                    $data['sender'],
                    $data['mode'],
                    filled($data['email_template_id'] ?? null) ? EmailTemplate::find($data['email_template_id']) : null,
                    $data['formats'] ?? [],
                    array_map('intval', $data['recipients'] ?? []),
                    array_values($data['cc'] ?? []),
                    EmailGrouping::from($data['grouping'] ?? EmailGrouping::ALL),
                    $data['subject'] ?? null,
                    ($data['mode'] ?? null) === LetterMailer::ATTACHMENT ? ($data['body'] ?? null) : null,
                    EmailSendFields::uploaded($data, $record->matter),
                    array_values((array) ($data['contacts_cc'] ?? [])),
                    EmailSendFields::alsoToNamed($record->matter, (array) ($data['also_to'] ?? [])),
                );

                EmailSendFields::forget($data);

                $notification = Notification::make()
                    ->title(__('Sent: :sent, failed: :failed, without email: :skipped', [
                        'sent' => $result['sent'],
                        'failed' => $result['failed'],
                        'skipped' => $result['skipped'],
                    ]))
                    ->body($result['errors'] ? implode("\n", array_unique($result['errors'])) : null);

                match (true) {
                    $result['failed'] > 0 && $result['sent'] === 0 => $notification->danger(),
                    $result['failed'] > 0 || $result['skipped'] > 0 => $notification->warning(),
                    default => $notification->success(),
                };

                $notification->send();
            });
    }

    /**
     * The covering email a letter goes with: its template's, otherwise the
     * default one.
     */
    private static function coverEmail(MatterLetter $record): ?EmailTemplate
    {
        $own = $record->template?->emailTemplate;

        // Asked for three times as the send screen opens: the default read once a request.
        return $own?->is_active ? $own : RequestMemo::remember('letter_cover_email_default', fn (): ?EmailTemplate => EmailTemplate::default());
    }

    /**
     * Another covering email or way of sending chosen: start the subject
     * and email again from it.
     */
    private static function redraft(MatterLetter $record, Get $get, Set $set): void
    {
        $template = filled($get('email_template_id')) ? EmailTemplate::find($get('email_template_id')) : null;
        $draft = app(LetterMailer::class)->draft($record, (string) $get('mode'), $template);

        $set('subject', $draft['subject']);
        $set('body', $draft['body']);
    }

    /**
     * The email as it will go out — to the first ticked recipient when each
     * gets their own: to whom, its subject and files, then the email itself.
     *
     * @return list<Component>
     */
    private static function emailPreview(MatterLetter $record, Get $get): array
    {
        // Filament asks for the section's entries several times a request: the email worked out once
        // for the same choices.
        $worked = (array) request()->attributes->get('letter-email-preview', []);
        $attachments = array_map(fn ($file) => $file instanceof TemporaryUploadedFile ? $file->getClientOriginalName() : $file, array_values((array) ($get('attachments') ?? [])));
        $key = $record->getKey().'|'.md5(serialize([
            $get('mode'), $get('recipients'), $get('grouping'), $get('email_template_id'), $get('body'), $get('subject'),
            $get('sender'), $get('formats'), $get('cc'), $attachments, $get('onedrive_files'), $get('also_to'),
        ]));
        if (! isset($worked[$key])) {
            $worked[$key] = self::workEmailPreview($record, $get);
            request()->attributes->set('letter-email-preview', $worked);
        }
        [$to, $cc, $preview, $attachments, $mode, $sharedNote] = $worked[$key];

        return EmailSendFields::previewEntries($to, $cc, $preview, $attachments, $sharedNote);
    }

    /**
     * To whom, CC, the email (subject, body), the files, how it goes, and that the files will go by link when they will.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: list<string>, 4: string, 5: ?string}
     */
    private static function workEmailPreview(MatterLetter $record, Get $get): array
    {
        $mode = (string) ($get('mode') ?: LetterMailer::ATTACHMENT);
        $ticked = $record->recipients->whereIn('id', array_map('intval', $get('recipients') ?? []))->values();
        $grouping = EmailGrouping::from($get('grouping') ?? EmailGrouping::ALL);
        $template = filled($get('email_template_id')) ? EmailTemplate::find($get('email_template_id')) : null;
        $body = $get('body');
        // The first email as it will go: to all, or the first party or person.
        $units = LetterMailer::emailGroups($ticked, $grouping, EmailSendFields::alsoToNamed($record->matter, (array) ($get('also_to') ?? [])));
        $first = $units[0] ?? null;

        $preview = app(LetterMailer::class)->preview(
            $record,
            $mode,
            $template,
            $first['greet'] ?? null,
            $get('subject'),
            $mode === LetterMailer::ATTACHMENT && is_string($body) ? $body : null,
            $first['name'] ?? null,
            $get('sender'),
        );

        // Each address named after whose it is — the party's, its lawyer's.
        $addresses = fn (array $unit): string => collect($unit['to'])->map(fn (array $address): string => trim($address['name'].' <'.$address['email'].'>', ' <>'))->implode(' · ');
        $to = $first ? $addresses($first).($grouping !== EmailGrouping::ALL && count($units) > 1 ? ' — '.__('and a separate email to each of the other :count', ['count' => count($units) - 1]) : '') : '';

        $name = LetterIssuer::fileName($record);
        $attachments = [
            ...($mode === LetterMailer::ATTACHMENT
                ? array_map(fn (string $format) => $name.'.'.$format, array_values(array_intersect(['pdf', 'docx'], $get('formats') ?? [])))
                : []),
            // The files added, by the names they were uploaded with.
            ...array_map(
                fn ($file): string => $file instanceof TemporaryUploadedFile ? $file->getClientOriginalName() : basename((string) $file),
                array_values((array) ($get('attachments') ?? [])),
            ),
            // …and those from OneDrive.
            ...EmailSendFields::oneDriveNames($record->matter, (array) ($get('onedrive_files') ?? [])),
        ];

        return [$to, implode(', ', $get('cc') ?? []), $preview, $attachments, $mode, EmailSendFields::sharedNote($record->matter, ['attachments' => $get('attachments'), 'onedrive_files' => $get('onedrive_files')], $record->shared_files)];
    }

    /**
     * The letter as it prints, on its letterhead — then print it, download
     * it, change it or send it from there.
     */
    private function previewAction(): Action
    {
        return Action::make('preview')
            ->label(__('Preview'))
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->modalHeading(fn (MatterLetter $record) => __('Letter :reference', ['reference' => $record->reference]))
            ->modalWidth('7xl')
            ->modalContent(fn (MatterLetter $record) => view('filament.mms.letters.preview', [
                // A fresh copy each time, so a change shows at once.
                'url' => route('letters.pdf', $record).'?v='.$record->updated_at?->timestamp,
                'title' => $record->reference,
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (MatterLetter $record): array => [
                // At 100% on A4 in any browser: a PDF viewer would shrink it to the printable area.
                Action::make('printPdf')
                    ->label(__('Print'))
                    ->icon('heroicon-o-printer')
                    ->url(route('letters.print', $record), shouldOpenInNewTab: true),
                Action::make('downloadWord')
                    ->label('Word')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->url(route('letters.docx', $record)),
                Action::make('editFromPreview')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil')
                    ->color('gray')
                    ->action(fn () => $this->replaceMountedAction('editLetter', context: ['table' => true, 'recordKey' => (string) $record->getKey()])),
                Action::make('emailFromPreview')
                    ->label(__('Send by email'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->action(fn () => $this->replaceMountedAction('email', context: ['table' => true, 'recordKey' => (string) $record->getKey()])),
            ]);
    }

    /**
     * Delete a letter. Filament's own Delete is switched off on the matter's
     * View page (its tabs are read-only there), so this is the letters' own.
     */
    private function deleteAction(): Action
    {
        return self::guardSentDeletion(Action::make('deleteLetter'))
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (MatterLetter $record) => __('Delete letter :reference', ['reference' => $record->reference]))
            ->visible(fn (): bool => auth()->user()?->can('update', $this->getOwnerRecord()) ?? false)
            ->action(function (MatterLetter $record, Action $action): void {
                // Never, however it's asked for: sent, a super admin's to delete.
                if (! self::mayDeleteSent($record)) {
                    $action->halt();
                }

                $record->delete();

                Notification::make()->success()->title(__('Letter :reference deleted', ['reference' => $record->reference]))->send();
            });
    }

    /**
     * "لعناية السيد/ … المحترم" under the addressees, when filled in.
     */
    private static function attentionField(): TextInput
    {
        return TextInput::make('attention')
            ->label(__('For the attention of'))
            ->placeholder(__('Name'))
            ->maxLength(255)
            ->helperText(__('Printed under the addressees as "لعناية السيد/ … المحترم". Leave empty for none.'));
    }

    /**
     * Change an issued letter: its date, letterhead, attention line,
     * recipients and wording — this letter's only, the template stays as it
     * is. Its reference stays as issued.
     */
    private function editAction(): Action
    {
        return Action::make('editLetter')
            ->label(__('Edit'))
            ->icon('heroicon-o-pencil')
            ->modalHeading(fn (MatterLetter $record) => __('Edit letter :reference', ['reference' => $record->reference]))
            ->modalWidth('6xl')
            ->fillForm(fn (MatterLetter $record): array => [
                'letter_date' => $record->letter_date?->toDateString(),
                'letterhead_id' => $record->letterhead_id,
                'attention' => $record->attention,
                'body' => (string) $record->body,
                // Ticked as when issued: the matter's parties it went to,
                // and anyone typed in under "Other recipients".
                ...self::recipientsState($record),
                // The template's fields as filled in when it was issued.
                ...self::inputsState($record),
                ...LetterSendFields::editState($record),
                // The meeting link it carries ({{meeting.link}}), to put right or take from a meeting made since.
                'meeting_link' => self::meetingLinkOf($record),
                'relink_event_id' => null,
            ])
            ->schema(fn (MatterLetter $record): array => [
                Section::make()
                    ->columns(2)
                    ->schema([
                        DatePicker::make('letter_date')->label(__('Letter date'))->required(),
                        Select::make('letterhead_id')
                            ->label(__('Letterhead'))
                            ->options(fn () => Letterhead::query()->orderBy('name')->pluck('name', 'id'))
                            ->placeholder(__('The template\'s letterhead')),
                    ]),
                self::recipientsSection($record->matter, separately: false),
                // As when issuing: the template's own fields, to fill in again. The meeting was made then, if at all.
                Section::make(__('Letter details'))
                    ->visible($record->template !== null)
                    ->schema($this->inputFields($record->matter, $record->template, withMeeting: false))
                    ->columns(2),
                // A letter about a meeting: its link, put right — or taken from a meeting on the matter's calendar
                // made (or given its Teams link) after the letter was issued.
                Section::make(__('Meeting link'))
                    ->visible(self::aboutAMeeting($record))
                    ->columns(2)
                    ->schema([
                        Select::make('relink_event_id')
                            ->label(__('Take the link of a meeting on the calendar'))
                            ->helperText(__('Current and upcoming meetings on this matter that have a Teams link. Its link, date and time go in the letter.'))
                            ->options(fn (): array => self::meetingsWithLinks($record->matter))
                            ->placeholder(__('None — keep or type the link'))
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set) use ($record): void {
                                $event = filled($state) ? CalendarEvent::find($state) : null;

                                if (! $event) {
                                    return;
                                }

                                $fields = LetterMeeting::fields($record->template) ?? ['links' => []];
                                $set('meeting_link', (string) $event->online_meeting_url);

                                // The letter's own link, date and time fields too.
                                foreach ($fields['links'] as $key) {
                                    $set('inputs.'.$key, (string) $event->online_meeting_url);
                                }
                                foreach (['date' => 'Y-m-d', 'time' => 'H:i'] as $part => $format) {
                                    if (filled($fields[$part] ?? null)) {
                                        $set('inputs.'.$fields[$part], $event->start_datetime->format($format));
                                    }
                                }
                            })
                            ->columnSpanFull(),
                        TextInput::make('meeting_link')
                            ->label(__('Meeting link'))
                            ->url()
                            ->helperText(__('Goes where the letter has :placeholder.', ['placeholder' => '{'.'{meeting.link}'.'}']))
                            ->extraInputAttributes(['dir' => 'ltr'])
                            ->columnSpanFull(),
                    ]),
                Section::make(__('The letter'))
                    ->description(__('Changes here are for this letter only — the template stays as it is.'))
                    ->collapsible()
                    ->schema([
                        self::bodyEditor(
                            fn () => LetterComposer::catalog($record->template, $record->template?->inputs),
                            fn () => LetterIssuer::composerFor($record)->isArabic(),
                            fn () => [$record->template?->letter_font_id, $record->template?->arabic_font_id],
                        ),
                    ]),
                LetterSendFields::editSection($record),
            ])
            ->action(function (MatterLetter $record, array $data): void {
                app(LetterIssuer::class)->revise(
                    $record,
                    self::chosenRecipients($record->matter, $data, LetterIssuer::composerFor($record)->isArabic()),
                    Carbon::parse($data['letter_date']),
                    filled($data['letterhead_id'] ?? null) ? Letterhead::find($data['letterhead_id']) : null,
                    $data['attention'] ?? null,
                    $data['body'] ?? null,
                    // The fields filled in again, over those the form has no place for (a meeting's time) — and the
                    // meeting link, changed or taken from a meeting on the calendar.
                    $record->template || self::aboutAMeeting($record) ? self::relinked($record, [...($record->inputs ?? []), ...self::inputsFrom($data)], $data) : null,
                );

                // The ways it should be sent, asked of the administrator (again when they changed).
                if (LetterSendFields::editable($record)) {
                    LetterSendFields::save($record, $data);
                }

                Notification::make()->success()->title(__('Letter :reference updated', ['reference' => $record->reference]))->send();
            });
    }

    /**
     * Who the letter goes to: the matter's parties ticked, others typed in,
     * one letter to all or one each (when issuing), and who it's for the
     * attention of.
     */
    /**
     * @param  (Closure(Party, Get, Set): void)|null  $onEntity  an external entity added: what else follows (its template)
     */
    private static function recipientsSection(Matter $matter, bool $separately = true, ?Closure $onEntity = null): Section
    {
        // Listed in the interface's language; the letter gets them in its own (issue()).
        $candidates = LetterComposer::candidates($matter, app()->getLocale() !== 'en');

        return Section::make(__('Recipients'))
            ->schema([
                CheckboxList::make('recipients')
                    ->label(__('Recipients'))->hiddenLabel()
                    ->options(collect($candidates)->map(fn ($c) => trim($c['name'].($c['role'] ? ' ('.$c['role'].')' : '')))->all())
                    ->descriptions(collect($candidates)->map(fn ($c) => trim(implode(' · ', [...$c['emails'], ...$c['phones']])
                        .($c['representatives'] ? ' — '.__('With :names', ['names' => collect($c['representatives'])->pluck('name')->implode('، ')]) : ''), ' —'))->all())
                    ->default([])
                    ->bulkToggleable()
                    ->live()
                    ->columns(2),
                // A party goes with its representatives: by default "ووكيله
                // القانوني" on its line; ticked here, each named on their own.
                CheckboxList::make('name_representatives')
                    ->label(__('Name the representatives on their own lines'))
                    ->helperText(__('Otherwise the letter says "ووكيله القانوني" with the party. Either way the email goes to the representatives too.'))
                    ->options(fn (Get $get): array => collect($candidates)
                        ->only(array_map('intval', $get('recipients') ?? []))
                        ->filter(fn (array $c): bool => $c['representatives'] !== [])
                        ->map(fn (array $c): string => $c['name'])
                        ->all())
                    ->visible(fn (Get $get): bool => collect($candidates)->only(array_map('intval', $get('recipients') ?? []))->contains(fn (array $c): bool => $c['representatives'] !== []))
                    ->default([])
                    ->columns(2),
                // Police, central bank, a court …: added with their emails and phones. One of an entity's contacts
                // (the court's secretary, the bank's litigation officer): the letter is to the entity, reaching
                // the contact (Party::asLetterRecipient()).
                Select::make('external_entity')
                    ->label(__('Add an external entity'))
                    ->placeholder(__('Police, central bank …'))
                    ->helperText(__('An entity, or one of its contacts: the letter is to the entity, its email to the contact.'))
                    ->options(fn (): array => Party::externalOptions())
                    ->searchable()
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(function ($state, Get $get, Set $set) use ($onEntity): void {
                        $party = filled($state) ? Party::query()->withRole('external')->find($state) : null;
                        $set('external_entity', null);

                        if (! $party) {
                            return;
                        }

                        ['entity' => $entity] = $recipient = $party->asLetterRecipient();
                        unset($recipient['entity']);
                        $rows = $get('extra_recipients') ?? [];
                        // The entity there already: the contact's addresses added to its row.
                        $at = collect($rows)->search(fn ($r): bool => (int) ($r['party_id'] ?? 0) === $entity->getKey());

                        if ($at !== false) {
                            $rows[$at]['emails'] = Addresses::emails([...($rows[$at]['emails'] ?? []), ...$recipient['emails']]);
                            $rows[$at]['phones'] = array_values(array_unique([...($rows[$at]['phones'] ?? []), ...$recipient['phones']]));
                            $set('extra_recipients', $rows);

                            return;
                        }

                        $set('extra_recipients', [...$rows, (string) Str::uuid() => $recipient]);

                        if ($onEntity) {
                            $onEntity($entity, $get, $set);
                        }
                    }),
                Repeater::make('extra_recipients')
                    ->label(__('Other recipients'))
                    ->addActionLabel(__('Add recipient'))
                    ->defaultItems(0)
                    ->live()
                    ->columns(3)
                    ->schema([
                        // From the parties (an external entity), else typed.
                        Hidden::make('party_id'),
                        TextInput::make('name')->label(__('Name'))->required(),
                        TextInput::make('role')->label(__('Capacity')),
                        TagsInput::make('emails')->label(__('Emails'))->nestedRecursiveRules(['email']),
                        TagsInput::make('phones')->label(__('Phones')),
                    ]),
                // Several recipients: one letter to all of them, or each
                // their own letter (own reference, only them on it).
                Toggle::make('separately')
                    ->label(__('Issue a separate letter to each recipient'))
                    ->helperText(__('Off: one letter addressed to all of them. On: each recipient gets their own letter, with its own reference.'))
                    ->default(false)
                    ->visible(fn (Get $get): bool => $separately && count($get('recipients') ?? []) + count($get('extra_recipients') ?? []) > 1),
                self::attentionField(),
            ]);
    }

    /**
     * The recipients ticked and typed in, each party's capacity ("المدعي"
     * / "Plaintiff") in the letter's language.
     *
     * Each party goes with its representatives ("name_representatives":
     * named on their own lines); a representative ticked as well as their
     * party isn't added twice.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function chosenRecipients(Matter $matter, array $data, bool $arabic): array
    {
        $candidates = LetterComposer::candidates($matter, $arabic);
        $ticked = collect($data['recipients'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => isset($candidates[$id]));
        $named = array_map('intval', $data['name_representatives'] ?? []);

        return [
            ...$ticked
                // A representative whose party is ticked already goes with it.
                ->reject(fn (int $id) => filled($candidates[$id]['of']) && $ticked->contains((int) $candidates[$id]['of']))
                ->map(fn (int $id) => [...$candidates[$id], 'name_representatives' => in_array($id, $named, true)])
                ->values()->all(),
            ...collect($data['extra_recipients'] ?? [])->map(fn ($r) => [
                'name' => (string) $r['name'],
                'role' => $r['role'] ?? null,
                'emails' => array_values($r['emails'] ?? []),
                'phones' => array_values($r['phones'] ?? []),
                'party_id' => filled($r['party_id'] ?? null) ? (int) $r['party_id'] : null,
            ])->values()->all(),
        ];
    }

    /**
     * A letter's recipients as the form ticks them: each one who came from
     * the matter's parties ticked again, the rest as "Other recipients".
     *
     * @return array{recipients: list<int>, name_representatives: list<int>, extra_recipients: list<array{name: string, role: ?string, emails: list<string>}>}
     */
    private static function recipientsState(MatterLetter $letter): array
    {
        $candidates = LetterComposer::candidates($letter->matter);
        $ticked = [];
        $named = [];
        $extra = [];

        foreach ($letter->recipients as $recipient) {
            // The matter party it was: the same party, not ticked already.
            $id = filled($recipient->recipient_id)
                ? collect($candidates)->search(fn (array $c, int $id): bool => (int) $c['party_id'] === (int) $recipient->recipient_id && ! in_array($id, $ticked, true))
                : false;

            if ($id !== false) {
                $ticked[] = $id;

                if ($recipient->name_representatives) {
                    $named[] = $id;
                }

                continue;
            }

            $extra[] = [
                'name' => (string) $recipient->name,
                'role' => $recipient->role,
                'emails' => $recipient->emails ?: array_values(array_filter([$recipient->email])),
                'phones' => $recipient->phones ?? [],
                // An external entity stays one.
                'party_id' => $recipient->recipient_id,
            ];
        }

        return ['recipients' => $ticked, 'name_representatives' => $named, 'extra_recipients' => $extra];
    }

    /**
     * The letter's wording, as in the template editor: the same toolbar and
     * the same {{placeholders}} menu.
     *
     * @param  Closure(): array<string, string>  $mergeTags
     * @param  Closure  $arabic  whether it is Arabic (it may take Get)
     * @param  Closure|null  $fonts  [English font id, Arabic font id]
     */
    private static function bodyEditor(Closure $mergeTags, Closure $arabic, ?Closure $fonts = null): RichText
    {
        return RichText::make('body')
            ->hiddenLabel()
            ->required()
            ->document()
            ->placeholders($mergeTags)
            ->signatureBlocks()
            ->contentDirection(fn (RichText $component): string => $component->evaluate($arabic) ? 'rtl' : 'ltr')
            ->letterFonts($fonts);
    }

    /**
     * A letter written here and now, without a template: the same
     * recipients, letterhead and date as any other, its own wording.
     */
    private function writeAction(): Action
    {
        return Action::make('write')
            ->label(__('Write a letter'))
            ->icon('heroicon-o-document-plus')
            ->color('gray')
            ->modalWidth('7xl')
            ->modalSubmitActionLabel(__('Issue'))
            ->fillForm(fn (): array => [
                'locale' => 'ar',
                'letter_date' => now()->toDateString(),
                'letterhead_id' => Letterhead::default()?->getKey(),
                'recipients' => [],
                'body' => self::freeLetterBody(true),
                ...self::meetingDefaults(),
                LetterSendFields::CHANNELS => [LetterSendChannel::EMAIL->value],
            ])
            ->schema(fn (): array => [
                Section::make()
                    ->columns(3)
                    ->schema([
                        TextInput::make('subject')
                            ->label(__('Subject'))
                            ->required()
                            ->maxLength(255)
                            ->columnSpan(2),
                        Radio::make('locale')
                            ->label(__('Language'))
                            ->options(['ar' => __('Arabic'), 'en' => __('English')])
                            ->inline()
                            ->required()
                            ->live()
                            // Untouched wording follows the language.
                            ->afterStateUpdated(function (?string $state, ?string $old, Get $get, Set $set) {
                                if ($get('body') === self::freeLetterBody($old !== 'en')) {
                                    $set('body', self::freeLetterBody($state !== 'en'));
                                }
                            }),
                        DatePicker::make('letter_date')
                            ->label(__('Letter date'))
                            ->required(),
                        Select::make('letterhead_id')
                            ->label(__('Letterhead'))
                            ->options(fn () => Letterhead::query()->orderBy('name')->pluck('name', 'id'))
                            ->placeholder(__('The default letterhead'))
                            ->columnSpan(2),
                    ]),
                self::recipientsSection($this->getOwnerRecord()),
                Section::make(__('The letter'))
                    ->description(__('{{recipients}} places the addressees and {{signature}} the signature; the menu has the matter\'s other details.'))
                    ->schema([
                        self::bodyEditor(fn () => LetterComposer::catalog(), fn (Get $get): bool => $get('locale') !== 'en'),
                    ]),
                ...$this->meetingFields(null, ownDateAndTime: true),
                LetterSendFields::askSection(),
            ])
            // …or issued and then sent: the Send by email screen for it.
            ->extraModalFooterActions(fn (Action $action): array => [self::issueAndSendButton($action)])
            // Outside the panel's transaction: its Teams meeting is made with Microsoft (several calls, seconds each), and a
            // connection held in a transaction meanwhile could be dropped by MySQL ("server has gone away"), never
            // reconnected. The letter's own writes are a transaction of their own (LetterIssuer).
            ->databaseTransaction(false)
            ->action(fn (array $data, Action $action, array $arguments) => $this->issueOrStop($data, $action, ! empty($arguments['send'])))
            ->tap(fn (Action $action) => OverlapConfirmation::configure($action, __('Write a letter'), __('Issue'), '7xl'));
    }

    /**
     * Where a free letter starts: addressees, greeting, a space to write
     * in, closing and signature.
     */
    public static function freeLetterBody(bool $arabic): string
    {
        return $arabic
            ? '<p>{{recipients}}</p><p>تحية طيبة وبعد،</p><p><strong>الموضوع: {{subject}}</strong></p><p></p><p>وتفضلوا بقبول فائق الاحترام والتقدير،</p><p>{{signature}}</p>'
            : '<p>{{recipients}}</p><p>Dear Sir/Madam,</p><p><strong>Subject: {{subject}}</strong></p><p></p><p>Yours faithfully,</p><p>{{signature}}</p>';
    }

    private function issueAction(): Action
    {
        return Action::make('issue')
            ->label(__('Issue letter'))
            ->icon('heroicon-o-pencil-square')
            ->modalWidth('7xl')
            ->modalSubmitActionLabel(__('Issue'))
            ->schema(fn () => $this->issueForm($this->getOwnerRecord()))
            // …or issued and then sent: the Send by email screen for it.
            ->extraModalFooterActions(fn (Action $action): array => [self::issueAndSendButton($action)])
            // Outside the panel's transaction: its Teams meeting is made with Microsoft (several calls, seconds each), and a
            // connection held in a transaction meanwhile could be dropped by MySQL ("server has gone away"), never
            // reconnected. The letter's own writes are a transaction of their own (LetterIssuer).
            ->databaseTransaction(false)
            ->action(fn (array $data, Action $action, array $arguments) => $this->issueOrStop($data, $action, ! empty($arguments['send'])))
            ->tap(fn (Action $action) => OverlapConfirmation::configure($action, __('Issue letter'), __('Issue'), '7xl'));
    }

    /**
     * When the meeting this letter makes would start: its own date and time, or the template's —
     * null when no meeting is to be made (none asked for, or an existing one used).
     *
     * @param  array<string, mixed>  $data
     */
    private static function newMeetingStart(array $data): ?Carbon
    {
        if (empty($data['create_meeting']) || filled($data['existing_event_id'] ?? null)) {
            return null;
        }

        $template = filled($data['letter_template_id'] ?? null) ? LetterTemplate::find($data['letter_template_id']) : null;
        $fields = LetterMeeting::fields($template) ?? [];
        $date = $data['meeting_date'] ?? (filled($fields['date'] ?? null) ? ($data['inputs'][$fields['date']] ?? null) : null);
        $time = $data['meeting_time'] ?? (filled($fields['time'] ?? null) ? ($data['inputs'][$fields['time']] ?? null) : null);

        return filled($date) && filled($time) ? Carbon::parse($date.' '.$time, config('app.timezone')) : null;
    }

    /**
     * Issued — or, when its Teams meeting can't be made, not: it would go
     * out without its link.
     *
     * @param  array<string, mixed>  $data
     */
    private function issueOrStop(array $data, Action $action, bool $send = false): void
    {
        // A new meeting running during another asks first.
        $start = self::newMeetingStart($data);
        $data = OverlapConfirmation::check($action, $data, $start, $start?->copy()->addMinutes(max(15, (int) ($data['meeting_minutes'] ?? 60))));

        try {
            $letters = $this->issue($this->getOwnerRecord(), $data);
            $this->notifyIssued($letters);

            // An assistant's, not sent by them now: their administrator's to send, by the ways ticked.
            if (! $send && LetterSendRequests::mustAsk(auth()->user())) {
                foreach ($letters as $letter) {
                    LetterSendFields::save($letter, $data);
                }
            }

            // To be sent: on to its Send by email screen — the same one as
            // for any issued letter (how, CC, files, from OneDrive).
            if ($send && count($letters) === 1) {
                $this->replaceMountedAction('email', context: ['table' => true, 'recordKey' => (string) $letters[0]->getKey()]);
            } elseif ($send) {
                Notification::make()->info()->title(__('Several letters were issued: send each by email from the list.'))->send();
            }
        } catch (\RuntimeException $e) {
            if (empty($data['create_meeting'])) {
                throw $e;
            }

            Notification::make()->danger()->title(__('The Teams meeting could not be created'))->body($e->getMessage())->persistent()->send();
            $action->halt();
        }
    }

    /** Issue, then open the letter's Send by email screen. */
    private static function issueAndSendButton(Action $action): Action
    {
        return $action->makeModalSubmitAction('issueAndSend', ['send' => true])
            ->label(__('Issue and send by email'))
            ->icon('heroicon-o-paper-airplane')
            ->color('success');
    }

    /**
     * @param  list<MatterLetter>  $letters
     */
    private function notifyIssued(array $letters): void
    {
        if (count($letters) > 1) {
            Notification::make()
                ->success()
                ->title(__(':count letters issued, one for each recipient', ['count' => count($letters)]))
                ->body(new HtmlString(collect($letters)->map(fn (MatterLetter $letter) => e($letter->reference.' — '.$letter->recipients->pluck('name')->implode(', ')))->implode('<br>')))
                ->send();

            return;
        }

        $letter = $letters[0];

        Notification::make()
            ->success()
            ->title(__('Letter :reference issued', ['reference' => $letter->reference]))
            ->actions([
                Action::make('pdf')->label('PDF')->url(route('letters.pdf', $letter), shouldOpenInNewTab: true),
                Action::make('word')->label('Word')->url(route('letters.docx', $letter)),
            ])
            ->send();
    }

    /**
     * @return list<mixed>
     */
    private function issueForm(Matter $matter): array
    {
        return [
            Section::make()
                ->columns(3)
                ->schema([
                    Select::make('letter_template_id')
                        ->label(__('Template'))
                        // Only the templates for this matter's type and court (and those for every one).
                        ->options(fn () => LetterTemplate::query()->forMatter($matter)->letters()->orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn ($state, Set $set) => $this->prefill($matter, $state ? LetterTemplate::find($state) : null, $set))
                        ->columnSpan(2),
                    DatePicker::make('letter_date')
                        ->label(__('Letter date'))
                        ->default(now())
                        ->required(),
                    Select::make('letterhead_id')
                        ->label(__('Letterhead'))
                        ->options(fn () => Letterhead::query()->orderBy('name')->pluck('name', 'id'))
                        ->placeholder(__('The template\'s letterhead'))
                        ->columnSpan(3),
                ]),

            // An external entity added: its template, when none is chosen yet.
            self::recipientsSection($matter, onEntity: function (Party $party, Get $get, Set $set) use ($matter): void {
                $template = blank($get('letter_template_id')) ? LetterTemplate::forEntity($party->getKey(), $matter->type_id, $matter->court_id, $matter->commissioning) : null;

                if ($template) {
                    $set('letter_template_id', $template->getKey());
                    $this->prefill($matter, $template, $set);
                }
            }),

            Section::make(__('Letter details'))
                ->visible(fn (Get $get) => filled($get('letter_template_id')))
                ->schema(fn (Get $get) => $this->inputFields($matter, LetterTemplate::find($get('letter_template_id'))))
                ->columns(2),

            LetterSendFields::askSection(),
        ];
    }

    /**
     * The template's own fields, as form components under inputs.*.
     *
     * @return list<mixed>
     */
    private function inputFields(Matter $matter, ?LetterTemplate $template, bool $withMeeting = true): array
    {
        $fields = [];
        // Filled by the meeting made on issue, when it is.
        $meetingLinks = LetterMeeting::fields($template)['links'] ?? [];

        foreach ($template?->inputs ?? [] as $input) {
            $key = $input['key'] ?? null;
            if (blank($key)) {
                continue;
            }

            $name = 'inputs.'.$key;
            $label = $input['label'] ?? $key;
            $required = ! empty($input['required']);

            if (($input['type'] ?? 'text') === 'items') {
                $fields[] = Group::make([
                    CheckboxList::make($name)
                        ->label($label)
                        ->options(fn () => LetterItem::query()->forGroup($input['group'] ?? null, $matter->type_id)->pluck('text', 'id'))
                        ->bulkToggleable()
                        ->searchable()
                        ->required($required),
                    Textarea::make('extra.'.$key)
                        ->label(__('More lines for this list (one per line)'))
                        ->rows(2),
                ])->columnSpanFull();

                continue;
            }

            $fields[] = (match ($input['type'] ?? 'text') {
                'textarea' => Textarea::make($name)->rows(3)->columnSpanFull(),
                // Formatted: bold, lists … kept in the letter as typed.
                'richtext' => RichText::make($name)->email()->columnSpanFull(),
                'date' => DatePicker::make($name),
                'time' => TimePicker::make($name)->seconds(false),
                'url' => TextInput::make($name)->url()->columnSpanFull(),
                'number' => TextInput::make($name)->numeric(),
                'select' => Select::make($name)->options(array_combine($input['options'] ?? [], $input['options'] ?? []) ?: []),
                'toggle' => Toggle::make($name)->inline(false),
                default => TextInput::make($name),
            })->label($label)->required($required && ($input['type'] ?? null) !== 'toggle')
                ->hidden(fn (Get $get): bool => in_array($key, $meetingLinks, true) && (bool) $get('create_meeting'));
        }

        return $withMeeting ? [...$fields, ...$this->meetingFields($template)] : $fields;
    }

    /**
     * The template's fields as the form sends them: inputs.*, and a list's
     * extra lines (one per line) after the items ticked.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function inputsFrom(array $data): array
    {
        $inputs = $data['inputs'] ?? [];
        foreach ($data['extra'] ?? [] as $key => $lines) {
            $more = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $lines))));
            $inputs[$key] = [...array_values((array) ($inputs[$key] ?? [])), ...$more];
        }

        return $inputs;
    }

    /**
     * A letter's filled-in fields as the form shows them, to change: each
     * as issued; a list of items holds their texts, so those still in the
     * library are ticked again and the rest are its extra lines.
     *
     * @return array{inputs: array<string, mixed>, extra: array<string, string>}
     */
    private static function inputsState(MatterLetter $letter): array
    {
        $inputs = [];
        $extra = [];

        foreach ($letter->template?->inputs ?? [] as $input) {
            $key = $input['key'] ?? '';
            if ($key === '') {
                continue;
            }

            $value = $letter->inputs[$key] ?? null;

            if (($input['type'] ?? 'text') !== 'items') {
                $inputs[$key] = $value;

                continue;
            }

            $ids = LetterItem::query()->forGroup($input['group'] ?? null, $letter->matter->type_id)->pluck('id', 'text');
            $texts = array_values((array) $value);
            $inputs[$key] = array_values(array_filter(array_map(fn ($text) => $ids[$text] ?? null, $texts)));
            $extra[$key] = implode("\n", array_filter($texts, fn ($text) => ! isset($ids[$text])));
        }

        return ['inputs' => $inputs, 'extra' => $extra];
    }

    /**
     * For a template with a meeting link: make the meeting now — on the
     * matter's calendar and in Outlook, with Teams — and put its link in
     * the letter.
     *
     * @return list<mixed>
     */
    private function meetingFields(?LetterTemplate $template, bool $ownDateAndTime = false): array
    {
        $fields = LetterMeeting::fields($template);

        if ((! $fields && ! $ownDateAndTime) || ! app(LetterMeeting::class)->available()) {
            return [];
        }

        // The template has no date and time for it: asked here.
        $askWhen = $ownDateAndTime || blank($fields['date'] ?? null) || blank($fields['time'] ?? null);
        $creating = fn (Get $get): bool => (bool) $get('create_meeting');

        return [
            Section::make()
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    // A meeting already on this matter's calendar (put there directly), with no minutes yet.
                    Select::make('existing_event_id')
                        ->label(__('Use a meeting already on the calendar'))
                        ->helperText(__('Current and upcoming meetings on this matter that have no minutes yet. Its date, time and Teams link go in the letter; no new meeting is made.'))
                        ->options(fn (): array => self::meetingsWithoutMinutes($this->getOwnerRecord()))
                        ->placeholder(__('None — make a new one'))
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set) use ($fields): void {
                            $event = filled($state) ? CalendarEvent::find($state) : null;
                            $set('create_meeting', false);

                            if (! $event) {
                                return;
                            }

                            // The letter's own meeting date and time fields.
                            foreach (['date' => 'Y-m-d', 'time' => 'H:i'] as $part => $format) {
                                if (filled($fields[$part] ?? null)) {
                                    $set('inputs.'.$fields[$part], $event->start_datetime->format($format));
                                }
                            }
                        })
                        ->visible(fn (): bool => self::meetingsWithoutMinutes($this->getOwnerRecord()) !== [])
                        ->columnSpanFull(),
                    Toggle::make('create_meeting')
                        ->label(__('Create a Teams meeting in Outlook and put its link in the letter'))
                        ->helperText($askWhen
                            ? __('On this matter\'s calendar. The link goes where the letter has :placeholder.', ['placeholder' => '{'.'{meeting.link}'.'}'])
                            : __('On the meeting date and time above, on this matter\'s calendar. The link goes where the template has its link field or :placeholder.', ['placeholder' => '{'.'{meeting.link}'.'}']))
                        ->live()
                        ->visible(fn (Get $get): bool => blank($get('existing_event_id')))
                        ->columnSpanFull(),
                    ...($askWhen ? [
                        DatePicker::make('meeting_date')
                            ->label(__('Meeting date'))
                            ->required($creating)
                            ->visible($creating),
                        TimePicker::make('meeting_time')
                            ->label(__('Meeting time'))
                            ->seconds(false)
                            ->required($creating)
                            ->visible($creating),
                    ] : []),
                    // What is already on the day chosen: the form's own date, or the template's.
                    SameDayMeetings::placeholder(fn ($get) => filled($get('existing_event_id')) || ! $get('create_meeting') ? null : ($askWhen ? $get('meeting_date') : $get('inputs.'.($fields['date'] ?? '_')))),
                    TextInput::make('meeting_minutes')
                        ->label(__('Duration (minutes)'))
                        ->numeric()->minValue(15)->maxValue(480)
                        ->default(60)
                        ->visible(fn (Get $get): bool => (bool) $get('create_meeting')),
                    Toggle::make('invite_recipients')
                        ->label(__('Send the Outlook invitation to the recipients too'))
                        ->helperText(__('Off: the meeting is in your calendar only; the letter carries the link.'))
                        ->inline(false)
                        ->visible(fn (Get $get): bool => (bool) $get('create_meeting')),
                ]),
        ];
    }

    /**
     * The matter's meetings on the calendar that no minutes were made for
     * (put there directly, or by an invitation whose minutes were not
     * started) and that are on now or still to come: id => "date time —
     * title", the nearest first.
     *
     * @return array<int, string>
     */
    public static function meetingsWithoutMinutes(Matter $matter, bool $fresh = false): array
    {
        // The select's options and its visibility ask on each render: once a request (not when issuing).
        $key = 'meetings-without-minutes:'.$matter->getKey();

        if (! $fresh && request()->attributes->has($key)) {
            return request()->attributes->get($key);
        }

        $meetings = CalendarEvent::query()
            ->where(fn ($query) => $query->where('matter_id', $matter->getKey())
                ->orWhereHas('matters', fn ($q) => $q->whereKey($matter->getKey())))
            ->whereNotIn('id', MatterMinutes::query()->whereNotNull('calendar_event_id')->select('calendar_event_id'))
            // Current or upcoming: not over yet (its end, else its start).
            ->whereRaw('COALESCE(end_datetime, start_datetime) >= ?', [now()])
            ->orderBy('start_datetime')
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (CalendarEvent $event) => [$event->getKey() => $event->start_datetime->format(Dates::dateTimeFormat()).' — '.$event->title.($event->is_teams_meeting ? ' · Teams' : '')])
            ->all();

        request()->attributes->set($key, $meetings);

        return $meetings;
    }

    /**
     * The matter's meetings on the calendar that have a Teams link, on now or still to come — with minutes or not:
     * id => "date time — title", the nearest first. A letter's link is taken from one (Edit).
     *
     * @return array<int, string>
     */
    public static function meetingsWithLinks(Matter $matter): array
    {
        return once(fn (): array => CalendarEvent::query()
            ->where(fn ($query) => $query->where('matter_id', $matter->getKey())
                ->orWhereHas('matters', fn ($q) => $q->whereKey($matter->getKey())))
            ->whereNotNull('online_meeting_url')
            ->where('online_meeting_url', '!=', '')
            ->whereRaw('COALESCE(end_datetime, start_datetime) >= ?', [now()])
            ->orderBy('start_datetime')
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (CalendarEvent $event) => [$event->getKey() => $event->start_datetime->format(Dates::dateTimeFormat()).' — '.$event->title])
            ->all());
    }

    /** A letter about a meeting: its template has a link field or the meeting's placeholders, or its text has. */
    private static function aboutAMeeting(MatterLetter $letter): bool
    {
        return LetterMeeting::fields($letter->template) !== null || LetterMeeting::usesMeetingLink((string) $letter->body);
    }

    /** The meeting link a letter carries: the one made with it ({{meeting.link}}), else its first link field's. */
    private static function meetingLinkOf(MatterLetter $letter): ?string
    {
        $inputs = (array) ($letter->inputs ?? []);
        $first = (LetterMeeting::fields($letter->template)['links'] ?? [])[0] ?? null;

        return ($inputs[LetterComposer::MEETING_LINK] ?? null) ?: ($first !== null ? ($inputs[$first] ?? null) : null);
    }

    /**
     * The letter's fields with its meeting link as the Edit form left it: {{meeting.link}} and every link field of
     * the template given it when it changed — and, taken from a meeting on the calendar, that meeting's time.
     *
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function relinked(MatterLetter $letter, array $inputs, array $data): array
    {
        if (! self::aboutAMeeting($letter)) {
            return $inputs;
        }

        $link = trim((string) ($data['meeting_link'] ?? ''));
        $event = filled($data['relink_event_id'] ?? null)
            ? CalendarEvent::query()->whereKey($data['relink_event_id'])->whereIn('id', array_keys(self::meetingsWithLinks($letter->matter)))->first()
            : null;

        if ($event) {
            $inputs[LetterComposer::MEETING_START] = $event->start_datetime->format('Y-m-d H:i');
            $link = $link !== '' ? $link : (string) $event->online_meeting_url;
        }

        if ($link !== (string) self::meetingLinkOf($letter)) {
            $inputs[LetterComposer::MEETING_LINK] = $link;

            // The template's link fields left as they were: given the new link too.
            foreach (LetterMeeting::fields($letter->template)['links'] ?? [] as $key) {
                if (($inputs[$key] ?? null) === (($letter->inputs ?? [])[$key] ?? null)) {
                    $inputs[$key] = $link;
                }
            }
        }

        return $inputs;
    }

    /**
     * The meeting section's starting values.
     *
     * @return array<string, mixed>
     */
    private static function meetingDefaults(): array
    {
        return ['create_meeting' => false, 'meeting_minutes' => 60, 'invite_recipients' => false, 'meeting_date' => null, 'meeting_time' => null, 'existing_event_id' => null];
    }

    /**
     * Meeting fields filled from the matter's next calendar event: a field
     * whose key contains "meeting" gets its date, time or Teams link.
     */
    private function prefill(Matter $matter, ?LetterTemplate $template, Set $set): void
    {
        if (! $template) {
            return;
        }

        $event = CalendarEvent::query()
            ->where('matter_id', $matter->getKey())
            ->where('start_datetime', '>=', now())
            ->orderBy('start_datetime')
            ->first();

        if ($template->letterhead_id) {
            $set('letterhead_id', $template->letterhead_id);
        }

        // The fields that appear with the template start with a value. Left
        // unset, the browser doesn't reliably send what's then picked —
        // the meeting switch showed on, and reached the server off.
        foreach (self::meetingDefaults() as $field => $value) {
            $set($field, $value);
        }

        foreach ($template->inputs ?? [] as $input) {
            $key = $input['key'] ?? '';

            // A list of items starts as an empty list (unset, its checkboxes
            // shared one true/false value: ticking one ticked them all);
            // every other field as empty.
            if ($key !== '') {
                $set('inputs.'.$key, match ($input['type'] ?? null) {
                    'items' => [],
                    'toggle' => false,
                    default => null,
                });
            }
            if (! $event || ! str_contains($key, 'meeting') && ! str_contains($key, 'teams')) {
                continue;
            }

            match ($input['type'] ?? null) {
                'date' => $set('inputs.'.$key, $event->start_datetime?->toDateString()),
                'time' => $set('inputs.'.$key, $event->start_datetime?->format('H:i')),
                'url' => $set('inputs.'.$key, $event->online_meeting_url),
                default => null,
            };
        }
    }

    /**
     * The letter — or, issued separately, one letter per recipient.
     *
     * @param  array<string, mixed>  $data
     * @return list<MatterLetter>
     */
    public function issue(Matter $matter, array $data): array
    {
        // Written here without a template: its own wording, subject and language.
        $template = filled($data['letter_template_id'] ?? null)
            ? LetterTemplate::findOrFail($data['letter_template_id'])
            : new LetterTemplate([
                'locale' => ($data['locale'] ?? 'ar') === 'en' ? 'en' : 'ar',
                'subject' => (string) ($data['subject'] ?? ''),
                'body' => LetterComposer::normalizeMergeTags((string) ($data['body'] ?? '')),
            ]);
        $recipients = self::chosenRecipients($matter, $data, $template->locale !== 'en');

        $inputs = self::inputsFrom($data);

        // A meeting already on the calendar: its link and time go in the letter, none is made.
        $existing = filled($data['existing_event_id'] ?? null)
            ? CalendarEvent::query()->whereKey($data['existing_event_id'])->whereIn('id', array_keys(self::meetingsWithoutMinutes($matter, fresh: true)))->first()
            : null;

        if ($existing) {
            $fields = LetterMeeting::fields($template) ?? ['links' => []];
            $meetingLink = (string) $existing->online_meeting_url;

            foreach ($fields['links'] as $key) {
                $inputs[$key] = $meetingLink;
            }
            $inputs[LetterComposer::MEETING_LINK] = $meetingLink;
            $inputs[LetterComposer::MEETING_START] = $existing->start_datetime->format('Y-m-d H:i');

            if ($meetingLink === '') {
                Notification::make()->warning()->title(__('That meeting has no Teams link'))->body(__('The letter was issued without one.'))->persistent()->send();
            }
        }

        // The meeting it invites to, made first: its link goes in the letter.
        if (! $existing && ! empty($data['create_meeting'])) {
            $fields = LetterMeeting::fields($template) ?? ['links' => []];
            $start = filled($data['meeting_date'] ?? null) && filled($data['meeting_time'] ?? null)
                ? Carbon::parse($data['meeting_date'].' '.$data['meeting_time'], config('app.timezone'))
                : null;

            $attendees = ! empty($data['invite_recipients'])
                ? collect($recipients)->flatMap(fn (array $r) => collect([...($r['emails'] ?? []), ...collect($r['representatives'] ?? [])->flatMap(fn ($rep) => $rep['emails'] ?? [])->all()])
                    ->map(fn (string $email) => ['email' => $email, 'name' => $r['name']]))
                    ->unique('email')->values()->all()
                : [];

            $event = app(LetterMeeting::class)->create($matter, $template, $inputs, (int) ($data['meeting_minutes'] ?? 60), $attendees, auth()->id(), $start);
            $meetingLink = (string) $event->online_meeting_url;

            // Every place the template has for it, and {{meeting.link}}.
            foreach ($fields['links'] as $key) {
                $inputs[$key] = $meetingLink;
            }
            $inputs[LetterComposer::MEETING_LINK] = $meetingLink;
            $inputs[LetterComposer::MEETING_START] = $event->start_datetime->format('Y-m-d H:i');
        }

        $date = filled($data['letter_date'] ?? null) ? Carbon::parse($data['letter_date']) : now();
        $letterhead = filled($data['letterhead_id'] ?? null) ? Letterhead::find($data['letterhead_id']) : null;
        $issuer = app(LetterIssuer::class);

        // Separately: the same letter for each recipient alone.
        $groups = ! empty($data['separately']) && count($recipients) > 1
            ? array_map(fn (array $recipient): array => [$recipient], $recipients)
            : [$recipients];

        try {
            $letters = array_map(
                fn (array $group): MatterLetter => $issuer->issue($template, $matter, $group, $inputs, $date, $letterhead, auth()->id(), $data['attention'] ?? null),
                $groups,
            );
        } catch (\Throwable $e) {
            // Not issued: nor the meeting made for it, here or in Outlook (CalendarEventObserver::deleted()).
            if (isset($event)) {
                rescue(fn () => $event->forceDelete(), report: true);
            }

            throw $e;
        }

        // Uses the meeting's link, but no meeting was made: say so.
        if (! isset($meetingLink) && LetterMeeting::usesMeetingLink((string) $template->body)) {
            Notification::make()
                ->warning()
                ->title(__('This letter has :placeholder, but no Teams meeting was created', ['placeholder' => '{'.'{meeting.link}'.'}']))
                ->body(__('Switch on "Create a Teams meeting" when issuing it, or take the placeholder out of the text.'))
                ->persistent()
                ->send();
        }

        // Made, but with nowhere in the letter to show: say so, and how.
        if (isset($meetingLink) && ! str_contains((string) $letters[0]->rendered_html, e($meetingLink))) {
            Notification::make()
                ->warning()
                ->title(__('The Teams meeting was created, but this letter has no place for its link'))
                ->body(__('Add :placeholder to the template\'s text where the link should go. The meeting is in the calendar: :link', [
                    'placeholder' => '{'.'{meeting.link}'.'}',
                    'link' => $meetingLink,
                ]))
                ->persistent()
                ->send();
        }

        return $letters;
    }
}
