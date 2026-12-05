<?php

namespace App\Models;

use App\Enums\ProcedureDirection;
use App\Enums\ProgressType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

/**
 * One of the procedures of a matter type's work (an accounting expertise's: the assignment received, a meeting held,
 * the initial report sent …): what it is, which way it goes, what to note of it, and the wording that goes in the
 * report for it, with what is to be filled in [in brackets]. Offered when a step is added to a matter's progress —
 * the step's name, type and details filled from it. One procedure is shared by the types it is linked to.
 */
class Procedure extends Model
{
    protected $fillable = ['section', 'report_clause', 'name', 'direction', 'summary', 'wording', 'progress_type', 'system_step', 'letter_templates', 'sort_order'];

    /** The steps Wakeel records by itself that a procedure can stand for (MatterProgressRecorder). */
    public const SYSTEM_STEPS = [
        ProgressType::LETTER_SENT,
        ProgressType::MEETING_HELD,
        ProgressType::MINUTES_SENT,
        ProgressType::EMAIL_SENT,
        ProgressType::REPLY_RECEIVED,
        ProgressType::EMAIL_RECEIVED,
        ProgressType::INITIAL_REPORT,
        ProgressType::FINAL_REPORT,
    ];

    protected function casts(): array
    {
        return [
            'direction' => ProcedureDirection::class,
            'progress_type' => ProgressType::class,
            'system_step' => ProgressType::class,
            'letter_templates' => 'array',
            'sort_order' => 'integer',
        ];
    }

    public function types(): BelongsToMany
    {
        return $this->belongsToMany(Type::class, 'procedure_type');
    }

    /**
     * The letter templates it is limited to, for a letter sent: none, any letter.
     *
     * @return list<int>
     */
    public function letterTemplateIds(): array
    {
        return array_values(array_map('intval', array_filter((array) $this->letter_templates, 'filled')));
    }

    /**
     * The steps Wakeel records by itself to choose from.
     *
     * @return array<string, string>
     */
    public static function systemStepOptions(): array
    {
        return collect(self::SYSTEM_STEPS)->mapWithKeys(fn (ProgressType $type): array => [$type->value => $type->getLabel()])->all();
    }

    /** In the order they happen. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The wording for a step on a date: its first [date] — the one "بتاريخ" opens it with — written as that date;
     * the [brackets] $values has a value for written in (by what is in the brackets); the rest left to be filled in.
     *
     * @param  array<string, string>  $values
     */
    public function wordingOn(?CarbonInterface $date, array $values = []): string
    {
        $wording = trim((string) $this->wording);

        if ($date !== null) {
            $wording = (string) preg_replace('/^(\s*بتاريخ\s*)\[[^\]]*\]/u', '${1}'.$date->format('d/m/Y'), $wording, 1);
        }

        // What is known of the rest — [الموعد], [المطلوب] … from a letter — written in; the others left to fill.
        return (string) preg_replace_callback('/\[([^\]]+)\]/u', function (array $match) use ($values): string {
            $value = trim((string) ($values[trim($match[1])] ?? ''));

            return $value !== '' ? $value : $match[0];
        }, $wording);
    }

    /**
     * A type's procedures to choose from, in groups by section.
     *
     * @return array<string, array<int, string>>
     */
    public static function optionsFor(?Type $type): array
    {
        if ($type === null) {
            return [];
        }

        return self::forType($type)
            ->groupBy(fn (self $procedure): string => (string) $procedure->section)
            ->map(fn (Collection $group): array => $group->pluck('name', 'id')->all())
            ->all();
    }

    /**
     * A type's procedures, in order.
     *
     * @return Collection<int, self>
     */
    public static function forType(Type $type): Collection
    {
        return $type->procedures()->ordered()->get()->toBase();
    }
}
