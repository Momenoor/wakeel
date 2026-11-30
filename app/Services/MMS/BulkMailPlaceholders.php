<?php

namespace App\Services\MMS;

use App\Models\BulkMailCampaign;
use App\Models\BulkMailRecipient;
use App\Models\ExpertiseArea;
use App\Models\ExpertRegistration;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\Type;
use App\Support\CompanyContact;
use App\Support\Dates;
use App\Support\Marks;
use App\Support\RequestMemo;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Collection;

/**
 * Fills {{placeholders}} in a bulk mail's subject and body.
 *
 * Three sources, later ones winning on the same key:
 *  1. the campaign's matter — {{matter.reference}}, {{matter.court}},
 *     {{matter.plaintiffs}}, … — only when the campaign has one; a general
 *     mailing (no matter) has none of these;
 *  2. the recipient's own columns from the imported Excel — any column
 *     besides name and email, e.g. {{amount}} or {{claim_number}};
 *  3. {{name}} and {{email}} of the recipient.
 *
 * Keys match loosely: {{ Matter.Court }}, {{matter.court}} and
 * {{matter court}} are the same placeholder. One that matches nothing is
 * left in the text as typed, so a typo shows up in the preview.
 */
class BulkMailPlaceholders
{
    /** Prefix of the hidden values {{each …}} repeats over, and what separates their items. */
    public const EACH = '__each.';

    public const EACH_CAPACITY = '__capacity.';

    public const EACH_SEPARATOR = "\u{1F}";

    /** Prefix of an item's own values, one per item in the list's order: {{item.expertise}} reads __item.<list>.expertise. */
    public const EACH_FIELD = '__item.';

    /**
     * Every matter placeholder with a readable label, for the campaign form.
     *
     * @return array<string, string>
     */
    public static function matterCatalog(): array
    {
        return [
            'matter.reference' => __('Matter number/year'),
            'matter.number' => __('Matter number'),
            'matter.year' => __('Year'),
            'matter.court' => __('Court'),
            'matter.court_phone' => __('Court phone'),
            'matter.court_email' => __('Court email'),
            'matter.court_address' => __('Court address'),
            'matter.type' => __('Matter type'),
            'matter.phase' => __('Phase'),
            'matter.level' => __('Level'),
            'matter.status' => __('Status'),
            'matter.difficulty' => __('Difficulty'),
            'matter.commissioning' => __('Commissioning'),
            'matter.collection_status' => __('Collection status'),
            'matter.distributed_at' => __('Distributed at'),
            'matter.received_at' => __('Received at'),
            'matter.next_session_date' => __('Next session date'),
            'matter.initial_report_at' => __('Initial report date'),
            'matter.final_report_at' => __('Final report date'),
            'matter.parent' => __('Parent matter'),
            'matter.plaintiffs' => __('Plaintiffs'),
            'matter.defendants' => __('Defendants'),
            'matter.implicate_litigants' => __('Implicate litigants'),
            'matter.parties' => __('All parties'),
            'matter.representatives' => __('Representatives'),
            'matter.plaintiffs.representatives' => __('Plaintiffs\' representatives'),
            'matter.defendants.representatives' => __('Defendants\' representatives'),
            'matter.experts' => __('Experts'),
            'matter.experts.registration' => __('Experts').' — '.__('registration number at the court'),
            'matter.main_experts' => __('Main experts'),
            'matter.expertise' => __('Expertise areas'),
            'matter.assistants' => __('Assistants'),
            'matter.parties.count' => __('All parties').' — '.__('how many'),
            'matter.plaintiffs.count' => __('Plaintiffs').' — '.__('how many'),
            'matter.defendants.count' => __('Defendants').' — '.__('how many'),
            'matter.plaintiff_capacity' => __('Plaintiff').' — '.__('Capacity'),
            'matter.defendant_capacity' => __('Defendant').' — '.__('Capacity'),
            'matter.implicate_capacity' => __('Implicate Litigant').' — '.__('Capacity'),
            'matter.experts.count' => __('Experts').' — '.__('how many'),
            'matter.main_experts.count' => __('Main experts').' — '.__('how many'),
        ];
    }

    /**
     * The areas of expertise of these experts, each once, with commas between
     * ("المحاسبة, الهندسة"). An expert holds one, kept as a key on their
     * role; named in the interface's language, or in Arabic / English as asked.
     *
     * @param  iterable<MatterParty>  $experts
     */
    public static function expertise(iterable $experts, ?bool $arabic = null): string
    {
        return collect($experts)
            ->flatMap(function (MatterParty $mp): array {
                $role = (array) $mp->party?->role;
                // One object ({role, type, field}) — or, as older rows may hold, a list of them.
                $roles = array_key_exists('field', $role) || array_key_exists('role', $role) ? [$role] : $role;

                return collect($roles)->pluck('field')->flatten()->filter(fn ($key) => is_string($key) && $key !== '')->all();
            })
            ->unique()
            ->map(fn (string $key): string => (string) ExpertiseArea::labelFor($key, $arabic))
            ->filter()
            ->unique()
            ->implode(', ');
    }

    /**
     * What {{item.…}} gives for each expert in {{each matter.main_experts}} / {{each matter.experts}}
     * ({{item.name}}, {{item.number}} and {{item.count}} besides), with a label for the help.
     *
     * @return array<string, string>
     */
    public static function expertItemCatalog(): array
    {
        return [
            'legal_name' => __('Legal name'),
            'name_en' => __('Name in English'),
            'title' => __('Title'),
            'type' => __('Expert Type'),
            'expertise' => __('Expertise'),
            'registration' => __('registration number at the court'),
            'phone' => __('Phone'),
            'email' => __('Email'),
            'address' => __('Address'),
        ];
    }

    /**
     * How each of expertItemCatalog()'s values is read from an expert's row.
     *
     * @param  array<int, string>  $registrations  registration numbers at the matter's court, by party id
     * @return array<string, callable(MatterParty): string>
     */
    private static function expertFields(array $registrations): array
    {
        return [
            'legal_name' => fn (MatterParty $mp): string => (string) $mp->party?->legalName(),
            'name_en' => fn (MatterParty $mp): string => (string) $mp->party?->name_en,
            'title' => fn (MatterParty $mp): string => (string) $mp->party?->title,
            'type' => fn (MatterParty $mp): string => (string) (Party::expertTypeOptions()[$mp->type] ?? $mp->type),
            'expertise' => fn (MatterParty $mp): string => self::expertise([$mp]),
            'registration' => fn (MatterParty $mp): string => (string) ($registrations[$mp->party_id] ?? ''),
            'phone' => fn (MatterParty $mp): string => (string) $mp->party?->latestPhone(),
            'email' => fn (MatterParty $mp): string => (string) $mp->party?->latestEmail(),
            'address' => fn (MatterParty $mp): string => (string) $mp->party?->address,
        ];
    }

    /**
     * The experts' registration numbers at a court (ExpertRegistration), in their order, commas between.
     *
     * @param  iterable<MatterParty>  $experts
     */
    public static function registrations(iterable $experts, ?int $courtId): string
    {
        $numbers = self::registrationNumbers($experts, $courtId);

        return collect($experts)->pluck('party_id')->filter()->unique()->map(fn ($id) => $numbers[$id] ?? null)->filter()->implode(', ');
    }

    /**
     * Each expert's registration number at a court, by their party id.
     *
     * @param  iterable<MatterParty>  $experts
     * @return array<int, string>
     */
    public static function registrationNumbers(iterable $experts, ?int $courtId): array
    {
        $ids = collect($experts)->pluck('party_id')->filter()->unique()->values();

        if (! $courtId || $ids->isEmpty()) {
            return [];
        }

        // Asked once a request: a matter's placeholders are read for each of its emails, letters, folders.
        return RequestMemo::remember('expert-registrations:'.$courtId.':'.$ids->implode(','), fn (): array => ExpertRegistration::query()
            ->where('court_id', $courtId)->whereIn('party_id', $ids)->pluck('number', 'party_id')->all());
    }

    /**
     * @return array<string, string>
     */
    public static function forMatter(?Matter $matter): array
    {
        if (! $matter) {
            return [];
        }

        $matter->loadMissing(['court', 'type', 'parent', 'matterParties.party', 'matterParties.representatives.party']);

        // Top-level rows have parent_id null OR 0 (older data uses 0) — the
        // same rule as Matter::mainParties(); representatives have a parent.
        $top = $matter->matterParties->filter(fn (MatterParty $mp) => empty($mp->parent_id));
        $parties = $top->where('role', 'party');
        $names = fn (Collection $rows): string => $rows
            ->map(fn (MatterParty $mp) => $mp->party?->name)
            ->filter()
            ->implode(', ');

        // A side's representatives (its lawyers) — not those who only attended for it.
        $representativesOf = fn (string $type): Collection => $parties->where('type', $type)
            ->flatMap(fn (MatterParty $mp) => $mp->representatives->filter(fn (MatterParty $rep) => $rep->role !== 'attendee'));

        // The main experts: certified (and, on a committee, external) — no assistant of either kind.
        $mainExperts = $top->where('role', 'expert')->whereNotIn('type', ['assistant', 'external-assistant']);

        $values = [
            'matter.reference' => $matter->reference,
            'matter.number' => (string) $matter->number,
            'matter.year' => (string) $matter->year,
            'matter.court' => (string) $matter->court?->name,
            'matter.court_phone' => (string) $matter->court?->phone,
            'matter.court_email' => (string) $matter->court?->email,
            'matter.court_address' => (string) $matter->court?->address,
            'matter.type' => (string) $matter->type?->name,
            // The phase it is in, one of its type's (a bankruptcy's first, second …): letters and folders alike.
            'matter.phase' => (string) $matter->phase,
            'matter.level' => self::format($matter->level),
            'matter.status' => self::format($matter->status),
            'matter.difficulty' => self::format($matter->difficulty),
            'matter.commissioning' => self::format($matter->commissioning),
            'matter.collection_status' => self::format($matter->collection_status),
            'matter.distributed_at' => self::format($matter->distributed_at),
            'matter.received_at' => self::format($matter->received_at),
            'matter.next_session_date' => self::format($matter->next_session_date),
            'matter.initial_report_at' => self::format($matter->initial_report_at),
            'matter.final_report_at' => self::format($matter->final_report_at),
            'matter.parent' => (string) $matter->parent?->reference,
            'matter.plaintiffs' => $names($parties->where('type', 'plaintiff')),
            'matter.defendants' => $names($parties->where('type', 'defendant')),
            'matter.implicate_litigants' => $names($parties->where('type', 'implicate-litigant')),
            'matter.parties' => $names($parties),
            'matter.representatives' => $names($parties->flatMap(fn (MatterParty $mp) => $mp->representatives)),
            'matter.plaintiffs.representatives' => $names($representativesOf('plaintiff')),
            'matter.defendants.representatives' => $names($representativesOf('defendant')),
            'matter.experts' => $names($top->where('role', 'expert')->where('type', '!=', 'assistant')),
            // Their registration numbers at the matter's court, in their order (one query).
            'matter.experts.registration' => self::registrations($top->where('role', 'expert')->where('type', '!=', 'assistant'), $matter->court_id),
            // The experts' areas of expertise, each once, with commas between.
            'matter.expertise' => self::expertise($top->where('role', 'expert')->where('type', '!=', 'assistant')),
            'matter.main_experts' => $names($mainExperts),
            'matter.main_experts.count' => (string) $mainExperts->count(),
            // Assistants by their legal name (else their name).
            'matter.assistants' => $top->where('role', 'expert')->where('type', 'assistant')
                ->map(fn (MatterParty $mp) => $mp->party?->legalName())
                ->filter()
                ->implode(', '),
            // What each side is called in this matter's type (المتنازع, الطاعن …), else the usual name.
            'matter.plaintiff_capacity' => Type::sideLabel($matter->type, 'plaintiff'),
            'matter.defendant_capacity' => Type::sideLabel($matter->type, 'defendant'),
            'matter.implicate_capacity' => Type::sideLabel($matter->type, 'implicate-litigant'),
            // How many — for {{if matter.plaintiffs.count > 1 ? … : …}}.
            'matter.plaintiffs.count' => (string) $parties->where('type', 'plaintiff')->count(),
            'matter.defendants.count' => (string) $parties->where('type', 'defendant')->count(),
            'matter.implicate_litigants.count' => (string) $parties->where('type', 'implicate-litigant')->count(),
            'matter.plaintiffs.representatives.count' => (string) $representativesOf('plaintiff')->count(),
            'matter.defendants.representatives.count' => (string) $representativesOf('defendant')->count(),
            'matter.parties.count' => (string) $parties->count(),
            'matter.representatives.count' => (string) $parties->flatMap(fn (MatterParty $mp) => $mp->representatives)->count(),
            'matter.experts.count' => (string) $top->where('role', 'expert')->where('type', '!=', 'assistant')->count(),
            'matter.assistants.count' => (string) $top->where('role', 'expert')->where('type', 'assistant')->count(),
        ];

        // The names one by one, for {{each matter.plaintiffs}}…{{/each}}; {{item.capacity}} is the side's.
        $capacities = [
            'plaintiffs' => 'plaintiff', 'plaintiffs.representatives' => 'plaintiff',
            'defendants' => 'defendant', 'defendants.representatives' => 'defendant',
            'implicate_litigants' => 'implicate-litigant',
        ];
        // The experts' registration numbers at the matter's court: the same query as matter.experts.registration's.
        $registrations = self::registrationNumbers($top->where('role', 'expert')->where('type', '!=', 'assistant'), $matter->court_id);

        foreach ([
            'plaintiffs' => $parties->where('type', 'plaintiff'),
            'defendants' => $parties->where('type', 'defendant'),
            'implicate_litigants' => $parties->where('type', 'implicate-litigant'),
            'experts' => $top->where('role', 'expert')->where('type', '!=', 'assistant'),
            'main_experts' => $mainExperts,
            'plaintiffs.representatives' => $representativesOf('plaintiff'),
            'defendants.representatives' => $representativesOf('defendant'),
        ] as $name => $rows) {
            // Only those with a name, so each item's own values below stay in step with the names.
            $rows = $rows->filter(fn (MatterParty $mp) => (string) $mp->party?->name !== '')->values();

            $values[self::EACH.'matter.'.$name] = $rows
                ->map(fn (MatterParty $mp) => (string) $mp->party?->name)
                ->implode(self::EACH_SEPARATOR);

            if (isset($capacities[$name])) {
                $values[self::EACH_CAPACITY.'matter.'.$name] = Type::sideLabel($matter->type, $capacities[$name]);
            }

            // Each expert's own details: {{each matter.main_experts}} {{item.name}} — {{item.expertise}} … {{/each}}.
            if (in_array($name, ['experts', 'main_experts'], true)) {
                foreach (self::expertFields($registrations) as $field => $of) {
                    $values[self::EACH_FIELD.'matter.'.$name.'.'.$field] = $rows->map($of)->implode(self::EACH_SEPARATOR);
                }
            }
        }

        // The matter type's own custom fields, e.g. {{matter.custom.Trustee}}.
        // A dropdown prints its option's label, not the key it is saved under.
        $definitions = $matter->type?->fieldDefinitions->keyBy('label') ?? collect();
        foreach ((array) ($matter->custom_fields ?? []) as $label => $value) {
            $values['matter.custom.'.$label] = self::format($definitions->get($label)?->displayValue($value) ?? $value);
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    public static function for(BulkMailCampaign $campaign, BulkMailRecipient $recipient): array
    {
        $email = is_array($recipient->email) ? implode('; ', $recipient->email) : (string) $recipient->email;

        return [
            ...CompanyContact::values(),
            ...self::forMatter($campaign->matter),
            ...array_map(fn ($value) => self::format($value), $recipient->placeholders ?? []),
            'name' => (string) $recipient->name,
            'email' => $email,
        ];
    }

    /**
     * Replaces every {{key}} that has a value. $escape for HTML bodies, so
     * a name like "Smith & Sons" can't break the mail's markup. A part
     * written <<like this>> is kept only when its placeholders are filled
     * (see conditionals()).
     *
     * @param  array<string, string>  $values
     */
    public static function apply(string $text, array $values, bool $escape = false): string
    {
        $text = self::each($text, $values, $escape);
        $lookup = self::lookup($values);
        $text = self::choices($text, $values);
        $text = self::marks($text, $values);
        $text = self::conditionals($text, $values);

        // A switch that is on counts as filled for <<…>> parts, but prints
        // nothing.
        return str_replace(self::ON, '', preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/u', function (array $m) use ($lookup, $escape) {
            [$key, $kind, $limit] = self::limited(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $key = self::normalize($key);

            if (! array_key_exists($key, $lookup)) {
                return $m[0];
            }

            $value = $kind !== null ? self::shorten($lookup[$key], $kind, $limit) : $lookup[$key];

            return $escape ? e($value) : $value;
        }, $text) ?? $text);
    }

    /**
     * A placeholder's key and the length it asks for, when it does: {{matter.reference,c:10}} its first 10
     * characters, {{matter.plaintiffs,w:3}} its first 3 words — the comma Arabic or not, the digits too.
     *
     * @return array{0: string, 1: ?string, 2: int} the key as written, 'c' or 'w' or null, the length
     */
    public static function limited(string $tag): array
    {
        if (preg_match('/^(.*?)\s*[,،]\s*([cwCW])\s*:\s*([0-9٠-٩]+)\s*$/u', $tag, $m)) {
            return [$m[1], mb_strtolower($m[2]), (int) strtr($m[3], ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'])];
        }

        return [$tag, null, 0];
    }

    /** A value cut to its first $limit characters ('c') or words ('w'). */
    public static function shorten(string $value, string $kind, int $limit): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        if ($kind === 'w') {
            return implode(' ', array_slice(explode(' ', $value), 0, max($limit, 0)));
        }

        return rtrim(mb_substr($value, 0, max($limit, 0)));
    }

    /**
     * Text cut at its {{each …}} … {{/each}} parts: the text between them as
     * typed (placeholders not filled yet), and for each loop its items, one
     * string each, filled ({{item.name}} and the rest; other placeholders as
     * typed). A loop over a list not known here stays in the text. For a
     * justified letterhead text box, which spreads a loop's items across it.
     *
     * @param  array<string, string>  $values
     * @return list<string|list<string>>
     */
    public static function eachParts(string $text, array $values): array
    {
        preg_match_all('/\{\{\s*each\s+([^{}]+?)\s*\}\}(.*?)\{\{\s*\/each\s*\}\}/isu', $text, $loops, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $parts = [];
        $offset = 0;
        foreach ($loops as $loop) {
            $mark = "\u{1E}";
            $typed = '{{each '.$loop[1][0].'}}'.$loop[2][0].$mark.'{{/each}}';
            $items = self::each($typed, $values);
            if ($items === $typed) {
                continue;
            }

            $parts[] = substr($text, $offset, $loop[0][1] - $offset);
            $parts[] = array_values(array_filter(array_map('trim', explode($mark, $items)), fn (string $item) => $item !== ''));
            $offset = $loop[0][1] + strlen($loop[0][0]);
        }
        $parts[] = substr($text, $offset);

        return $parts;
    }

    /**
     * Repeats a part once per item, written
     * {{each matter.plaintiffs}} … {{item.number}} {{item.name}} … {{/each}}
     * ({{item.count}} is how many there are; an expert's {{item.expertise}} in
     * {{each matter.main_experts}} or {{each matter.experts}}). When the {{each}} and {{/each}}
     * are each alone in a paragraph, those paragraphs are dropped, so
     * the paragraphs between them repeat. With both tags inside one table
     * row, the whole row repeats. A list that isn't known here is left as typed.
     *
     * @param  array<string, string>  $values
     */
    public static function each(string $text, array $values, bool $escape = false): string
    {
        if (! preg_match('/\{\{\s*each\b/iu', $text)) {
            return $text;
        }

        $lookup = self::lookup($values);

        // The list's items, or null when it isn't known here.
        $items = function (string $tag) use ($lookup): ?array {
            $key = self::normalize(self::EACH.html_entity_decode(strip_tags($tag), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return array_key_exists($key, $lookup)
                ? array_values(array_filter(explode(self::EACH_SEPARATOR, $lookup[$key]), 'strlen'))
                : null;
        };

        $plain = fn (string $tag): string => html_entity_decode(strip_tags($tag), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // {{item.name}}, {{item.number}}, {{item.count}}, {{item.capacity}} — and an item's own values where the
        // list has them ({{item.expertise}} of an expert). One the list doesn't have is left as typed.
        $repeat = function (string $part, string $tag, array $list) use ($lookup, $escape, $plain): string {
            $capacity = $lookup[self::normalize(self::EACH_CAPACITY.$plain($tag))] ?? '';

            return collect($list)->map(fn (string $name, int $i) => preg_replace_callback(
                '/\{\{\s*item[.\s_-]([\p{L}\p{N}_-]+)\s*\}\}/iu',
                function (array $t) use ($lookup, $escape, $plain, $tag, $list, $name, $i, $capacity): string {
                    $field = self::normalize($t[1]);
                    $own = $lookup[self::normalize(self::EACH_FIELD.$plain($tag).'.'.$field)] ?? null;

                    $value = match ($field) {
                        'name' => $name,
                        'number' => (string) ($i + 1),
                        'count' => (string) count($list),
                        'capacity' => $capacity,
                        default => $own === null ? null : (explode(self::EACH_SEPARATOR, $own)[$i] ?? ''),
                    };

                    return $value === null ? $t[0] : ($escape ? e($value) : $value);
                },
                $part,
            ))->implode('');
        };

        // A table row holding both tags is repeated whole, once per item.
        $text = preg_replace_callback(
            '/(<tr\b[^>]*>(?:(?!<\/tr>).)*?)\{\{\s*each\s+([^{}]+?)\s*\}\}((?:(?!<\/tr>).)*?)\{\{\s*\/each\s*\}\}((?:(?!<\/tr>).)*?<\/tr>)/isu',
            fn (array $m): string => ($list = $items($m[2])) === null ? $m[0] : $repeat($m[1].$m[3].$m[4], $m[2], $list),
            $text,
        ) ?? $text;

        // Otherwise the part between the tags (their own paragraphs dropped).
        return preg_replace_callback(
            '/(?:<p[^>]*>\s*)?\{\{\s*each\s+([^{}]+?)\s*\}\}(?:\s*<\/p>)?(.*?)(?:<p[^>]*>\s*)?\{\{\s*\/each\s*\}\}(?:\s*<\/p>)?/isu',
            fn (array $m): string => ($list = $items($m[1])) === null ? $m[0] : $repeat($m[2], $m[1], $list),
            $text,
        ) ?? $text;
    }

    /**
     * Choices written {{if CONDITION ? WHEN TRUE : WHEN FALSE}} — each side
     * may hold placeholders, or be empty. The condition compares a tag, or
     * the count of a tag's items, with a number:
     *
     *   {{if minutes.attendees.count > 1 ? الحاضرين : الحاضر}}
     *   {{if count(matter.plaintiffs) = 1 ? المدعي : المدعين}}
     *   {{if matter.experts.count >= 2 ? الخبراء : الخبير}}
     *
     * = (or ==), !=, >, <, >=, <=; a tag alone is true when not empty. = and !=
     * also compare with a word — {{if input.meeting_type = online ? … : …}}.
     * One whose tag isn't known here yet is left as it is, decided later.
     *
     * @param  array<string, string>  $values
     */
    public static function choices(string $text, array $values): string
    {
        if (! preg_match('/\{\{\s*if\b/iu', $text)) {
            return $text;
        }

        $lookup = self::lookup($values);

        return preg_replace_callback('/\{\{\s*if\s+(.+?)\s*[?؟]\s*(.*?)\s*:\s*(.*?)\s*\}\}/isu', function (array $m) use ($lookup): string {
            $true = self::decide($m[1], $lookup);

            return $true === null ? $m[0] : ($true ? $m[2] : $m[3]);
        }, $text) ?? $text;
    }

    /**
     * A tick or a dot, as a picture, where a condition holds — the same
     * condition as {{if …}}'s:
     *
     *   {{box minutes.attendees.claimant.count > 0}}   a check box, ticked when someone did
     *   {{radio input.meeting_type = online}}          a radio button, selected when it is
     *
     * (Text symbols print as empty boxes in the letters' font.) One whose
     * tag isn't known here yet is left as it is, decided later.
     *
     * @param  array<string, string>  $values
     */
    public static function marks(string $text, array $values): string
    {
        if (! preg_match('/\{\{\s*(?:box|radio)\b/iu', $text)) {
            return $text;
        }

        $lookup = self::lookup($values);

        return preg_replace_callback('/\{\{\s*(box|radio)\s+(.+?)\s*\}\}/isu', function (array $m) use ($lookup): string {
            $on = self::decide($m[2], $lookup);

            if ($on === null) {
                return $m[0];
            }

            return strtolower($m[1]) === 'box' ? Marks::box($on) : Marks::radio($on);
        }, $text) ?? $text;
    }

    /**
     * Whether a condition holds: a tag (true when not empty), or a tag or the
     * count of its items compared with a number — or, with = and !=, with
     * a word ("online", or "Court session" in quotes). Null when its tag
     * isn't known here yet.
     *
     * @param  array<string, string>  $lookup
     */
    private static function decide(string $condition, array $lookup): ?bool
    {
        // The editor writes > and < as &gt; &lt;.
        $condition = trim(html_entity_decode(strip_tags($condition), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if (! preg_match('/^(count\s*\(\s*(.+?)\s*\)|[^<>=!]+?)\s*(?:(==|=|!=|>=|<=|>|<)\s*(-?[\d.]+|"[^"]*"|\'[^\']*\'|\S+))?$/iu', $condition, $c)) {
            return null;
        }

        $counting = stripos($c[1], 'count') === 0 && isset($c[2]) && $c[2] !== '';
        $key = self::normalize($counting ? $c[2] : $c[1]);

        if (! array_key_exists($key, $lookup)) {
            return null;
        }

        $value = $counting ? self::countOf($lookup[$key]) : self::numberOrText($lookup[$key]);
        $operator = $c[3] ?? '';
        $against = trim($c[4] ?? '', '"\'');

        if ($operator === '') {
            return is_numeric($value) ? (float) $value != 0.0 : trim((string) $value) !== '';
        }

        // A word: equal or not, whatever its case.
        if (! is_numeric($against)) {
            $same = mb_strtolower(trim((string) $value)) === mb_strtolower($against);

            return match ($operator) {
                '=', '==' => $same,
                '!=' => ! $same,
                default => false,
            };
        }

        if (! is_numeric($value)) {
            return false;
        }

        $number = (float) $against;

        return match ($operator) {
            '=', '==' => (float) $value == $number,
            '!=' => (float) $value != $number,
            '>' => (float) $value > $number,
            '<' => (float) $value < $number,
            '>=' => (float) $value >= $number,
            '<=' => (float) $value <= $number,
            default => false,
        };
    }

    /**
     * How many items a tag holds: a number as itself; a list — its rows,
     * paragraphs or list items, else its parts between commas — counted.
     */
    public static function countOf(string $value): int
    {
        $plain = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($plain === '') {
            return 0;
        }

        if (is_numeric($plain)) {
            return (int) $plain;
        }

        foreach (['/<tr\b/i', '/<li\b/i', '/<p\b/i'] as $tag) {
            if (($n = preg_match_all($tag, $value)) > 0) {
                // A table's heading row is not an item.
                return $tag === '/<tr\b/i' && preg_match('/<th\b/i', $value) ? max(0, $n - 1) : $n;
            }
        }

        return count(array_filter(array_map('trim', preg_split('/[,،;\n]+/u', $plain) ?: []), fn (string $part): bool => $part !== ''));
    }

    private static function numberOrText(string $value): string
    {
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The value of an on/off field that is on: invisible, but not empty —
     * a part [[…{{input.KEY}}…]] shows when it's on, and goes when it's off.
     */
    public const ON = "\u{2063}";

    /**
     * Parts written <<…>>: kept — without the << >> — when every
     * placeholder in them has a value; left out whole when any is empty, a
     * paragraph (or list item) they made up taken out with them, so no gap
     * is left. A part with no placeholder is simply kept. A part whose
     * placeholders aren't known here yet — {{recipient.name}} before each
     * recipient's own email — is left as it is, to be decided when they are.
     *
     * [[…]] works the same. The editor keeps << >> as &lt;&lt; &gt;&gt;;
     * both are read.
     *
     * @param  array<string, string>  $values
     */
    public static function conditionals(string $text, array $values): string
    {
        if (! str_contains($text, '&lt;&lt;') && ! str_contains($text, '<<') && ! str_contains($text, '[[')) {
            return $text;
        }

        $lookup = self::lookup($values);
        $gone = "\u{E001}";

        $text = preg_replace_callback('/(?:&lt;&lt;|<<)(.*?)(?:&gt;&gt;|>>)|\[\[(.*?)\]\]/su', function (array $m) use ($lookup, $gone): string {
            $part = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}/u', $part, $found);
            $keys = array_map(fn (string $key) => self::normalize(self::limited(html_entity_decode($key, ENT_QUOTES | ENT_HTML5, 'UTF-8'))[0]), $found[1]);

            // Not all known yet: decided later.
            if (array_diff($keys, array_keys($lookup)) !== []) {
                return $m[0];
            }

            $filled = array_filter($keys, fn (string $key) => preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', html_entity_decode(strip_tags($lookup[$key]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '');

            return count($filled) === count($keys) ? $part : $gone;
        }, $text) ?? $text;

        // A paragraph or list item that was only the part left out goes too.
        $text = preg_replace('/<(p|li|h[1-6])\b[^>]*>(?:\s|&nbsp;|&#160;|<br\s*\/?>)*'.$gone.'(?:\s|&nbsp;|&#160;|<br\s*\/?>)*<\/\1>/u', '', $text) ?? $text;

        // Where parts went between two spaces, one space is left — not both
        // ("تقرر،  وأقفل"); written against a word or a full stop, none.
        $text = preg_replace('/[ \x{00A0}]+(?:'.$gone.'[ \x{00A0}]*)*'.$gone.'[ \x{00A0}]+/u', ' ', $text) ?? $text;
        $text = str_replace($gone, '', $text);

        // A part kept with its own spaces inside the brackets, next to the
        // spaces outside them: one.
        return preg_replace('/(?<=\S) {2,}(?=\S)/u', ' ', $text) ?? $text;
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function lookup(array $values): array
    {
        $lookup = [];
        foreach ($values as $key => $value) {
            $lookup[self::normalize((string) $key)] = (string) $value;
        }

        return $lookup;
    }

    /**
     * The rich editor stores an inserted merge tag as
     * <span data-type="mergeTag" data-id="key">…</span>; it's read exactly
     * like a typed {{key}}.
     */
    public static function normalizeMergeTags(string $html): string
    {
        return preg_replace(
            '/<span[^>]*data-type="mergeTag"[^>]*data-id="([^"]+)"[^>]*>.*?<\/span>/su',
            '{{$1}}',
            $html,
        ) ?? $html;
    }

    /**
     * "Claim Amount", "claim_amount" and "claim-amount" are one key.
     */
    public static function normalize(string $key): string
    {
        return trim(preg_replace('/[\s_\-]+/u', '_', mb_strtolower(trim($key))), '_');
    }

    private static function format(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof HasLabel => (string) $value->getLabel(),
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof CarbonInterface => $value->format(Dates::dateFormat()),
            is_bool($value) => $value ? __('Yes') : __('No'),
            is_array($value) => implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $value)),
            default => (string) $value,
        };
    }
}
