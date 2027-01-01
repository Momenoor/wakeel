<?php

namespace App\Filament\Mms\Resources\LetterTemplates\Schemas;

use App\Enums\LetterTemplateCategories;
use App\Enums\MatterCommissiong;
use App\Filament\Forms\Components\RichText;
use App\Filament\Mms\Resources\Matters\Schemas\MinutesRecordForm;
use App\Models\Company;
use App\Models\EmailTemplate;
use App\Models\Letterhead;
use App\Models\LetterItem;
use App\Services\Accounting\BookPlaceholders;
use App\Services\MMS\Letters\LetterComposer;
use App\Support\EditorFonts;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * A letter template: its letterhead, the form filled in when a letter is
 * issued from it (inputs), and its wording with {{placeholders}} — the
 * editor's "merge tags" menu lists every one, the template's own inputs
 * included.
 */
class LetterTemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Template'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label(__('Name'))
                            ->afterStateUpdated(fn ($state, Set $set) => $set('slug', Str::slug((string) $state) ?: Str::random(8)))
                            ->live(onBlur: true)
                            ->required(),
                        TextInput::make('slug')
                            ->label(__('Code'))
                            ->unique(ignoreRecord: true)
                            ->required(),
                        Select::make('category')
                            ->label(__('Category'))
                            ->options(LetterTemplateCategories::class)
                            ->default(LetterTemplateCategories::LETTER)
                            ->live()
                            ->required(),
                        // An invoice's, a credit note's or a receipt's design.
                        Select::make('company_id')
                            ->label(__('Company'))
                            ->options(fn (): array => Company::options())
                            ->placeholder(__('Every company'))
                            ->helperText(__('A company\'s own design comes before the one of every company. Its name, TRN, address, logo, stamp and bank details come from Human Resources → Companies.'))
                            ->visible(self::isBookDesign(...)),
                        Textarea::make('bank_details')
                            ->label(__('Bank details'))
                            ->placeholder(__('Bank, account name, IBAN …'))
                            ->helperText(__('Printed in place of the company\'s own bank details. Empty: the company\'s.'))
                            ->rows(3)
                            ->maxLength(1000)
                            ->visible(self::isBookDesign(...)),
                        Toggle::make('is_default')
                            ->label(__('The usual one'))
                            ->helperText(__('Printed in this one unless another is chosen on the invoice.'))
                            ->inline(false)
                            ->visible(self::isBookDesign(...)),
                        Select::make('locale')
                            ->label(__('Language'))
                            ->options(['ar' => __('Arabic'), 'en' => __('English')])
                            ->default('ar')
                            ->helperText(__('Arabic letters are laid out right to left.'))
                            // The editor turns with it.
                            ->live()
                            ->required(),
                        Select::make('letterhead_id')
                            ->label(__('Letterhead'))
                            ->relationship('letterhead', 'name')
                            ->placeholder(fn (Get $get): string => self::isBookDesign($get) ? __('Plain paper') : __('The default letterhead'))
                            // The editor's page is as wide as its text.
                            ->live()
                            ->preload(),
                        Select::make('letter_font_id')
                            ->label(__('English font'))
                            ->relationship('font', 'name')
                            ->placeholder(__('The standard font'))
                            ->helperText(__('For the PDF. Fonts are added under Settings → Templates → Fonts; Word documents use the font set there.'))
                            // The editor writes in it too.
                            ->live()
                            ->preload(),
                        Select::make('arabic_font_id')
                            ->label(__('Arabic font'))
                            ->relationship('arabicFont', 'name')
                            ->placeholder(__('As the English font, if it has Arabic letters; otherwise the standard one'))
                            ->live()
                            ->preload(),
                        Select::make('recipients_layout')
                            ->label(__('Recipients layout'))
                            ->options(['formal' => __('Formal — honorific at the end of the line, "بوكالة" for the lawyer, emails and phones on one line each')])
                            ->placeholder(__('Standard lines'))
                            ->helperText(__('How {{recipients}} addresses those the letter is for.'))
                            ->hidden(self::isBookDesign(...))
                            ->live(),
                        Textarea::make('recipients_format.lines')
                            ->label(__('Recipients lines'))
                            ->placeholder(fn (Get $get) => LetterComposer::recipientsFormat($get('locale') !== 'en'))
                            ->helperText(__('One line each; leave empty for the standard lines. Placeholders: :list. A | puts the rest of the line at the far end; a part between << >> shows only when its placeholder is filled; a line whose placeholder is empty is left out.', ['list' => '{{recipient.title}} {{recipient.name}} {{recipient.role}} {{recipient.suffix}} {{recipient.group_title}} {{recipient.group_suffix}} {{representative.label}} {{representative.title}} {{representative.name}} {{representative.suffix}} {{emails}} {{phones}}']))
                            ->rows(5)
                            ->columnSpanFull()
                            ->extraInputAttributes(['dir' => 'auto'])
                            ->visible(fn (Get $get) => $get('recipients_layout') === 'formal'),
                        TextInput::make('recipients_format.email_separator')
                            ->label(__('Between emails'))
                            ->placeholder(' – ')
                            ->visible(fn (Get $get) => $get('recipients_layout') === 'formal'),
                        TextInput::make('recipients_format.phone_separator')
                            ->label(__('Between phones'))
                            ->placeholder(' - ')
                            ->visible(fn (Get $get) => $get('recipients_layout') === 'formal'),
                        Select::make('email_template_id')
                            ->label(__('Covering email'))
                            ->relationship('emailTemplate', 'name', fn ($query) => $query->where('is_active', true)->where('purpose', EmailTemplate::LETTER))
                            ->placeholder(__('The default covering email'))
                            ->helperText(__('Chosen when a letter from this template is sent by email; can be changed when sending.'))
                            ->hidden(self::isBookDesign(...))
                            ->preload(),
                        Textarea::make('sms_template')
                            ->label(__('SMS text'))
                            ->helperText(__('The SMS that goes with a letter of this template when an assistant asks for it to be sent by SMS: shown to whoever sends it, to copy. The letter\'s placeholders work here, e.g. {{company.name}}, {{reference}}, {{subject}}, {{matter.number}}, {{matter.year}}. Leave empty for a line naming the letter.'))
                            ->rows(3)
                            ->extraInputAttributes(['dir' => 'auto'])
                            ->hidden(self::isBookDesign(...))
                            ->visible(fn (Get $get) => ($get('category') instanceof LetterTemplateCategories ? $get('category') : LetterTemplateCategories::tryFrom((string) $get('category'))) !== LetterTemplateCategories::MINUTES)
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label(__('Active'))
                            ->default(true)
                            ->inline(false),
                        // Committee or individual matters; none: both.
                        Select::make('commissioning')
                            ->label(__('For matters'))
                            ->options(MatterCommissiong::class)
                            ->placeholder(__('Committee and individual'))
                            ->helperText(__('Issuing a letter on a matter offers this template only for matters given to a committee, or only to one expert. Leave empty to offer it for both.'))
                            ->hidden(self::isBookDesign(...)),
                        // The matter types are set from the matter type (Settings › Matter types).
                        Select::make('courts')
                            ->label(__('Courts'))
                            ->relationship('courts', 'name')
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->placeholder(__('All courts'))
                            ->helperText(__('Issuing a letter on a matter offers only the templates for its court too. Leave empty to offer this one at every court.'))
                            ->hidden(self::isBookDesign(...))
                            ->columnSpanFull(),
                        // Picking one of these entities on a letter picks this template.
                        Select::make('entities')
                            ->label(__('External entities'))
                            ->relationship('entities', 'name', fn ($query) => $query->withRole('external'))
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->helperText(__('Written to these entities (parties of the role "External entity"): adding one to a letter picks this template.'))
                            ->hidden(self::isBookDesign(...))
                            ->visible(fn (Get $get) => ($get('category') instanceof LetterTemplateCategories ? $get('category') : LetterTemplateCategories::tryFrom((string) $get('category'))) !== LetterTemplateCategories::MINUTES)
                            ->columnSpanFull(),
                        TextInput::make('subject')
                            ->label(fn (Get $get): string => self::isBookDesign($get) ? __('Title of the PDF') : __('Subject'))
                            ->required()
                            ->columnSpanFull()
                            ->helperText(fn (Get $get): ?string => self::isBookDesign($get) ? null : __('Placeholders work here too, e.g. الدعوى رقم {{matter.number}} لسنة {{matter.year}}. Use {{subject}} in the letter to repeat it.')),
                    ]),

                Section::make(__('What to fill in when issuing'))
                    ->hidden(self::isBookDesign(...))
                    ->description(__('Each field appears in the form when a letter is issued from this template, and fills {{input.KEY}} in the letter.'))
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        Repeater::make('inputs')
                            ->label(__('Fields'))->hiddenLabel()
                            ->addActionLabel(__('Add field'))
                            ->reorderable()
                            ->collapsible()
                            ->itemLabel(fn (array $state) => ($state['label'] ?? '').(filled($state['key'] ?? null) ? ' — {{input.'.$state['key'].'}}' : ''))
                            ->live(onBlur: true)
                            ->columns(4)
                            ->schema([
                                TextInput::make('label')
                                    ->label(__('Label'))
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, Get $get, Set $set) {
                                        if (blank($get('key'))) {
                                            $set('key', Str::slug(Str::ascii((string) $state), '_') ?: 'field_'.Str::lower(Str::random(4)));
                                        }
                                    }),
                                TextInput::make('key')
                                    ->label(__('Key'))
                                    ->required()
                                    ->alphaDash()
                                    // The editor's placeholder menu follows it.
                                    ->live(onBlur: true)
                                    ->helperText(__('Used as {{input.KEY}}')),
                                Select::make('type')
                                    ->label(__('Type'))
                                    ->options([
                                        'text' => __('Text'),
                                        'textarea' => __('Long text'),
                                        'richtext' => __('Formatted text (editor)'),
                                        'date' => __('Date'),
                                        'time' => __('Time'),
                                        'url' => __('Link'),
                                        'number' => __('Number'),
                                        'select' => __('Choice'),
                                        'toggle' => __('On / off switch'),
                                        'items' => __('Items from the library'),
                                    ])
                                    ->default('text')
                                    ->required()
                                    ->live(),
                                Toggle::make('required')
                                    ->label(__('Required'))
                                    ->inline(false),
                                // Minutes: which step of Record the meeting it shows in.
                                Select::make('step')
                                    ->label(__('Shows in step'))
                                    ->options([
                                        1 => __('1 — with the attendees'),
                                        2 => __('2 — with the questions'),
                                        3 => __('3 — with the closing'),
                                    ])
                                    ->default(MinutesRecordForm::DEFAULT_STEP)
                                    ->placeholder(__('3 — with the closing'))
                                    ->visible(fn (Get $get) => self::isMinutes($get('../../category')) && $get('type') !== 'items'),
                                TagsInput::make('options')
                                    ->label(__('Choices'))
                                    ->visible(fn (Get $get) => $get('type') === 'select')
                                    ->columnSpanFull(),
                                Select::make('group')
                                    ->label(__('Item group'))
                                    ->options(fn () => array_combine(LetterItem::groups(), LetterItem::groups()) ?: [])
                                    ->searchable()
                                    ->helperText(__('The library group to tick items from.'))
                                    ->visible(fn (Get $get) => $get('type') === 'items')
                                    ->columnSpan(2),
                                TextInput::make('heading')
                                    ->label(__('Heading above the list'))
                                    ->placeholder('من الطالبة (المدعي):')
                                    ->visible(fn (Get $get) => $get('type') === 'items')
                                    ->columnSpan(2),
                            ]),
                    ]),

                // Minutes: the wording their opening and closing start from,
                // completed while recording the meeting.
                Section::make(__('Opening and closing'))
                    ->description(__('Put {{minutes.opening}} and {{minutes.closing}} where they belong in the wording below; this is the text they start from when the meeting is recorded, where it can be changed. Placeholders and <<…>> parts work here — e.g. << at {{minutes.end_time}}>>, the time the minutes are finalised.').' '.__('A choice by count: {{if minutes.attendees.count > 1 ? الحاضرين : الحاضر}} — or count(any.tag), with =, !=, >, <, >=, <=.'))
                    ->columnSpanFull()
                    ->visible(fn (Get $get) => self::isMinutes($get('category')))
                    ->schema([
                        Textarea::make('minutes_opening')
                            ->label(__('Opening paragraph'))
                            ->rows(3),
                        Textarea::make('minutes_closing')
                            ->label(__('Closing paragraph'))
                            ->rows(4),
                    ]),

                // Minutes: how {{minutes.attendees}} lays out who attended.
                Section::make(__('Attendees list'))
                    ->description(__('How {{minutes.attendees}} shows those who attended.'))
                    ->columnSpanFull()
                    ->columns(2)
                    ->visible(fn (Get $get) => self::isMinutes($get('category')))
                    ->schema([
                        Radio::make('minutes_attendees.layout')
                            ->label(__('Layout'))
                            ->options([
                                'grouped' => __('Grouped by party, under each capacity'),
                                'list' => __('One numbered list'),
                                'table' => __('A table'),
                            ])
                            ->default('grouped')
                            ->live(),
                        Textarea::make('minutes_attendees.line')
                            ->label(__('Each attendee'))
                            ->placeholder(fn (Get $get) => LetterComposer::attendeeSettings([], $get('locale') !== 'en')['line'])
                            ->helperText(__('Leave empty for the standard line. Placeholders: :list. A part between << >> shows only when its placeholder is filled.', ['list' => '{{attendee.title}} {{attendee.name}} {{attendee.capacity}} {{attendee.group}} {{attendee.party}} {{attendee.id_number}} {{attendee.phone}} {{attendee.number}}']))
                            ->rows(2)
                            ->live(onBlur: true)
                            ->extraInputAttributes(['dir' => 'auto'])
                            ->visible(fn (Get $get) => ($get('minutes_attendees.layout') ?? 'grouped') !== 'table'),
                        TextInput::make('minutes_attendees.heading')
                            ->label(__('Capacity heading'))
                            ->placeholder('{{attendee.capacity}}:')
                            ->helperText(__('{{attendee.capacity}}: each one\'s own capacity (a heading for the party, one for its agent). {{attendee.group}}: the capacity of the party they are or stand for (المدعي), {{attendee.party}}: its name — with these, a party and whoever stands for it come under one heading.'))
                            ->live(onBlur: true)
                            ->extraInputAttributes(['dir' => 'auto'])
                            ->visible(fn (Get $get) => ($get('minutes_attendees.layout') ?? 'grouped') === 'grouped'),
                        CheckboxList::make('minutes_attendees.columns')
                            ->label(__('Columns'))
                            ->options(fn (Get $get) => LetterComposer::attendeeColumns($get('locale') !== 'en'))
                            ->default(['number', 'name', 'capacity', 'id_number', 'signature'])
                            ->columns(3)
                            ->live()
                            ->visible(fn (Get $get) => $get('minutes_attendees.layout') === 'table'),
                        Placeholder::make('attendees_preview')
                            ->label(__('Preview'))
                            ->columnSpanFull()
                            // In the letter's fonts, as the minutes are written.
                            ->content(fn (Get $get) => new HtmlString('<style>'.EditorFonts::make([$get('letter_font_id'), $get('arabic_font_id')])->letterCss('.wk-attendees-preview').'</style>'
                                .'<div class="wk-attendees-preview" dir="'.($get('locale') === 'en' ? 'ltr' : 'rtl').'" style="font-size: .9rem;">'
                                .LetterComposer::attendeesHtml(self::sampleAttendees($get('locale') !== 'en'), (array) ($get('minutes_attendees') ?? []), $get('locale') !== 'en')
                                .'</div>')),
                    ]),

                Section::make(__('Letter'))
                    ->columnSpanFull()
                    ->schema([
                        // Laid out as the letter's page, in its fonts and
                        // direction; the placeholder menu follows the fields
                        // added, renamed or removed above.
                        RichText::make('body')
                            ->label(__('Letter'))->hiddenLabel()
                            ->required()
                            ->document()
                            ->placeholders(fn (Get $get) => LetterComposer::catalog(null, $get('inputs') ?? [], $get('category')))
                            ->signatureBlocks(fn (Get $get): bool => ! self::isBookDesign($get))
                            ->contentDirection(fn (Get $get) => $get('locale') === 'en' ? 'ltr' : 'rtl')
                            ->letterFonts(fn (Get $get) => [$get('letter_font_id'), $get('arabic_font_id')]),

                        TextEntry::make('design_help')
                            ->hiddenLabel()
                            ->visible(self::isBookDesign(...))
                            ->state(fn (Get $get): string => ($design = LetterTemplateCategories::bookDesign($get('category'))) ? BookPlaceholders::help($design).' '.__('A part between << and >> is printed only when its placeholders are filled. A tax invoice is to keep the words "Tax Invoice", both TRNs, the number and date, and the VAT in dirhams.') : ''),
                        TextEntry::make('placeholder_help')
                            ->hiddenLabel()
                            ->hidden(self::isBookDesign(...))
                            ->state(new HtmlString(e(__('Insert placeholders from the { } menu, or type them: {{recipients}} puts the addressee block (put it alone on its own line), {{input.KEY}} what was filled in, {{input.KEY.day}} a date\'s weekday, {{signature}} and {{stamp}} the letterhead\'s images. The blocks menu has a ready signature block: the expert\'s name with the signature and stamp, placed where you drop it. Write a part between << and >> (or [[ and ]]) to print it only when its placeholders are filled — e.g. <<The meeting is at {{meeting.time}}.>>')))),
                        // Minutes laid out as a form: ticks and dots that follow the meeting.
                        TextEntry::make('marks_help')
                            ->hiddenLabel()
                            ->visible(fn (Get $get) => self::isMinutes($get('category')))
                            ->state(new HtmlString(e(__('Minutes as a form: {{box minutes.attendees.claimant.count > 0}} draws a check box, ticked when someone on the claimant\'s side attended (.defendant, .interpreter, .others the same; {{minutes.absentees.…}} for who was absent), and {{minutes.attendees.claimant}} their names with commas. {{minutes.absentees.parties}} names the main parties absent with their capacities (never their representatives; one that came itself or through any of its representatives is not absent) and {{minutes.absentees.parties.count}} how many. {{radio input.meeting_type = "عن بعد"}} draws a radio button, selected when the Choice field "meeting_type" has that value. {{matter.expertise}} is the experts\' areas of expertise, with commas.')))),
                    ]),
            ]);
    }

    /**
     * Who attended, made up — for the attendees list's preview.
     *
     * @return list<array<string, mixed>>
     */
    private static function sampleAttendees(bool $arabic): array
    {
        return $arabic
            ? [
                ['present' => true, 'title' => 'السيد/', 'name' => 'أحمد علي', 'capacity' => 'المدعي', 'id_number' => '784-1990-1234567-1', 'phone' => '0501234567', 'party_id' => -1],
                ['present' => true, 'title' => '', 'name' => 'شركة المثال', 'capacity' => 'المدعى عليها', 'id_number' => '', 'phone' => '', 'party_id' => -2],
                ['present' => true, 'title' => 'الأستاذ/', 'name' => 'محمد حسن', 'capacity' => 'وكيل المدعي', 'id_number' => '', 'phone' => '0559876543', 'party_id' => -3, 'represents' => -1],
            ]
            : [
                ['present' => true, 'title' => 'Mr.', 'name' => 'Ahmed Ali', 'capacity' => 'Plaintiff', 'id_number' => '784-1990-1234567-1', 'phone' => '0501234567', 'party_id' => -1],
                ['present' => true, 'title' => '', 'name' => 'Example LLC', 'capacity' => 'Defendant', 'id_number' => '', 'phone' => '', 'party_id' => -2],
                ['present' => true, 'title' => 'Mr.', 'name' => 'Mohamed Hassan', 'capacity' => 'Plaintiff\'s lawyer', 'id_number' => '', 'phone' => '0559876543', 'party_id' => -3, 'represents' => -1],
            ];
    }

    private static function isBookDesign(Get $get): bool
    {
        return LetterTemplateCategories::bookDesign($get('category')) !== null;
    }

    private static function isMinutes(mixed $category): bool
    {
        return ($category instanceof LetterTemplateCategories ? $category->value : $category) === LetterTemplateCategories::MINUTES->value;
    }
}
