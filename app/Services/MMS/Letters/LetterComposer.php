<?php

namespace App\Services\MMS\Letters;

use App\Enums\LetterTemplateCategories;
use App\Models\Letterhead;
use App\Models\LetterItem;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\Type;
use App\Services\Accounting\BookPlaceholders;
use App\Services\MMS\EmployeePlaceholders;
use App\Services\MMS\Letters\Blocks\SignatureBlock;
use App\Services\Placeholders\ExpertPlaceholders;
use App\Services\Placeholders\MatterPlaceholders;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Support\CompanyContact;
use App\Support\Dates;
use App\Support\EditorHtml;
use App\Support\Honorific;
use App\Support\RichHtml;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Turns a template, a matter, the chosen recipients and the filled-in
 * inputs into the letter's HTML — the same {{placeholders}} as bulk mail
 * ({{matter.*}}), plus the letter's own:
 *
 *   {{reference}}, {{date}}, {{subject}}
 *   {{recipients}}           the addressee block, every chosen party
 *   {{input.KEY}}            what was typed in the template's form
 *   {{input.KEY.day}}        a date input's weekday (الأربعاء)
 *   {{input.KEY}} (items)    the ticked library items as a numbered list
 *   {{signature}}, {{stamp}} the letterhead's images
 *
 * Arabic templates (locale ar) get Arabic wording: "السادة/ … المحترمين",
 * weekdays, and صباحاً/مساءً for times.
 */
class LetterComposer
{
    /** Placeholders whose value is a block of HTML, not text. */
    private const BLOCKS = ['recipients', 'signature', 'stamp', 'minutes.attendees', 'minutes.qa', 'minutes.signatures', 'minutes.opening', 'minutes.closing'];

    /** {{minutes.signatures}}: in a letterhead text box (every page), drawn as its table. */
    public const SIGNATURES = 'minutes.signatures';

    /** The cell of an attendee's line to sign on, under their name (signaturesHtml()). */
    private const SIGNATURE_LINE_STYLE = 'height: 13mm; padding: 0 2mm 2.5mm 2mm; vertical-align: bottom;';

    /** Where a letter keeps the Teams meeting made when it was issued ({{meeting.link}}). */
    public const MEETING_LINK = '__meeting_link';

    /** …and when it is ({{meeting.date}}, {{meeting.day}}, {{meeting.time}}). */
    public const MEETING_START = '__meeting_start';

    /** A meeting's minutes ({{minutes.number}}, {{minutes.attendees}}, {{minutes.qa}}): {number, attendees, items}. */
    public const MINUTES = '__minutes';

    /** Without the signature and stamp (the pictures, and the signature blocks): for a letter that is the email itself, which carries the mailbox's own signature. */
    public bool $withoutSignature = false;

    public function __construct(
        public LetterTemplate $template,
        // None for a letter of no matter: an employee's certificate (its values in $extra).
        public ?Matter $matter,
        /** @var array<string, mixed> */
        public array $inputs = [],
        /** @var list<array{name: string, role: ?string, emails: list<string>}> */
        public array $recipients = [],
        public ?string $reference = null,
        public ?CarbonInterface $date = null,
        public ?Letterhead $letterhead = null,
        // Printed under the addressees: "لعناية السيد/ … المحترم".
        public ?string $attention = null,
        /** @var array<string, string> more placeholders' values ({{employee.*}}, {{request.*}} — EmployeePlaceholders) */
        public array $extra = [],
    ) {
        $this->date ??= now();
        $this->letterhead ??= $template->letterhead ?? Letterhead::default() ?? Letterhead::fallback();
    }

    public function isArabic(): bool
    {
        return $this->template->locale === 'ar';
    }

    /**
     * Everyone on the matter a letter can be addressed to: each party (with
     * its representatives, who go with it), and each representative on
     * their own ("وكيل المدعي"), with their emails. Keyed by the
     * matter_party row id.
     *
     * @return array<int, array{name: string, role: ?string, emails: list<string>, party_id: int|null, representatives: list<array{name: string, emails: list<string>, party_id: int|null}>, of: int|null}>
     */
    public static function candidates(Matter $matter, bool $arabic = true): array
    {
        $matter->loadMissing(['matterParties.party', 'type']);
        $rows = $matter->matterParties;
        $top = $rows->filter(fn (MatterParty $mp) => empty($mp->parent_id) && $mp->role === 'party');

        $candidates = [];
        foreach ($top as $mp) {
            $label = self::typeLabel($mp->type, $arabic, $matter->type);
            // An attendee kept under the party they attended for is no representative.
            $representatives = $rows->filter(fn (MatterParty $rep) => (int) $rep->parent_id === (int) $mp->id && $rep->role !== 'attendee');

            $candidates[$mp->id] = [
                ...self::candidate($mp, $label, $arabic),
                'representatives' => $representatives->map(fn (MatterParty $rep) => Arr::except(self::candidate($rep, null, $arabic), ['role', 'representatives', 'of']))->values()->all(),
            ];

            foreach ($representatives as $rep) {
                $candidates[$rep->id] = [
                    ...self::candidate($rep, $label ? ($arabic ? 'وكيل '.$label : $label."'s representative") : null, $arabic),
                    // Whose representative: ticked with their party, they're not added twice.
                    'of' => $mp->id,
                ];
            }
        }

        return $candidates;
    }

    /**
     * @return array{name: string, role: ?string, emails: list<string>, party_id: int|null, representatives: list<array<string, mixed>>}
     */
    private static function candidate(MatterParty $mp, ?string $role, bool $arabic): array
    {
        $emails = $mp->party?->email ?? [];
        $phones = $mp->party?->phone ?? [];

        return [
            // In an English letter, the English name when there is one.
            'name' => (string) $mp->party?->nameIn($arabic),
            'role' => $role,
            'emails' => array_values(array_filter(is_array($emails) ? $emails : [$emails])),
            'phones' => array_values(array_filter(is_array($phones) ? $phones : [$phones], 'filled')),
            'party_id' => $mp->party_id,
            'representatives' => [],
            'of' => null,
        ];
    }

    /**
     * A side's name: as the matter's type calls it (المتنازع, الطاعن …),
     * otherwise the usual one.
     */
    public static function typeLabel(?string $type, bool $arabic, ?Type $matterType = null): ?string
    {
        if ($arabic && ($own = $matterType?->capacity($type))) {
            return $own;
        }

        return match ($type) {
            'plaintiff' => $arabic ? 'المدعي' : 'Plaintiff',
            'defendant' => $arabic ? 'المدعى عليه' : 'Defendant',
            'implicate-litigant' => $arabic ? 'الخصم المدخل' : 'Implicated litigant',
            default => $type,
        };
    }

    /**
     * Every placeholder's value — text, or HTML for the blocks.
     *
     * @return array<string, string>
     */
    public function values(): array
    {
        $values = [
            // The office's name and address in the letter's language.
            ...CompanyContact::values($this->isArabic()),
            ...($this->matter ? MatterPlaceholders::values($this->matter) : []),
            'reference' => (string) $this->reference,
            'date' => $this->date->format(Dates::dateFormat()),
            'subject' => '',
            'recipients' => $this->recipientsHtml(),
            'signature' => $this->withoutSignature ? '' : $this->imageHtml($this->letterhead?->file($this->letterhead?->signature_image), (float) ($this->letterhead?->signature_height ?: 45)),
            'stamp' => $this->withoutSignature ? '' : $this->imageHtml($this->letterhead?->file($this->letterhead?->stamp_image), (float) ($this->letterhead?->stamp_height ?: 40)),
        ];

        foreach ($this->template->inputs ?? [] as $input) {
            $key = 'input.'.($input['key'] ?? '');
            $value = $this->inputs[$input['key'] ?? ''] ?? null;

            foreach ($this->formatInput($input, $value) as $suffix => $formatted) {
                $values[$key.$suffix] = $formatted;
            }
        }

        // A letter of no matter (an employee's certificate): its own values, nothing of a matter or a meeting.
        if ($this->matter === null) {
            $values = [...$values, ...$this->extra];
            $values['subject'] = PlaceholderRenderer::apply((string) $this->template->subject, $values);

            return $values;
        }

        // The experts' areas of expertise, in the letter's own language.
        $values['matter.expertise'] = ExpertPlaceholders::expertise(
            $this->matter->loadMissing('matterParties.party')->matterParties->filter(fn (MatterParty $mp) => empty($mp->parent_id) && $mp->role === 'expert' && $mp->type !== 'assistant'),
            $this->isArabic(),
        );

        // The Teams meeting made when the letter was issued: in any template.
        // None made: nothing there, not "{{meeting.link}}" (the issuer says so).
        if (filled($meeting = $this->inputs[self::MEETING_LINK] ?? null)) {
            ['' => $values['meeting.link'], '.url' => $values['meeting.link.url']] = $this->link((string) $meeting);
        } else {
            $values['meeting.link'] = $values['meeting.link.url'] = '';
        }

        // When it is, as the template's own date and time fields show them.
        $start = filled($this->inputs[self::MEETING_START] ?? null) ? Carbon::parse($this->inputs[self::MEETING_START]) : null;
        $values['meeting.date'] = $start ? $start->format(Dates::dateFormat()) : '';
        $values['meeting.day'] = $start ? $start->copy()->locale($this->isArabic() ? 'ar' : 'en')->translatedFormat('l') : '';
        $values['meeting.time'] = $start ? $this->time($start->format('H:i')) : '';

        // A meeting's minutes: its number, who attended, the questions and answers.
        $minutes = (array) ($this->inputs[self::MINUTES] ?? []);
        $values['minutes.number'] = (string) ($minutes['number'] ?? '');
        // The assistants introduced: the external experts' assistants put on the attendees too, beside the experts' own.
        if ($minutes !== []) {
            $values = [...$values, ...MatterPlaceholders::assistantValues(MinutesService::assistantNames($this->matter, (array) ($minutes['attendees'] ?? [])))];
        }
        // The external experts' assistants are introduced ({{matter.assistants.introduction}}), not listed among the attendees.
        $listed = array_values(array_filter((array) ($minutes['attendees'] ?? []), fn ($a): bool => ! is_array($a) || ($a['as'] ?? null) !== MinutesService::EXTERNAL_ASSISTANT));
        $values['minutes.attendees'] = self::attendeesHtml($listed, (array) ($this->template->minutes_attendees ?? []), $this->isArabic(), self::attendeeParties($this->matter, $this->isArabic()));
        // How many attended — {{if minutes.attendees.count > 1 ? الحاضرين : الحاضر}}.
        $values['minutes.attendees.count'] = (string) collect($listed)
            ->filter(fn ($a) => is_array($a) && ! empty($a['present']) && filled($a['name'] ?? null))
            ->count();
        $values = [...$values, ...$this->attendanceValues($listed)];
        $values['minutes.qa'] = $this->questionsHtml((array) ($minutes['items'] ?? []));
        $values[self::SIGNATURES] = $this->signaturesHtml();
        $ended = filled($minutes['ended_at'] ?? null) ? Carbon::parse($minutes['ended_at']) : null;
        $values['minutes.end_time'] = $ended ? $this->time($ended->format('H:i')) : '';
        $values['minutes.end_date'] = $ended ? $ended->format(Dates::dateFormat()) : '';
        // Last: their wording may hold any of the above.
        $values['minutes.opening'] = $this->paragraphsHtml((string) ($minutes['opening'] ?? ''), $values);
        $values['minutes.closing'] = $this->paragraphsHtml((string) ($minutes['closing'] ?? ''), $values);
        $values = [...$values, ...$this->extra];

        $values['subject'] = PlaceholderRenderer::apply((string) $this->template->subject, $values);

        return $values;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string> suffix => value ('' is the input itself)
     */
    private function formatInput(array $input, mixed $value): array
    {
        $type = $input['type'] ?? 'text';

        if ($type === 'toggle') {
            return ['' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? PlaceholderRenderer::ON : ''];
        }

        // Empty, with every form it has (a date's .day too): a <<…>> part
        // holding any of them then goes, instead of waiting for a value.
        if (blank($value) && $type !== 'items') {
            return match ($type) {
                'url' => ['' => '', '.url' => ''],
                'date' => ['' => '', '.day' => ''],
                default => ['' => ''],
            };
        }

        return match ($type) {
            'date' => (function () use ($value) {
                $date = Carbon::parse($value)->locale($this->isArabic() ? 'ar' : 'en');

                return ['' => $date->format(Dates::dateFormat()), '.day' => $date->translatedFormat('l')];
            })(),
            'time' => ['' => $this->time((string) $value)],
            // Line breaks kept (as HTML); a single line stays plain text.
            'textarea' => ['' => str_contains((string) $value, "\n") ? nl2br(e(trim((string) $value))) : (string) $value],
            // Formatted in the editor: its HTML as typed — one paragraph unwrapped, to sit in the sentence it is in.
            'richtext' => ['' => self::richValue((string) $value)],
            'items' => ['' => $this->itemsHtml($input, (array) ($value ?? []))],
            'url' => $this->link(trim((string) $value)),
            default => ['' => (string) $value],
        };
    }

    /**
     * What was typed in a formatted field, as the letter takes it: the editor's HTML cleaned; a single paragraph
     * without its <p>, so it reads on in the sentence its placeholder is in — several stay as they are and take
     * their paragraph's place.
     */
    private static function richValue(string $value): string
    {
        $html = trim((string) EditorHtml::clean($value));

        if (preg_match('/^<p(?:\s[^>]*)?>(.*)<\/p>$/su', $html, $m) && ! preg_match('/<(p|ul|ol|table|h[1-6]|div)\b/i', $m[1])) {
            return trim($m[1]);
        }

        return $html;
    }

    /**
     * A link as a short clickable label: a Teams link is one 300-character
     * word that breaks anywhere — and in Arabic its pieces are reordered.
     * The address itself stays at {{input.KEY.url}}.
     *
     * @return array{'': string, '.url': string}
     */
    private function link(string $url): array
    {
        $meeting = (bool) preg_match('~(teams\.microsoft\.com|teams\.live\.com|zoom\.us|meet\.google\.com|webex\.com)~i', $url);
        $label = match (true) {
            $meeting && $this->isArabic() => 'انقر هنا للانضمام إلى الاجتماع',
            $meeting => 'Click here to join the meeting',
            $this->isArabic() => 'انقر هنا لفتح الرابط',
            default => 'Click here to open the link',
        };

        return ['' => '<a href="'.e($url).'">'.e($label).'</a>', '.url' => $url];
    }

    private function time(string $value): string
    {
        $time = Carbon::parse($value);

        // As set for the whole system (Dates); an Arabic letter writes the 12 hours' morning and evening in words.
        if (! $this->isArabic() || ! Dates::twelveHours()) {
            return $time->format(Dates::timeFormat());
        }

        return $time->format('h:i').' '.($time->hour < 12 ? 'صباحاً' : 'مساءً');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<int|string>  $chosen  item ids, or free text lines
     */
    private function itemsHtml(array $input, array $chosen): string
    {
        $ids = array_filter($chosen, 'is_numeric');
        // None chosen: nothing to read.
        $items = $ids === [] ? collect() : LetterItem::query()->whereIn('id', $ids)->get()->keyBy('id');

        $lines = collect($chosen)
            ->map(fn ($entry) => is_numeric($entry) ? $items->get($entry)?->text : $entry)
            ->filter(fn ($text) => filled($text))
            ->values();

        if ($lines->isEmpty()) {
            return '';
        }

        $heading = filled($input['heading'] ?? null)
            ? '<p><strong>'.e($input['heading']).'</strong></p>'
            : '';

        return $heading.'<ol>'.$lines->map(fn ($line) => '<li>'.e($line).'</li>')->implode('').'</ol>';
    }

    /**
     * The addressees. A party with representatives goes with them:
     *
     *  - by default on one line — "السادة/ منى أحمد (المدعي) ووكيله
     *    القانوني المحترمين" — their emails under it;
     *  - with name_representatives, the party on its line and each
     *    representative on one of their own: "ووكيله السادة/ … المحترمين".
     *    Parties sharing the same representatives are listed together, the
     *    representatives once after them: "ووكيلهم السادة/ …".
     */
    private function recipientsHtml(): string
    {
        $arabic = $this->isArabic();
        $recipients = array_values($this->recipients);

        if ($this->template->recipients_layout === 'formal') {
            return $this->formalRecipientsHtml($recipients, $arabic).$this->attentionHtml();
        }

        $first = true;
        $done = [];
        $html = '';

        // Under each name, its emails then its phone numbers, left to right.
        $emails = fn (array $list, array $phones = []): string => collect([...$list, ...$phones])->filter(fn ($line) => filled($line))->map(fn ($line) => '<p class="recipient-email" dir="ltr">'.e((string) $line).'</p>')->implode('');
        $line = fn (string $text): string => '<p class="recipient"><strong>'.$text.'</strong></p>';
        $addressee = function (array $recipient, string $after = '') use ($arabic, &$first): string {
            ['title' => $title, 'name' => $name] = Honorific::split((string) $recipient['name']);
            // "السادة/ … المحترمين", or the name's own title and the honorific
            // that agrees ("الأستاذة/ … المحترمة") — the party alone; with
            // their representative it stays plural.
            $title = $arabic && $after === '' && isset(Honorific::ARABIC[$title ?? '']) ? $title : ($arabic ? 'السادة/' : 'Messrs.');
            $prefix = ($first ? '' : ($arabic ? 'و' : 'And ')).$title.' ';
            $first = false;
            $role = filled($recipient['role'] ?? null) ? ' ('.e($recipient['role']).')' : '';

            return $prefix.e($name).$role.$after.($arabic ? ' '.Honorific::suffix($title) : '');
        };
        // The same representatives: the same people, in any order.
        $key = fn (array $recipient): string => collect($recipient['representatives'] ?? [])
            ->map(fn (array $rep) => filled($rep['party_id'] ?? null) ? 'p'.$rep['party_id'] : 'n'.$rep['name'])
            ->sort()->implode('|');

        foreach ($recipients as $i => $recipient) {
            if (isset($done[$i])) {
                continue;
            }

            $representatives = $recipient['representatives'] ?? [];

            if ($representatives === []) {
                $html .= $line($addressee($recipient)).$emails($recipient['emails'] ?? [], $recipient['phones'] ?? []);

                continue;
            }

            if (empty($recipient['name_representatives'])) {
                $html .= $line($addressee($recipient, $arabic ? ' ووكيله القانوني' : ' and their legal representative'))
                    .$emails(
                        [...$recipient['emails'] ?? [], ...collect($representatives)->flatMap(fn ($rep) => $rep['emails'] ?? [])->all()],
                        [...$recipient['phones'] ?? [], ...collect($representatives)->flatMap(fn ($rep) => $rep['phones'] ?? [])->all()],
                    );

                continue;
            }

            // Named: every party with these same representatives, then them.
            $group = collect($recipients)
                ->filter(fn (array $other, int $j) => $j >= $i && ! isset($done[$j]) && ! empty($other['name_representatives']) && $key($other) === $key($recipient));

            foreach ($group as $j => $party) {
                $done[$j] = true;
                $html .= $line($addressee($party)).$emails($party['emails'] ?? [], $party['phones'] ?? []);
            }

            $by = $arabic ? ($group->count() > 1 ? 'ووكيلهم' : 'ووكيله').' السادة/ ' : 'Represented by Messrs. ';

            foreach ($representatives as $rep) {
                ['title' => $title, 'name' => $name] = Honorific::split((string) $rep['name']);
                $repLine = $arabic && isset(Honorific::ARABIC[$title ?? '']) && $title !== 'السادة/'
                    ? str_replace('السادة/ ', $title.' ', $by).e($name).' '.Honorific::suffix($title)
                    : $by.e($name).($arabic ? ' المحترمين' : '');
                $html .= $line($repLine).$emails($rep['emails'] ?? [], $rep['phones'] ?? []);
            }
        }

        return $html.$this->attentionHtml();
    }

    /**
     * The words of the formal layout, one line each — a `|` splits a line
     * into its start and the far end, `<<…>>` shows only when the
     * placeholders in it are filled, and a line whose other placeholders
     * are empty is left out:
     *
     *   {{recipient.title}} {{recipient.name}}<< ({{recipient.role}})>> | {{recipient.suffix}}
     *   بوكالة {{representative.title}} {{representative.name}} | {{representative.suffix}}
     *   بريد إلكتروني : {{emails}}
     *   هاتف/محمول : {{phones}}
     */
    public static function recipientsFormat(bool $arabic): string
    {
        return $arabic
            ? "{{recipient.title}} {{recipient.name}}<< ({{recipient.role}})>> | {{recipient.suffix}}\nبوكالة {{representative.title}} {{representative.name}} | {{representative.suffix}}\nبريد إلكتروني : {{emails}}\nهاتف/محمول : {{phones}}"
            : "{{recipient.title}} {{recipient.name}}<< ({{recipient.role}})>> |\nRepresented by {{representative.title}} {{representative.name}} |\nEmail:{{emails}}\nPhone: {{phones}}";
    }

    /**
     * One part of a formal line with its placeholders filled; null when a
     * placeholder outside <<…>> is empty. A <<…>> part with an empty one goes.
     *
     * @param  array<string, array{0: string, 1: string}>  $values  placeholder => [text, html]
     */
    private static function recipientPart(string $part, array $values): ?string
    {
        $missing = false;
        $fill = function (string $text, bool &$missing) use ($values): string {
            return preg_replace_callback('/\{\{\s*([a-z_.]+)\s*\}\}/iu', function (array $m) use ($values, &$missing): string {
                $value = $values[strtolower($m[1])] ?? ['', ''];
                $missing = $missing || $value[0] === '';

                return $value[1];
            }, $text) ?? $text;
        };

        // The optional parts first (the text is escaped, so << is &lt;&lt;).
        $text = preg_replace_callback('/&lt;&lt;(.*?)&gt;&gt;/us', function (array $m) use ($fill): string {
            $absent = false;
            $filled = $fill($m[1], $absent);

            return $absent ? '' : $filled;
        }, e(trim($part))) ?? '';
        $text = $fill($text, $missing);

        // A part left out leaves its spaces: one is enough.
        return $missing ? null : trim((string) preg_replace('/ {2,}/u', ' ', $text));
    }

    /**
     * The formal layout, a block for each party, in the template's words
     * (recipientsFormat): by default
     *
     *   السيدة / دعاء سعيد علي محمد (المتنازعة)                    المحترمة
     *   بوكالة السادة/ مكتب العامري للمحاماة                       المحترمين
     *   بريد إلكتروني : a@x.com – b@y.com
     *   هاتف/محمول : 0509746993 - 026222124
     *
     * The honorific is at the far end of the line; the party's and its
     * representatives' emails and phones are joined on a line each.
     *
     * @param  list<array<string, mixed>>  $recipients
     */
    private function formalRecipientsHtml(array $recipients, bool $arabic): string
    {
        $options = (array) ($this->template->recipients_format ?? []);
        $format = filled($options['lines'] ?? null) ? (string) $options['lines'] : self::recipientsFormat($arabic);
        $emailSeparator = (string) (filled($options['email_separator'] ?? null) ? $options['email_separator'] : ' – ');
        $phoneSeparator = (string) (filled($options['phone_separator'] ?? null) ? $options['phone_separator'] : ' - ');
        $title = fn (?string $title): string => $arabic ? (isset(Honorific::ARABIC[$title ?? '']) ? $title : 'السادة/') : ($title ?: 'Messrs.');
        // Emails and numbers read left to right, even in an Arabic line.
        $ltr = fn (array $list, string $separator): array => [
            implode($separator, $list),
            $list === [] ? '' : '<span dir="ltr" style="unicode-bidi: isolate;">'.e(implode($separator, $list)).'</span>',
        ];
        $plain = fn (string $text): array => [$text, e($text)];
        $unique = fn ($list): array => collect($list)->filter()->unique()->values()->all();

        $html = '';
        $first = true;

        foreach ($recipients as $recipient) {
            ['title' => $partyTitle, 'name' => $name] = Honorific::split((string) $recipient['name']);
            $partyTitle = $title($partyTitle);
            $representatives = collect($recipient['representatives'] ?? []);
            $named = $representatives->map(fn (array $rep) => Honorific::split((string) $rep['name']));
            // One lawyer is addressed by their own title; several, by the plural.
            $repTitle = $named->isEmpty() ? '' : ($named->count() === 1 ? $title($named->first()['title']) : $title(null));

            // The party with its representative on one line: plural, and the words that bring the representative in — none when there is none.
            $joint = $named->isNotEmpty();
            $prefix = $first ? '' : ($arabic ? 'و' : 'And ');

            $values = [
                'recipient.title' => $plain($prefix.$partyTitle),
                'recipient.group_title' => $plain($prefix.($joint ? $title(null) : $partyTitle)),
                'recipient.group_suffix' => $plain(Honorific::suffix($joint ? $title(null) : $partyTitle, $arabic)),
                'representative.label' => $plain($joint ? ($arabic ? 'ووكيله القانوني' : 'and their legal representative') : ''),
                'recipient.name' => $plain($name),
                'recipient.role' => $plain(trim((string) ($recipient['role'] ?? ''))),
                'recipient.suffix' => $plain(Honorific::suffix($partyTitle, $arabic)),
                'representative.title' => $plain($repTitle),
                'representative.name' => $plain($named->pluck('name')->implode($arabic ? ' و' : ' and ')),
                'representative.suffix' => $plain($repTitle === '' ? '' : Honorific::suffix($repTitle, $arabic)),
                'emails' => $ltr($unique([...($recipient['emails'] ?? []), ...$representatives->flatMap(fn ($rep) => $rep['emails'] ?? [])->all()]), $emailSeparator),
                'phones' => $ltr($unique([...($recipient['phones'] ?? []), ...$representatives->flatMap(fn ($rep) => $rep['phones'] ?? [])->all()]), $phoneSeparator),
            ];
            $first = false;

            foreach (preg_split('/\R/u', $format) ?: [] as $line) {
                if (trim($line) === '') {
                    continue;
                }

                [$start, $end] = array_pad(explode('|', $line, 2), 2, null);
                $startHtml = self::recipientPart($start, $values);

                if ($startHtml === null || $startHtml === '') {
                    continue;
                }

                if ($end === null) {
                    $html .= '<p class="recipient-line" dir="'.($arabic ? 'rtl' : 'ltr').'" style="text-align: '.($arabic ? 'right' : 'left').';">'.$startHtml.'</p>';

                    continue;
                }

                // The start of the line, and its far end.
                $endHtml = self::recipientPart($end, $values) ?? '';
                $html .= '<table dir="'.($arabic ? 'rtl' : 'ltr').'" style="width: 100%; border-collapse: collapse;"><tbody><tr>'
                    .'<td data-bw="0" style="border: 0; padding: 0; text-align: '.($arabic ? 'right' : 'left').';"><strong>'.$startHtml.'</strong></td>'
                    .($endHtml !== '' ? '<td data-bw="0" style="border: 0; padding: 0; width: 25%; text-align: '.($arabic ? 'left' : 'right').';"><strong>'.$endHtml.'</strong></td>' : '')
                    .'</tr></tbody></table>';
            }
        }

        return $html;
    }

    /** The groups a meeting's people are told apart in, as the Abu Dhabi form does. */
    public const ATTENDANCE_GROUPS = ['claimant', 'defendant', 'interpreter', 'others'];

    /**
     * Who attended and who did not, by side — for a form that ticks a box
     * for each: {{minutes.attendees.claimant}} the names, and
     * {{minutes.attendees.claimant.count}} for {{box …}}; the same for
     * defendant, interpreter and others, and for {{minutes.absentees.…}}.
     *
     * A side is the main party the attendee is or stands for — a plaintiff's
     * agent is on the claimant's side. An interpreter is told by the word
     * (مترجم, interpreter) in their capacity or title. Anyone else — an
     * implicated litigant, an expert's people, someone unplaced — is "others".
     *
     * @param  list<array<string, mixed>>  $attendees
     * @return array<string, string>
     */
    private function attendanceValues(array $attendees): array
    {
        $sides = $this->sidesByParty();
        $separator = $this->isArabic() ? '، ' : ', ';
        $people = collect($attendees)->filter(fn ($a) => is_array($a) && filled($a['name'] ?? null));
        $values = ['minutes.absentees.count' => (string) $people->filter(fn (array $a) => empty($a['present']))->count()];

        foreach (['attendees' => true, 'absentees' => false] as $name => $present) {
            $byGroup = $people
                ->filter(fn (array $a) => ! empty($a['present']) === $present)
                ->groupBy(fn (array $a) => self::attendanceGroup($a, $sides));

            foreach (self::ATTENDANCE_GROUPS as $group) {
                $members = $byGroup->get($group, collect());
                $values["minutes.{$name}.{$group}"] = $members
                    ->map(fn (array $a) => trim(trim((string) ($a['title'] ?? '')).' '.trim((string) $a['name'])))
                    ->implode($separator);
                $values["minutes.{$name}.{$group}.count"] = (string) $members->count();
            }
        }

        // The main parties absent — neither there themselves nor any of their representatives (one standing for them
        // on the line, or one of theirs on the matter) — each by its own name with its capacity:
        // {{minutes.absentees.parties}}, and how many. Representatives are never among them.
        $this->matter->loadMissing(['matterParties.party', 'type']);
        $mains = $this->matter->matterParties
            ->filter(fn (MatterParty $mp): bool => empty($mp->parent_id) && $mp->role === 'party' && $mp->party !== null)
            ->keyBy(fn (MatterParty $mp): int => (int) $mp->party_id);
        // Whom each of the matter's representatives stands for: one of them there is the party there.
        $byRow = $this->matter->matterParties->keyBy('id');
        $standsFor = $this->matter->matterParties
            ->filter(fn (MatterParty $mp): bool => ! empty($mp->parent_id) && $byRow->has((int) $mp->parent_id))
            ->mapWithKeys(fn (MatterParty $mp): array => [(int) $mp->party_id => (int) $byRow->get((int) $mp->parent_id)->party_id])
            ->all();
        $there = $people
            ->filter(fn (array $a): bool => ! empty($a['present']))
            ->flatMap(fn (array $a): array => array_filter([
                filled($a['represents'] ?? null) ? (int) $a['represents'] : null,
                filled($a['party_id'] ?? null) ? (int) $a['party_id'] : null,
                filled($a['party_id'] ?? null) ? ($standsFor[(int) $a['party_id']] ?? null) : null,
            ]))
            ->unique()
            ->all();
        $absent = $people
            ->filter(fn (array $a): bool => empty($a['present']) && blank($a['represents'] ?? null) && filled($a['party_id'] ?? null)
                && $mains->has((int) $a['party_id']) && ! in_array((int) $a['party_id'], $there, true))
            ->unique(fn (array $a): int => (int) $a['party_id']);

        $values['minutes.absentees.parties'] = $absent->map(function (array $a) use ($mains): string {
            $main = $mains->get((int) $a['party_id']);
            $capacity = trim((string) ($a['capacity'] ?? '')) ?: Type::sideLabel($this->matter->type, $main->type);

            return trim(trim((string) ($a['title'] ?? '')).' '.trim((string) $main->party->name)).($capacity !== '' ? ' ('.$capacity.')' : '');
        })->implode($separator);
        $values['minutes.absentees.parties.count'] = (string) $absent->count();

        return $values;
    }

    /**
     * Each of the matter's parties and their representatives, by the side of
     * the main party they belong to: party id => claimant | defendant.
     *
     * @return array<int, string>
     */
    private function sidesByParty(): array
    {
        $this->matter->loadMissing('matterParties');
        $rows = $this->matter->matterParties;
        $sides = [];

        foreach ($rows->filter(fn (MatterParty $mp) => empty($mp->parent_id) && $mp->role === 'party') as $main) {
            $side = match ($main->type) {
                'plaintiff' => 'claimant',
                'defendant' => 'defendant',
                default => null,
            };

            if ($side === null) {
                continue;
            }

            $sides[(int) $main->party_id] = $side;

            foreach ($rows->filter(fn (MatterParty $rep) => (int) $rep->parent_id === (int) $main->id) as $rep) {
                $sides[(int) $rep->party_id] = $side;
            }
        }

        return $sides;
    }

    /**
     * @param  array<string, mixed>  $attendee
     * @param  array<int, string>  $sides
     */
    public static function attendanceGroup(array $attendee, array $sides): string
    {
        $words = ($attendee['capacity'] ?? '').' '.($attendee['title'] ?? '').' '.($attendee['as'] ?? '');

        if (preg_match('/مترجم|interpreter/iu', $words)) {
            return 'interpreter';
        }

        // Whom they stand for first; otherwise they are the party.
        foreach ([$attendee['represents'] ?? null, $attendee['party_id'] ?? null] as $partyId) {
            if (filled($partyId) && isset($sides[(int) $partyId])) {
                return $sides[(int) $partyId];
            }
        }

        return 'others';
    }

    /**
     * Who attended, under their capacity ("وكيل المتنازعة:"), each on a line:
     * "الأستاذ/ … – رقم الهوية: … – رقم الهاتف: …" — grouped, each party
     * followed by whoever stands for it, under one heading when the heading
     * names the party ({{attendee.group}}, {{attendee.party}}).
     *
     * @param  list<array<string, mixed>>  $attendees
     * @param  array<int, array{id: int, name: string, role: ?string}>  $parties  the matter's party each party id stands with (attendeeParties())
     */
    public static function attendeesHtml(array $attendees, array $settings = [], bool $arabic = true, array $parties = []): string
    {
        $settings = self::attendeeSettings($settings, $arabic);
        $present = self::withParty(collect($attendees)
            ->filter(fn ($a) => is_array($a) && ! empty($a['present']) && filled($a['name'] ?? null))
            ->values(), $parties);

        if ($present->isEmpty()) {
            return '';
        }

        if ($settings['layout'] === 'table') {
            return self::attendeesTable($present->all(), $settings['columns'], $arabic);
        }

        $line = fn (array $a, int $number) => self::attendeeText($settings['line'], $a, $number);

        if ($settings['layout'] === 'list') {
            return '<ol>'.$present->map(fn (array $a, int $i) => '<li>'.$line($a, $i + 1).'</li>')->implode('').'</ol>';
        }

        // Grouped: by party — the party, then whoever stands for it — under the heading: each capacity's,
        // or the party's when it names the party. Someone of no party (an expert) by their capacity alone.
        $number = 0;
        // A heading with nothing filled in (":" alone) is none.
        $heading = function (array $a) use ($settings): string {
            $text = self::attendeeText($settings['heading'], Arr::only($a, ['capacity', 'group', 'party']), 0);

            return preg_match('/[\p{L}\p{N}]/u', strip_tags($text)) === 1 ? $text : '';
        };

        // Each heading once, where it first comes: several plaintiffs under one "المدعي:", their agents
        // under theirs. Someone under no heading stays where they stand.
        return $present
            ->groupBy('_group')
            ->flatMap(fn ($members) => $members->sortBy(fn (array $a): int => filled($a['represents'] ?? null) ? 1 : 0)->values())
            ->values()
            ->groupBy(fn (array $a, int $i): string => ($text = $heading($a)) !== '' ? 'h:'.$text : 'n:'.$i)
            ->map(fn ($group, string $key) => [str_starts_with($key, 'h:') ? substr($key, 2) : '', $group])
            ->values()
            ->map(function (array $section) use ($line, &$number): string {
                [$heading, $group] = $section;

                return ($heading !== '' ? '<p><strong>'.$heading.'</strong></p>' : '')
                    .$group->map(function (array $a) use ($line, &$number) {
                        return '<p>'.$line($a, ++$number).'</p>';
                    })->implode('');
            })
            ->implode('');
    }

    /**
     * Each attendee's party group: the party they are, or stand for — a representative's, their party's —
     * its capacity ({{attendee.group}}, "المدعي") and name ({{attendee.party}}). Without the matter's
     * parties, the party's as it attended.
     *
     * @param  Collection<int, array<string, mixed>>  $present
     * @param  array<int, array{id: int, name: string, role: ?string}>  $parties
     * @return Collection<int, array<string, mixed>>
     */
    private static function withParty(Collection $present, array $parties): Collection
    {
        $attended = $present->filter(fn (array $a): bool => blank($a['represents'] ?? null) && filled($a['party_id'] ?? null))
            ->keyBy(fn (array $a): int => (int) $a['party_id']);

        return $present->map(function (array $a) use ($parties, $attended): array {
            $id = filled($a['represents'] ?? null) ? (int) $a['represents'] : (filled($a['party_id'] ?? null) ? (int) $a['party_id'] : null);
            $top = $id !== null ? ($parties[$id] ?? null) : null;
            $own = $id !== null ? $attended->get($top['id'] ?? $id) : null;

            return [
                ...$a,
                '_group' => $id !== null ? 'party:'.($top['id'] ?? $id) : 'capacity:'.trim((string) ($a['capacity'] ?? '')),
                'group' => trim((string) ($top['role'] ?? $own['capacity'] ?? ($id === null ? ($a['capacity'] ?? '') : ''))),
                'party' => trim((string) ($top['name'] ?? $own['name'] ?? '')),
            ];
        });
    }

    /**
     * The matter's party each party on it stands with, by party id: a party its own, a representative
     * their party — its id, name and capacity. For the attendees' groups.
     *
     * @return array<int, array{id: int, name: string, role: ?string}>
     */
    public static function attendeeParties(Matter $matter, bool $arabic = true): array
    {
        $candidates = self::candidates($matter, $arabic);
        $parties = [];

        foreach ($candidates as $candidate) {
            $top = $candidate['of'] !== null ? ($candidates[$candidate['of']] ?? $candidate) : $candidate;

            if (filled($candidate['party_id']) && filled($top['party_id'])) {
                $parties[(int) $candidate['party_id']] ??= ['id' => (int) $top['party_id'], 'name' => $top['name'], 'role' => $top['role']];
            }
        }

        return $parties;
    }

    /** What {{minutes.attendees}} shows — the template's choices over these. */
    public static function attendeeSettings(array $settings, bool $arabic): array
    {
        $defaults = [
            'layout' => 'grouped',
            'line' => $arabic
                ? '{{attendee.title}} {{attendee.name}}<< – رقم الهوية: {{attendee.id_number}}>><< – رقم الهاتف: {{attendee.phone}}>>'
                : '{{attendee.title}} {{attendee.name}}<< – ID No.: {{attendee.id_number}}>><< – Phone: {{attendee.phone}}>>',
            'heading' => '{{attendee.capacity}}:',
            'columns' => ['number', 'name', 'capacity', 'id_number', 'signature'],
        ];

        $settings = array_filter($settings, fn ($value) => filled($value));

        return [
            ...$defaults,
            ...$settings,
            'layout' => in_array($settings['layout'] ?? null, ['grouped', 'list', 'table'], true) ? $settings['layout'] : 'grouped',
            'columns' => array_values(array_intersect(array_keys(self::attendeeColumns($arabic)), (array) ($settings['columns'] ?? $defaults['columns']))) ?: $defaults['columns'],
        ];
    }

    /**
     * The columns a table of attendees can have, as headed in the
     * template's language.
     *
     * @return array<string, string>
     */
    public static function attendeeColumns(bool $arabic): array
    {
        return $arabic
            ? ['number' => 'م', 'name' => 'الاسم', 'capacity' => 'الصفة', 'id_number' => 'رقم الهوية', 'phone' => 'رقم الهاتف', 'signature' => 'التوقيع']
            : ['number' => 'No.', 'name' => 'Name', 'capacity' => 'Capacity', 'id_number' => 'ID No.', 'phone' => 'Phone', 'signature' => 'Signature'];
    }

    /**
     * One attendee's line: its {{attendee.*}} filled, its <<…>> parts in only
     * when theirs are — escaped.
     */
    private static function attendeeText(string $format, array $a, int $number): string
    {
        $values = [
            'attendee.number' => $number > 0 ? (string) $number : '',
            'attendee.title' => trim((string) ($a['title'] ?? '')),
            'attendee.name' => trim((string) ($a['name'] ?? '')),
            'attendee.capacity' => trim((string) ($a['capacity'] ?? '')),
            // The party they are or stand for: its capacity and name.
            'attendee.group' => trim((string) ($a['group'] ?? '')),
            'attendee.party' => trim((string) ($a['party'] ?? '')),
            'attendee.id_number' => trim((string) ($a['id_number'] ?? '')),
            'attendee.phone' => trim((string) ($a['phone'] ?? '')),
            // المحترم / المحترمة / المحترمين, agreeing with the title.
            'attendee.suffix' => isset(Honorific::ARABIC[trim((string) ($a['title'] ?? ''))]) ? Honorific::ARABIC[trim((string) $a['title'])] : '',
        ];

        // The ID and phone written left to right — in an Arabic line
        // "784-1990-1234567-1" otherwise comes out in reversed pieces.
        $ltr = [];
        foreach (['attendee.id_number', 'attendee.phone'] as $key) {
            if ($values[$key] !== '') {
                $token = "\u{E000}".count($ltr)."\u{E001}";
                $ltr[$token] = self::ltr($values[$key]);
                $values[$key] = $token;
            }
        }

        $text = strtr(PlaceholderRenderer::apply(e($format), $values, escape: true), $ltr);

        return trim(preg_replace('/[ \x{00A0}]{2,}/u', ' ', $text) ?? $text);
    }

    /**
     * Numbers and codes kept left to right inside right-to-left text.
     */
    public static function ltr(string $text): string
    {
        return '<bdo dir="ltr">'.e($text).'</bdo>';
    }

    /**
     * @param  list<array<string, mixed>>  $attendees
     * @param  list<string>  $columns
     */
    private static function attendeesTable(array $attendees, array $columns, bool $arabic): string
    {
        $labels = self::attendeeColumns($arabic);
        $cell = 'border: 1px solid #444; padding: 4px 6px;';

        $rows = collect($attendees)->map(fn (array $a, int $i) => '<tr>'.collect($columns)->map(fn (string $column) => '<td style="'.$cell.($column === 'number' ? ' text-align: center;' : '').'">'.match ($column) {
            'number' => (string) ($i + 1),
            'name' => e(trim(trim((string) ($a['title'] ?? '')).' '.trim((string) $a['name']))),
            'signature' => '&#160;',
            'id_number', 'phone' => filled($a[$column] ?? null) ? self::ltr(trim((string) $a[$column])) : '',
            default => e(trim((string) ($a[$column] ?? ''))),
        }.'</td>')->implode('').'</tr>')->implode('');

        return '<table style="width: 100%; border-collapse: collapse;"><tr>'
            .collect($columns)->map(fn (string $column) => '<th style="'.$cell.' background: #f3f4f6;'.($column === 'signature' ? ' width: 25%;' : '').($column === 'number' ? ' width: 6%;' : '').'">'.e($labels[$column]).'</th>')->implode('')
            .'</tr>'.$rows.'</table>';
    }

    /**
     * The names of the minutes' attendees who were present, with their title
     * — who signs it (an external expert's assistant does not).
     *
     * @return list<string>
     */
    public function signatureNames(): array
    {
        return collect((array) (((array) ($this->inputs[self::MINUTES] ?? []))['attendees'] ?? []))
            // An external expert's assistant does not sign: they are introduced, not among the attendees.
            ->filter(fn ($a) => is_array($a) && ! empty($a['present']) && filled($a['name'] ?? null) && ($a['as'] ?? null) !== MinutesService::EXTERNAL_ASSISTANT)
            ->map(fn (array $a) => trim(trim((string) ($a['title'] ?? '')).' '.trim((string) $a['name'])))
            ->values()
            ->all();
    }

    /**
     * The attendees' names, each over a line to sign on, three to a row —
     * for the foot of every page (a letterhead text box) or the end of the
     * minutes.
     */
    public function signaturesHtml(?float $size = null): string
    {
        $names = $this->signatureNames();
        if ($names === []) {
            return '';
        }

        $sign = $this->isArabic() ? 'التوقيع: ' : 'Signature: ';
        // On each cell: a table in the PDF doesn't take the size around it.
        $font = $size ? ' font-size: '.$size.'pt;' : '';

        // autosize: the PDF would otherwise shrink the text to fit the row.
        // Room to sign: each three names over a row of their own lines, 13mm high with the line at its
        // foot (about 8mm clear above it) — a row's height, which the PDF and the Word copy both keep;
        // a margin inside a cell neither does. The lines level across the row, a name on two lines or not.
        $cell = fn (string $style, string $content = '') => '<td style="width: 33.3%; border: 0; text-align: center; '.$style.$font.'">'.$content.'</td>';

        return '<table autosize="1" style="width: 100%; border-collapse: collapse;'.$font.'">'
            .collect($names)->chunk(3)->map(fn ($row) => '<tr>'.$row->map(fn (string $name) => $cell('padding: 2.5mm 2mm 0 2mm; vertical-align: top;', '<strong>'.e($name).'</strong>'))->implode('')
                .str_repeat($cell('padding: 2.5mm 2mm 0 2mm; vertical-align: top;'), 3 - $row->count()).'</tr>'
                .'<tr>'.$row->map(fn () => $cell(self::SIGNATURE_LINE_STYLE, $sign.str_repeat('.', 25)))->implode('')
                .str_repeat($cell(self::SIGNATURE_LINE_STYLE), 3 - $row->count()).'</tr>')->implode('')
            .'</table>';
    }

    /**
     * The questions asked (س:) each with its answer (ج:), and the comments
     * made between them, in their order. The question in bold, all of it,
     * the answer plain under it.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function questionsHtml(array $items): string
    {
        [$q, $a] = $this->isArabic() ? ['س', 'ج'] : ['Q', 'A'];
        $text = fn ($value): string => nl2br(e(trim((string) $value)), false);

        return collect($items)
            ->filter(fn ($item) => is_array($item) && filled($item['text'] ?? null))
            ->map(fn (array $item): string => ($item['type'] ?? 'question') === 'comment'
                ? '<p>'.$text($item['text']).'</p>'
                : '<p><strong>'.$q.' '.$text($item['text']).'</strong></p><p><strong>'.$a.':</strong> '.$text($item['answer'] ?? '').'</p>')
            ->implode('');
    }

    /**
     * Text typed as plain lines (a minutes' opening or closing), each line
     * a paragraph — its placeholders filled, its <<…>> parts in only when
     * theirs are.
     *
     * @param  array<string, string>  $values
     */
    private function paragraphsHtml(string $text, array $values): string
    {
        if (blank($text)) {
            return '';
        }

        // In paragraphs first: a line that was only a part left out goes.
        $html = collect(preg_split('/\R/u', e(trim($text))) ?: [])
            ->map(fn (string $line) => '<p>'.trim($line).'</p>')
            ->implode('');

        return PlaceholderRenderer::apply($html, array_map('strip_tags', $values), escape: true);
    }

    private function attentionHtml(): string
    {
        if (blank($this->attention)) {
            return '';
        }

        $line = $this->isArabic()
            ? 'لعناية السيد/ '.e(trim($this->attention)).' المحترم'
            : 'Attention: Mr. '.e(trim($this->attention));

        return '<p class="recipient"><strong>'.$line.'</strong></p>';
    }

    private function imageHtml(?string $file, float $heightMm): string
    {
        return $file ? '<img src="'.e($file).'" style="height: '.$heightMm.'mm;" />' : '';
    }

    /**
     * The letter's body: the template's rich text with every placeholder
     * filled. A block placeholder standing alone in its paragraph replaces
     * the whole paragraph, so a list never ends up inside a <p>.
     */
    public function bodyHtml(?string $body = null): string
    {
        $values = $this->values();
        $html = self::normalizeMergeTags($body ?? (string) $this->template->body);

        // Saved signature blocks, laid out on this letter's letterhead —
        // before the placeholders, which their lines may hold.
        $letterhead = $this->letterhead ?? Letterhead::default() ?? Letterhead::fallback();
        $pageWidth = $letterhead->orientation === 'landscape' ? Letterhead::PAGE_HEIGHT : Letterhead::PAGE_WIDTH;
        $html = $this->withoutSignature
            ? SignatureLayouts::remove($html)
            : SignatureLayouts::expand($html, $letterhead, $pageWidth - (float) $letterhead->margin_left - (float) $letterhead->margin_right);

        // Parts written <<…>>: in only when their placeholders are filled.
        $html = PlaceholderRenderer::conditionals($html, $values);

        // A formatted field's HTML goes in as it is, never escaped.
        $rich = collect($this->template->inputs ?? [])->filter(fn ($input): bool => is_array($input) && ($input['type'] ?? null) === 'richtext' && filled($input['key'] ?? null))->map(fn (array $input): string => 'input.'.$input['key'])->flip()->all();
        $blocks = array_filter($values, fn ($value, $key) => in_array($key, self::BLOCKS, true)
            || isset($rich[$key])
            || (str_starts_with($key, 'input.') && str_contains($value, '<ol>'))
            || (str_starts_with($key, 'input.') && str_contains($value, '<br'))
            || str_starts_with($value, '<a href='), ARRAY_FILTER_USE_BOTH);

        // The paragraph may wrap the placeholder in its formatting (a font
        // size, bold); the block takes the paragraph's place — and its size.
        $inline = '(?:span|strong|b|em|i|u)';
        foreach ($blocks as $key => $value) {
            $pattern = '/<p([^>]*)>((?:\s*<'.$inline.'\b[^>]*>)*)\s*\{\{\s*'.preg_quote($key, '/').'\s*\}\}\s*(?:<\/'.$inline.'>\s*)*<\/p>/iu';
            $html = preg_replace_callback($pattern, fn (array $m) => preg_match_all('/font-size:\s*([\d.]+pt)/i', $m[1].$m[2], $sizes)
                ? self::sized($value, end($sizes[1]))
                : $value, $html) ?? $html;
        }

        // Pictures of an invoice or a receipt: where they are written, the paragraph round them kept.
        if ($this->matter === null) {
            $blocks += array_intersect_key($values, array_flip(BookPlaceholders::PICTURES));
        }

        // What's left: text placeholders (escaped) and inline blocks.
        $text = array_diff_key($values, $blocks);

        // In an Arabic letter, a code joined by dashes or a number with its "+" (an Emirates ID 784-1990-…, a
        // licence CN-…, a phone) kept left to right as it is written: the Arabic around it turned it over.
        if ($this->isArabic()) {
            foreach ($text as $key => $value) {
                // A list of an invoice's is filled in one go, its items' values with it.
                if ($this->matter === null && str_starts_with($key, '__')) {
                    continue;
                }
                if (preg_match('/\d/', $value) && preg_match('/[\w][-–][\w]|^\+/u', $value) && ! preg_match('/\p{Arabic}|</u', $value)) {
                    $blocks[$key] = self::ltr($value);
                    unset($text[$key]);
                }
            }
        }
        $html = PlaceholderRenderer::apply($html, $text, escape: true);

        return str_replace(BookPlaceholders::BREAK, '<br>', $this->physicalAlignment(PlaceholderRenderer::apply($html, $blocks)));
    }

    /**
     * A block's paragraphs, lists and list items at the size its
     * placeholder was written in — set on each, as neither mPDF nor Word
     * reliably passes a size down to a list.
     */
    private static function sized(string $html, string $size): string
    {
        // Inline only (a link): in a span of that size.
        if (! preg_match('/<(p|ol|ul|li|table|div)\b/i', $html)) {
            return '<span style="font-size: '.$size.';">'.$html.'</span>';
        }

        return preg_replace_callback('/<(p|ol|ul|li|table|td|th)\b([^>]*)>/i', function (array $m) use ($size) {
            if (preg_match('/font-size\s*:/i', $m[2])) {
                return $m[0];
            }

            return preg_match('/\sstyle="/i', $m[2])
                ? '<'.$m[1].preg_replace('/\sstyle="/i', ' style="font-size: '.$size.'; ', $m[2], 1).'>'
                : '<'.$m[1].$m[2].' style="font-size: '.$size.';">';
        }, $html) ?? $html;
    }

    /**
     * The editor aligns to the text's start or end; mPDF and Word know only
     * left and right — in an Arabic letter the start is the right.
     */
    private function physicalAlignment(string $html): string
    {
        return RichHtml::forOutput($html, $this->isArabic());
    }

    public function subject(): string
    {
        return $this->values()['subject'];
    }

    /**
     * The template's HTML as the letter reads it: an inserted merge tag as
     * a typed {{key}}, and a signature block as its lines and images.
     */
    public static function normalizeMergeTags(string $html): string
    {
        return PlaceholderRenderer::normalizeMergeTags(SignatureBlock::expand($html));
    }

    /**
     * Every placeholder a template can use, with a label — for the
     * editor's merge-tag menu.
     *
     * @return array<string, string>
     */
    public static function catalog(?LetterTemplate $template = null, ?array $inputs = null, mixed $category = null): array
    {
        $category = $category instanceof LetterTemplateCategories ? $category->value : ($category ?? ($template?->category instanceof LetterTemplateCategories ? $template->category->value : $template?->category));

        // An employee's certificate: the employee's and the request's, nothing of a matter.
        if ($category === LetterTemplateCategories::CERTIFICATES->value) {
            return [
                'reference' => __('Reference number'),
                'date' => __('Letter date'),
                'subject' => __('Subject'),
                'signature' => __('Signature'),
                'stamp' => __('Stamp'),
                ...EmployeePlaceholders::catalog(),
                ...CompanyContact::catalog(),
            ];
        }

        // An invoice's or a receipt's design: its own, and its company's.
        if ($design = LetterTemplateCategories::bookDesign($category)) {
            return BookPlaceholders::catalog($design);
        }

        $catalog = [
            'reference' => __('Reference number'),
            'date' => __('Letter date'),
            'subject' => __('Subject'),
            'recipients' => __('Recipients block'),
            'signature' => __('Signature'),
            'stamp' => __('Stamp'),
            'meeting.link' => __('Teams meeting link (when made on issue)'),
            'meeting.link.url' => __('Teams meeting link').' — '.__('full address'),
            ...SharedAttachments::catalog(),
            'minutes.number' => __('Minutes').' — '.__('number'),
            'minutes.attendees' => __('Minutes').' — '.__('attendees'),
            'minutes.attendees.count' => __('Minutes').' — '.__('how many attended'),
            ...self::attendanceCatalog(),
            'minutes.qa' => __('Minutes').' — '.__('questions and answers'),
            'minutes.signatures' => __('Minutes').' — '.__('attendees\' signatures'),
            'minutes.opening' => __('Minutes').' — '.__('opening paragraph'),
            'minutes.closing' => __('Minutes').' — '.__('closing paragraph'),
            'minutes.end_time' => __('Minutes').' — '.__('time it ended'),
            'minutes.end_date' => __('Minutes').' — '.__('date it ended'),
            'meeting.date' => __('Meeting date'),
            'meeting.day' => __('Meeting date').' — '.__('weekday'),
            'meeting.time' => __('Meeting time'),
            ...MatterPlaceholders::catalog(),
            ...CompanyContact::catalog(),
        ];

        foreach ($inputs ?? $template?->inputs ?? [] as $input) {
            if (blank($input['key'] ?? null)) {
                continue;
            }

            $catalog['input.'.$input['key']] = $input['label'] ?? $input['key'];

            if (($input['type'] ?? null) === 'date') {
                $catalog['input.'.$input['key'].'.day'] = ($input['label'] ?? $input['key']).' — '.__('weekday');
            }

            if (($input['type'] ?? null) === 'url') {
                $catalog['input.'.$input['key'].'.url'] = ($input['label'] ?? $input['key']).' — '.__('full address');
            }
        }

        return $catalog;
    }

    /**
     * The attendance of each side, for a form that ticks a box for each.
     *
     * @return array<string, string>
     */
    private static function attendanceCatalog(): array
    {
        $catalog = [];
        $groups = [
            'claimant' => __('Claimant / Lawyer'),
            'defendant' => __('Defendant / Lawyer'),
            'interpreter' => __('Interpreter'),
            'others' => __('Others'),
        ];

        foreach (['attendees' => __('attended'), 'absentees' => __('absent')] as $name => $state) {
            foreach ($groups as $group => $label) {
                $catalog["minutes.{$name}.{$group}"] = __('Minutes').' — '.$label.' — '.$state;
                $catalog["minutes.{$name}.{$group}.count"] = __('Minutes').' — '.$label.' — '.$state.' — '.__('how many');
            }
        }

        $catalog['minutes.absentees.count'] = __('Minutes').' — '.__('how many were absent');
        $catalog['minutes.absentees.parties'] = __('Minutes').' — '.__('the main parties absent, by name with their capacities — never their representatives; a party that came itself or through any of its representatives is not absent');
        $catalog['minutes.absentees.parties.count'] = __('Minutes').' — '.__('how many main parties were absent');

        return $catalog;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function elements(): Collection
    {
        return collect($this->letterhead?->elements ?? []);
    }
}
