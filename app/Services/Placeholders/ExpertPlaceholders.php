<?php

namespace App\Services\Placeholders;

use App\Models\ExpertiseArea;
use App\Models\ExpertRegistration;
use App\Models\MatterParty;
use App\Models\Party;
use App\Support\RequestMemo;

/**
 * What a matter's experts give its placeholders: their areas of expertise, their registration
 * numbers at a court, and each one's details as {{item.…}} in {{each matter.main_experts}}.
 */
class ExpertPlaceholders
{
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
    public static function itemCatalog(): array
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
     * How each of itemCatalog()'s values is read from an expert's row.
     *
     * @param  array<int, string>  $registrations  registration numbers at the matter's court, by party id
     * @return array<string, callable(MatterParty): string>
     */
    public static function itemFields(array $registrations): array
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
}
