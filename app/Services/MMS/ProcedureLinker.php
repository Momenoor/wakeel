<?php

namespace App\Services\MMS;

use App\Enums\ProgressType;
use App\Models\BulkMailCampaign;
use App\Models\Matter;
use App\Models\MatterEmail;
use App\Models\MatterLetter;
use App\Models\MatterMinutes;
use App\Models\MatterProgress;
use App\Models\Procedure;
use App\Models\Type;
use App\Services\MMS\Letters\LetterMeeting;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The steps Wakeel records by itself (a letter sent, a meeting held, its minutes sent, the initial report …) put down
 * as the matter type's procedure they are — the one whose "done by Wakeel" is that step: for a letter, the one limited
 * to its template, else the only one not limited to any. When it cannot tell (two procedures could be it), the step
 * is left for the user to say which. A step already linked — by hand or before — is left as it is. Linked, it has the
 * procedure's wording for the report, on its date, with what its letter says — the meeting's date, what is asked for,
 * whom it went to — written in.
 */
class ProcedureLinker
{
    public static function link(MatterProgress $step): void
    {
        if (! $step->isAutomatic() || $step->type === null) {
            return;
        }

        if ($step->procedure_id === null) {
            $type = Type::remembered($step->matter?->type_id);

            if ($type === null || ($procedure = self::procedureFor($type, $step)) === null) {
                return;
            }

            $step->forceFill(['procedure_id' => $procedure->getKey()])->setRelation('procedure', $procedure);
        }

        // Its wording for the report, once: on the step's date, with what its letter says written in.
        if (blank($step->wording) && filled($step->procedure?->wording)) {
            $step->forceFill(['wording' => $step->procedure->wordingOn($step->happened_at, self::values($step))]);
        }

        if ($step->isDirty()) {
            $step->saveQuietly();
        }
    }

    /**
     * What an automatic step's source says, by the [brackets] of a procedure's wording it fills — whatever the action:
     *  - a letter sent: its meeting's date and time ([الموعد]), the items it asks for ([المطلوب]), whom it went to
     *    ([الأطراف], [الطرف]), its subject ([الموضوع]) and each of its fields by its label ([label]);
     *  - a meeting held: who attended ([الصفة], [الحاضرون]) and who did not ([الطرف], [الغائبون]);
     *  - minutes sent: whom they went to ([الطرف], [الأطراف]);
     *  - an email come in or a reply: who sent it ([الطرف], [الجهة]), its subject ([الموضوع]) and the files it came
     *    with ([المستند المستكمل], [المرفقات]);
     *  - an email to the parties: whom it reached ([الطرف], [الأطراف]) and its subject ([الموضوع]).
     *
     * @return array<string, string>
     */
    public static function values(MatterProgress $step): array
    {
        $source = $step->source;

        return match (true) {
            $source instanceof MatterLetter => self::letterValues($source),
            $source instanceof MatterMinutes && $step->type === ProgressType::MINUTES_SENT => self::minutesSentValues($source, $step),
            $source instanceof MatterMinutes => self::meetingValues($source),
            $source instanceof MatterEmail => self::emailValues($source),
            $source instanceof BulkMailCampaign => self::bulkMailValues($source),
            default => [],
        };
    }

    /** @return array<string, string> */
    private static function meetingValues(MatterMinutes $minutes): array
    {
        $attendees = collect($minutes->attendees ?? [])->filter(fn ($attendee): bool => is_array($attendee) && filled($attendee['name'] ?? null));
        $who = fn ($group): string => $group->map(fn (array $a): string => filled($a['capacity'] ?? null) ? trim($a['capacity']).' ('.trim($a['name']).')' : trim($a['name']))
            ->unique()->implode('، ');
        $present = $who($attendees->filter(fn (array $a): bool => ! empty($a['present'])));
        $absent = $who($attendees->filter(fn (array $a): bool => empty($a['present'])));

        return array_filter(['الصفة' => $present, 'الحاضرون' => $present, 'الطرف' => $absent, 'الغائبون' => $absent], 'filled');
    }

    /** @return array<string, string> */
    private static function minutesSentValues(MatterMinutes $minutes, MatterProgress $step): array
    {
        // That day's sending.
        $names = $minutes->deliveries()->whereNotNull('sent_at')->whereDate('sent_at', $step->happened_at)->pluck('name')
            ->map(fn ($name): string => trim((string) $name))->filter()->unique()->implode('، ');

        return array_filter(['الطرف' => $names, 'الأطراف' => $names], 'filled');
    }

    /** @return array<string, string> */
    private static function emailValues(MatterEmail $email): array
    {
        $from = trim((string) $email->from);
        $files = collect((array) $email->files)->map(fn ($file): string => trim((string) (is_array($file) ? ($file['name'] ?? '') : $file)))->filter()->implode('، ');

        return array_filter(['الطرف' => $from, 'الجهة' => $from, 'الموضوع' => trim((string) $email->subject), 'المستند المستكمل' => $files, 'المرفقات' => $files], 'filled');
    }

    /** @return array<string, string> */
    private static function bulkMailValues(BulkMailCampaign $campaign): array
    {
        $names = $campaign->recipients()->whereNotNull('sent_at')->pluck('name')
            ->map(fn ($name): string => trim((string) $name))->filter()->unique()->implode('، ');

        return array_filter(['الطرف' => $names, 'الأطراف' => $names, 'الموضوع' => trim((string) ($campaign->subject ?: $campaign->name))], 'filled');
    }

    /** @return array<string, string> */
    private static function letterValues(MatterLetter $letter): array
    {

        $inputs = (array) $letter->inputs;
        $fields = collect($letter->template?->inputs ?? [])->filter(fn ($input): bool => is_array($input) && filled($input['key'] ?? null));
        $text = fn (array $field): string => self::text($field, $inputs[$field['key']] ?? null);
        $values = [];

        foreach ($fields as $field) {
            if (filled($field['label'] ?? null) && ($value = $text($field)) !== '') {
                $values[trim((string) $field['label'])] = $value;
            }
        }

        $meeting = LetterMeeting::fields($letter->template);
        $date = $meeting['date'] ?? null ? self::text(['type' => 'date'], $inputs[$meeting['date']] ?? null) : '';
        $time = $meeting['time'] ?? null ? trim((string) ($inputs[$meeting['time']] ?? '')) : '';
        if ($date !== '') {
            $values['الموعد'] = $time !== '' ? $date.' الساعة '.$time : $date;
        }

        $items = $fields->filter(fn (array $field): bool => ($field['type'] ?? null) === 'items')->map($text)->filter()->implode('، ');
        if ($items !== '') {
            $values['المطلوب'] = $items;
        }

        $recipients = $letter->recipients()->get();
        $reached = $recipients->whereNotNull('delivered_at')->isNotEmpty() ? $recipients->whereNotNull('delivered_at') : $recipients;
        $parties = $reached->map(fn ($recipient): string => filled($recipient->role) ? trim($recipient->role).' ('.trim((string) $recipient->name).')' : trim((string) $recipient->name))
            ->filter()->unique()->implode('، ');
        if ($parties !== '') {
            $values['الأطراف'] = $parties;
            $values['الطرف'] = $parties;
        }

        if (filled($letter->subject)) {
            $values['الموضوع'] ??= trim((string) $letter->subject);
        }

        return $values;
    }

    /** A letter field's value as words: a date as d/m/Y, a list (items) one after another. */
    private static function text(array $field, mixed $value): string
    {
        if (is_array($value)) {
            return collect($value)->map(fn ($item): string => is_scalar($item) ? trim((string) $item) : '')->filter()->implode('، ');
        }

        $value = trim((string) $value);

        if ($value !== '' && ($field['type'] ?? null) === 'date') {
            try {
                return Carbon::parse($value)->format('d/m/Y');
            } catch (\Throwable) {
                return $value;
            }
        }

        return $value;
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
            ->where(fn ($query) => $query->whereNull('procedure_id')->orWhereNull('wording'))
            ->whereNotNull('source_type')
            ->whereIn('type', collect(Procedure::SYSTEM_STEPS)->map->value->all())
            ->whereHas('matter', fn ($query) => $query->whereIn('type_id', $types))
            ->with(['matter:id,type_id', 'source', 'procedure'])
            ->chunkById(200, function ($steps) use (&$linked): void {
                foreach ($steps as $step) {
                    $before = $step->procedure_id;
                    self::link($step);
                    $linked += $before === null && $step->procedure_id !== null ? 1 : 0;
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
