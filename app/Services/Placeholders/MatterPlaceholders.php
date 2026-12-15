<?php

namespace App\Services\Placeholders;

use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\Type;
use Illuminate\Support\Collection;

/**
 * A matter's placeholders — {{matter.reference}}, {{matter.court}}, {{matter.plaintiffs}}, … — and
 * the lists {{each matter.…}} repeats over, for PlaceholderRenderer to fill a text with.
 */
class MatterPlaceholders
{
    /**
     * Every matter placeholder with a readable label, for the campaign form.
     *
     * @return array<string, string>
     */
    public static function catalog(): array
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
            'matter.assistants.titled' => __('Assistants').' — '.__('with their titles'),
            'matter.assistants.introduction' => __('Assistants').' — '.__('introduced in the minutes'),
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
     * @return array<string, string>
     */
    public static function values(?Matter $matter): array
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
            'matter.level' => PlaceholderRenderer::format($matter->level),
            'matter.status' => PlaceholderRenderer::format($matter->status),
            'matter.difficulty' => PlaceholderRenderer::format($matter->difficulty),
            'matter.commissioning' => PlaceholderRenderer::format($matter->commissioning),
            'matter.collection_status' => PlaceholderRenderer::format($matter->collection_status),
            'matter.distributed_at' => PlaceholderRenderer::format($matter->distributed_at),
            'matter.received_at' => PlaceholderRenderer::format($matter->received_at),
            'matter.next_session_date' => PlaceholderRenderer::format($matter->next_session_date),
            'matter.initial_report_at' => PlaceholderRenderer::format($matter->initial_report_at),
            'matter.final_report_at' => PlaceholderRenderer::format($matter->final_report_at),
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
            'matter.experts.registration' => ExpertPlaceholders::registrations($top->where('role', 'expert')->where('type', '!=', 'assistant'), $matter->court_id),
            // The experts' areas of expertise, each once, with commas between.
            'matter.expertise' => ExpertPlaceholders::expertise($top->where('role', 'expert')->where('type', '!=', 'assistant')),
            'matter.main_experts' => $names($mainExperts),
            'matter.main_experts.count' => (string) $mainExperts->count(),
            // Every assistant of the committee: the experts' own, then the external experts' (matter.assistants, .titled, .introduction, .count).
            ...self::assistantValues(self::assistants($matter)),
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
        ];

        // The names one by one, for {{each matter.plaintiffs}}…{{/each}}; {{item.capacity}} is the side's.
        $capacities = [
            'plaintiffs' => 'plaintiff', 'plaintiffs.representatives' => 'plaintiff',
            'defendants' => 'defendant', 'defendants.representatives' => 'defendant',
            'implicate_litigants' => 'implicate-litigant',
        ];
        // The experts' registration numbers at the matter's court: the same query as matter.experts.registration's.
        $registrations = ExpertPlaceholders::registrationNumbers($top->where('role', 'expert')->where('type', '!=', 'assistant'), $matter->court_id);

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

            $values[PlaceholderRenderer::EACH.'matter.'.$name] = $rows
                ->map(fn (MatterParty $mp) => (string) $mp->party?->name)
                ->implode(PlaceholderRenderer::EACH_SEPARATOR);

            if (isset($capacities[$name])) {
                $values[PlaceholderRenderer::EACH_CAPACITY.'matter.'.$name] = Type::sideLabel($matter->type, $capacities[$name]);
            }

            // Each expert's own details: {{each matter.main_experts}} {{item.name}} — {{item.expertise}} … {{/each}}.
            if (in_array($name, ['experts', 'main_experts'], true)) {
                foreach (ExpertPlaceholders::itemFields($registrations) as $field => $of) {
                    $values[PlaceholderRenderer::EACH_FIELD.'matter.'.$name.'.'.$field] = $rows->map($of)->implode(PlaceholderRenderer::EACH_SEPARATOR);
                }
            }
        }

        // The matter type's own custom fields, e.g. {{matter.custom.Trustee}}.
        // A dropdown prints its option's label, not the key it is saved under.
        $definitions = $matter->type?->fieldDefinitions->keyBy('label') ?? collect();
        foreach ((array) ($matter->custom_fields ?? []) as $label => $value) {
            $values['matter.custom.'.$label] = PlaceholderRenderer::format($definitions->get($label)?->displayValue($value) ?? $value);
        }

        return $values;
    }

    /**
     * Every assistant of the expert committee: the experts' own first, then the external experts' assistants
     * beside them — party id => their legal name (else their name), each once.
     *
     * @param  list<string>  $types  the kinds wanted: the experts' own (assistant), the external experts' (external-assistant)
     * @return Collection<int, string>
     */
    public static function assistants(Matter $matter, array $types = ['assistant', 'external-assistant']): Collection
    {
        $matter->loadMissing('matterParties.party');

        return $matter->matterParties
            ->filter(fn (MatterParty $mp): bool => empty($mp->parent_id) && $mp->role === 'expert'
                && in_array($mp->type, $types, true) && filled($mp->party?->legalName()))
            ->sortBy(fn (MatterParty $mp): int => $mp->type === 'assistant' ? 0 : 1)
            ->mapWithKeys(fn (MatterParty $mp): array => [(int) $mp->party_id => (string) $mp->party->legalName()])
            ->unique();
    }

    /**
     * The assistants' placeholders from their names: {{matter.assistants}}, {{matter.assistants.titled}}
     * ("الأستاذ/ أ والأستاذ/ ب"), {{matter.assistants.introduction}} and {{matter.assistants.count}}.
     *
     * @param  iterable<string>  $names
     * @return array<string, string>
     */
    public static function assistantValues(iterable $names): array
    {
        $names = collect($names)->filter()->unique()->values();
        $titled = self::joinedArabic($names->map(fn (string $name): string => 'الأستاذ/ '.$name)->all());

        return [
            'matter.assistants' => $names->implode(', '),
            'matter.assistants.titled' => $titled,
            // One: "كما قاموا بتعريف مساعد لجنة الخبرة الأستاذ/ أ"; several: "… مساعدي لجنة الخبرة وهم الأستاذ/ أ والأستاذ/ ب"; none: nothing.
            'matter.assistants.introduction' => match ($names->count()) {
                0 => '',
                1 => 'كما قاموا بتعريف مساعد لجنة الخبرة '.$titled,
                default => 'كما قاموا بتعريف مساعدي لجنة الخبرة وهم '.$titled,
            },
            'matter.assistants.count' => (string) $names->count(),
        ];
    }

    /**
     * Names joined the Arabic way, "و" on the next: "الأستاذ/ أ والأستاذ/ ب والأستاذ/ ج".
     *
     * @param  list<string>  $names
     */
    private static function joinedArabic(array $names): string
    {
        return implode(' و', $names);
    }
}
