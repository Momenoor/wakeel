<?php

namespace App\Services\MMS;

use App\Models\Matter;
use App\Models\MatterLetter;
use App\Models\MatterProgress;
use App\Models\Procedure;
use App\Models\Type;
use Illuminate\Support\Collection;

/**
 * The steps Wakeel records by itself (a letter sent, a meeting held, its minutes sent, the initial report …) put down
 * as the matter type's procedure they are — the one whose "done by Wakeel" is that step: for a letter, the one limited
 * to its template, else the only one not limited to any. When it cannot tell (two procedures could be it), the step
 * is left for the user to say which. A step already linked — by hand or before — is left as it is.
 */
class ProcedureLinker
{
    public static function link(MatterProgress $step): void
    {
        if ($step->procedure_id !== null || ! $step->isAutomatic() || $step->type === null) {
            return;
        }

        $type = Type::remembered($step->matter?->type_id);

        if ($type === null || ($procedure = self::procedureFor($type, $step)) === null) {
            return;
        }

        $step->forceFill(['procedure_id' => $procedure->getKey()])->saveQuietly();
    }

    /** The type's procedure an automatic step is, if it can tell. */
    public static function procedureFor(Type $type, MatterProgress $step): ?Procedure
    {
        $candidates = Procedure::forType($type)->filter(fn (Procedure $procedure): bool => $procedure->system_step === $step->type);

        if ($candidates->isEmpty()) {
            return null;
        }

        $templateId = $step->source instanceof MatterLetter ? (int) $step->source->letter_template_id : null;

        if ($templateId) {
            $forTemplate = $candidates->first(fn (Procedure $procedure): bool => in_array($templateId, $procedure->letterTemplateIds(), true));

            if ($forTemplate) {
                return $forTemplate;
            }
        }

        $any = $candidates->filter(fn (Procedure $procedure): bool => $procedure->letterTemplateIds() === []);

        return $any->count() === 1 ? $any->first() : null;
    }

    /**
     * The automatic steps not linked yet, linked where they can be — after the procedures change, and once for the
     * steps there were. How many were linked.
     */
    public static function linkAll(): int
    {
        $types = Type::query()->whereHas('procedures', fn ($query) => $query->whereNotNull('system_step'))->pluck('id');

        if ($types->isEmpty()) {
            return 0;
        }

        $linked = 0;

        MatterProgress::query()
            ->whereNull('procedure_id')
            ->whereNotNull('source_type')
            ->whereIn('type', collect(Procedure::SYSTEM_STEPS)->map->value->all())
            ->whereHas('matter', fn ($query) => $query->whereIn('type_id', $types))
            ->with(['matter:id,type_id', 'source'])
            ->chunkById(200, function ($steps) use (&$linked): void {
                foreach ($steps as $step) {
                    self::link($step);
                    $linked += $step->procedure_id !== null ? 1 : 0;
                }
            });

        return $linked;
    }

    /**
     * A matter's procedures, each with the steps done as it (newest last), in the order they happen.
     *
     * @return Collection<int, array{procedure: Procedure, steps: Collection<int, MatterProgress>}>
     */
    public static function checklist(Matter $matter): Collection
    {
        if (! $matter->type) {
            return collect();
        }

        $steps = $matter->progress()->whereNotNull('procedure_id')->orderBy('happened_at')->get()->groupBy('procedure_id');

        return Procedure::forType($matter->type)->map(fn (Procedure $procedure): array => [
            'procedure' => $procedure,
            'steps' => $steps->get($procedure->getKey(), collect()),
        ])->values();
    }
}
