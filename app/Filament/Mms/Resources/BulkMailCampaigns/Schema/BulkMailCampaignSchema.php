<?php

namespace App\Filament\Mms\Resources\BulkMailCampaigns\Schema;

use App\Enums\BulkMailCampaignStatus;
use App\Filament\Forms\Components\RichText;
use App\Filament\Support\EmailSendFields;
use App\Filament\Support\EmailTags;
use App\Models\BulkMailCampaign;
use App\Models\MailSender;
use App\Models\Matter;
use App\Services\MMS\MatterCreditors;
use App\Services\MMS\SenderMailer;
use App\Services\Placeholders\ExpertPlaceholders;
use App\Services\Placeholders\MatterPlaceholders;
use App\Support\Addresses;
use App\Support\CompanyContact;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class BulkMailCampaignSchema
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('bulk_mail.sections.details'))
                ->schema([
                    TextInput::make('name')
                        ->label(__('bulk_mail.fields.name'))
                        ->required(),
                    TextInput::make('subject')
                        ->label(__('bulk_mail.fields.subject'))
                        ->required()
                        ->hint(__('bulk_mail.hints.subject')),
                    // The placeholder menu: the recipient's fields, the keys
                    // defined below, the imported columns and, with a matter
                    // chosen, its details — following them as they change.
                    RichText::make('body')
                        ->label(__('bulk_mail.fields.body'))
                        ->required()
                        ->hint(__('bulk_mail.hints.body'))
                        ->email()
                        ->placeholders(fn ($get, ?BulkMailCampaign $record) => self::mergeTags($get, $record))
                        ->contentDirection('auto')
                        ->columnSpanFull(),

                    Select::make('from_sender_key')
                        ->label(__('bulk_mail.fields.from_sender'))
                        ->options(fn () => SenderMailer::options())
                        // A new campaign starts from the default mailbox (Settings).
                        ->default(fn (): ?string => EmailSendFields::defaultSender())
                        ->required()
                        ->live(),

                    TextEntry::make('sender_signature')
                        ->label(__('bulk_mail.fields.signature_preview'))
                        ->state(fn ($get) => new HtmlString(MailSender::previewCss().'<div class="wk-mail">'.(string) (SenderMailer::all()[$get('from_sender_key')]['signature'] ?? '').'</div>'))
                        ->visible(fn ($get) => filled($get('from_sender_key'))),
                ])->columns(2),

            Section::make(__('bulk_mail.sections.recipients'))
                ->schema([
                    // The matter's assistants are copied in once it is chosen (below) — still theirs to remove.
                    EmailTags::make('cc_emails')
                        ->label(__('bulk_mail.fields.cc_emails'))
                        ->placeholder('email@example.com')
                        ->helperText(__('The matter\'s assistants are put here when it is chosen; remove any you don\'t want. Several pasted at once, separated by ; , or spaces, are each added.')),
                    EmailTags::make('bcc_emails')
                        ->label(__('bulk_mail.fields.bcc_emails'))
                        ->placeholder('email@example.com'),
                ])->columns(2),

            Section::make(__('bulk_mail.sections.placeholders'))
                ->schema([
                    // Optional: a campaign about one matter gets all its
                    // details as {{matter.*}} placeholders; left empty, it's
                    // a general mailing without them.
                    Select::make('matter_id')
                        ->label(__('Matter'))
                        ->relationship('matter', 'number', fn ($query) => $query->with('court')->latest('year')->latest('number'))
                        ->getOptionLabelFromRecordUsing(fn (Matter $matter) => $matter->reference.($matter->court ? ' — '.$matter->court->name : ''))
                        ->searchable(['number', 'year'])
                        ->nullable()
                        ->live()
                        ->afterStateUpdated(fn ($state, $old, $get, $set) => $set('cc_emails', self::ccWithAssistants(
                            (array) ($get('cc_emails') ?? []),
                            filled($old) ? Matter::find($old) : null,
                            filled($state) ? Matter::find($state) : null,
                        )))
                        ->helperText(__('Leave empty for a general mail not related to a matter.')),

                    // The notice to those who may be the matter's creditors: saved with its other first mails.
                    Toggle::make('first_mail')
                        ->label(__('First mail to creditors'))
                        ->helperText(__('Each email of this campaign is saved with the matter\'s other first mails to creditors (Settings → OneDrive Folders), named as set there, and its day is the first email sent to whom it went to (the Contacts tab). Those who answer and are made creditors have their emails after it in their own folders.'))
                        ->visible(fn ($get): bool => filled($get('matter_id')) && ($matter = Matter::find($get('matter_id'))) && MatterCreditors::kept($matter)),

                    TextEntry::make('available_placeholders')
                        ->label(__('Available placeholders'))
                        ->state(fn ($get, ?BulkMailCampaign $record) => self::placeholderGuide(
                            filled($get('matter_id')) ? Matter::find($get('matter_id')) : null,
                            $record,
                        )),

                    TagsInput::make('placeholders')
                        ->label(__('bulk_mail.fields.placeholders'))
                        ->hint(__('bulk_mail.hints.placeholders'))
                        ->live(),
                ]),

            Section::make(__('bulk_mail.sections.attachment'))
                ->schema([
                    Toggle::make('has_attachment')
                        ->label(__('bulk_mail.fields.has_attachment'))
                        ->live(),
                    FileUpload::make('attachment_path')
                        ->label(__('bulk_mail.fields.attachment'))
                        ->disk('public')
                        ->multiple()
                        ->previewable()
                        ->downloadable()
                        ->directory('mail_attachments')
                        // Sent, listed and downloaded under its own name, not the one it is kept under.
                        ->storeFileNamesIn('attachment_names')
                        ->acceptedFileTypes(['application/pdf', 'image/*', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])
                        ->maxSize(10240)
                        ->visible(fn ($get) => $get('has_attachment')),
                ]),

            Section::make(__('bulk_mail.sections.schedule'))
                ->schema([
                    TextInput::make('daily_send_limit')
                        ->label(__('bulk_mail.fields.daily_limit'))
                        ->numeric()
                        ->default(50)
                        ->required(),
                    DateTimePicker::make('scheduled_at')
                        ->label(__('bulk_mail.fields.scheduled_at'))
                        ->hint(__('bulk_mail.hints.scheduled_at')),
                    Select::make('status')
                        ->label(__('bulk_mail.fields.status'))
                        ->options(BulkMailCampaignStatus::class)
                        // Paused by the system itself: why (its mailbox deactivated or deleted).
                        ->helperText(fn (?BulkMailCampaign $record): ?string => $record?->pausedReasonLabel())
                        ->required()
                        ->default(BulkMailCampaignStatus::Draft),
                ])->columns(3),
        ]);
    }

    /**
     * The campaign's CC once its matter is chosen or changed: the assistants of the matter it was on taken
     * out, those of the matter now chosen put in (each once) — whatever else is there kept.
     *
     * @param  list<string>  $cc
     * @return list<string>
     */
    public static function ccWithAssistants(array $cc, ?Matter $was, ?Matter $now): array
    {
        $cc = Addresses::without(Addresses::split($cc), $was?->assistantEmails() ?? []);

        return Addresses::split([...$cc, ...($now?->assistantEmails() ?? [])]);
    }

    /**
     * The editor's placeholder menu, key => label.
     *
     * @return array<string, string>
     */
    public static function mergeTags(callable $get, ?BulkMailCampaign $campaign): array
    {
        $tags = [
            'name' => __('Recipient name'),
            'email' => __('Recipient email'),
        ];

        foreach (array_filter((array) ($get('placeholders') ?? []), 'filled') as $key) {
            $tags[(string) $key] ??= (string) $key;
        }

        $imported = static::importedPlaceholders($campaign);

        foreach ($imported as $key) {
            $tags[(string) $key] ??= (string) $key;
        }

        $matter = filled($get('matter_id')) ? Matter::find($get('matter_id')) : null;

        if ($matter) {
            $tags += MatterPlaceholders::catalog();

            foreach (array_keys(MatterPlaceholders::values($matter)) as $key) {
                $tags[$key] ??= str_replace('matter.custom.', '', $key);
            }
        }

        // The office's own details, in any campaign.
        return $tags + CompanyContact::catalog();
    }

    /**
     * What can go in {{…}}: the recipient's own fields, the columns their
     * import brought in, and — with a matter chosen — every matter
     * placeholder next to its value for that matter.
     */
    /**
     * The columns the campaign's imported file brought in — read once per
     * request (each editor and the guide asked for them).
     *
     * @return Collection<int, string>
     */
    private static function importedPlaceholders(?BulkMailCampaign $campaign): Collection
    {
        if (! $campaign) {
            return collect();
        }

        $key = 'bulk_mail_placeholders_'.$campaign->getKey();

        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, collect($campaign->recipients()->whereNotNull('placeholders')->limit(50)->pluck('placeholders'))
                ->flatMap(fn ($placeholders) => array_keys((array) $placeholders))
                ->unique()
                ->values());
        }

        return request()->attributes->get($key);
    }

    private static function placeholderGuide(?Matter $matter, ?BulkMailCampaign $campaign): HtmlString
    {
        $code = fn (string $key): string => '<code style="font-size:0.8em;padding:1px 4px;border-radius:4px;background:rgba(127,127,127,0.15)" dir="ltr">{{'.e($key).'}}</code>';
        $row = fn (string $key, string $label): string => '<div style="display:flex;gap:8px;align-items:baseline;padding:2px 0">'.$code($key).'<span style="opacity:0.75">'.e($label).'</span></div>';

        $html = '<div style="font-weight:600;margin-bottom:4px">'.e(__('Recipient')).'</div>';
        $html .= $row('name', __('Recipient name')).$row('email', __('Recipient email'));

        $imported = static::importedPlaceholders($campaign);

        foreach ($imported as $key) {
            $html .= $row($key, __('From the imported file'));
        }

        $html .= '<div style="opacity:0.75;margin-top:4px">'.e(__('Any other column in the imported Excel file becomes a placeholder too — "Claim Amount" fills {{claim_amount}}.')).'</div>';

        if (! $matter) {
            return new HtmlString($html.'<div style="margin-top:10px;opacity:0.75">'.e(__('Choose a matter to add its details as placeholders.')).'</div>');
        }

        $values = MatterPlaceholders::values($matter);
        $html .= '<div style="font-weight:600;margin:10px 0 4px">'.e(__('Matter')).' '.e($matter->reference).'</div>';

        foreach ([...MatterPlaceholders::catalog(), ...array_fill_keys(array_keys(array_diff_key($values, MatterPlaceholders::catalog())), __('Custom field'))] as $key => $label) {
            $value = $values[$key] ?? '';
            $html .= $row($key, $label.': '.($value !== '' ? $value : '—'));
        }

        // Each main expert's details, between {{each matter.main_experts}} and {{/each}}.
        $html .= '<div style="font-weight:600;margin:10px 0 4px">'.e(__('Main experts')).' — '.$code('each matter.main_experts').' … '.$code('/each').'</div>';

        foreach (['item.number' => '#', 'item.name' => __('Name'), ...collect(ExpertPlaceholders::itemCatalog())->mapWithKeys(fn (string $label, string $field) => ['item.'.$field => $label])->all()] as $key => $label) {
            $html .= $row($key, $label);
        }

        return new HtmlString($html);
    }
}
