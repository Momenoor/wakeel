<?php

namespace App\Console\Commands;

use App\Models\CalendarEvent;
use App\Models\MatterMinutes;
use App\Services\MMS\Calendar\CalendarAlarms;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The calendar events that were made twice, found and, with --apply, taken off: the copy the Outlook sync brought
 * in of an event made in Wakeel (the same Outlook id, or the same title at the same time), or the same event saved
 * twice. The one kept is the one made in Wakeel (else the one in Outlook, the one with minutes, the first made);
 * the copy's minutes and matters go to it. The copies are deleted quietly — in Wakeel only, never in Outlook, so
 * no invitation is cancelled — and, kept deleted with their Outlook id, the sync does not bring them back.
 */
class RemoveDuplicateCalendarEvents extends Command
{
    protected $signature = 'calendar:remove-duplicates {--apply : Delete the copies; without it they are only listed}';

    protected $description = 'List (or, with --apply, remove) the calendar events that were made twice';

    public function handle(): int
    {
        $groups = self::groups();

        if ($groups->isEmpty()) {
            $this->info('No calendar event is there twice.');

            return self::SUCCESS;
        }

        $this->table(['Kept', 'Copies', 'Start', 'Title'], $groups->map(fn (Collection $group) => [
            $group->first()->id,
            $group->skip(1)->pluck('id')->implode(', '),
            $group->first()->start_datetime?->format('Y-m-d H:i'),
            mb_strimwidth((string) $group->first()->title, 0, 70, '…'),
        ])->all());

        $copies = $groups->sum(fn (Collection $group) => $group->count() - 1);

        if (! $this->option('apply')) {
            $this->warn($copies.' copies in '.$groups->count().' groups. Run again with --apply to remove them.');

            return self::SUCCESS;
        }

        foreach ($groups as $group) {
            self::merge($group->first(), $group->skip(1));
        }

        $this->info($copies.' copies removed.');

        return self::SUCCESS;
    }

    /**
     * The events there more than once, each group with the one to keep first: by their Outlook id, or by their
     * title and start (to the minute).
     *
     * @return Collection<int, Collection<int, CalendarEvent>>
     */
    public static function groups(): Collection
    {
        $events = CalendarEvent::query()->withCount('minutes')->orderBy('id')->get();
        $parent = [];
        $find = function (int $id) use (&$parent, &$find): int {
            return ($parent[$id] ?? $id) === $id ? $id : ($parent[$id] = $find($parent[$id]));
        };
        $join = function (Collection $same) use (&$parent, $find): void {
            $root = $find($same->first()->id);
            foreach ($same->skip(1) as $event) {
                $parent[$find($event->id)] = $root;
            }
        };

        $events->filter(fn (CalendarEvent $e) => filled($e->outlook_event_id))->groupBy('outlook_event_id')->filter(fn ($g) => $g->count() > 1)->each($join);
        $events->filter(fn (CalendarEvent $e) => $e->start_datetime !== null && trim((string) $e->title) !== '')
            ->groupBy(fn (CalendarEvent $e) => $e->start_datetime->format('Y-m-d H:i').'|'.mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $e->title))))
            ->filter(fn ($g) => $g->count() > 1)
            ->each($join);

        return $events->groupBy(fn (CalendarEvent $e) => $find($e->id))
            ->filter(fn (Collection $group) => $group->count() > 1)
            ->map(fn (Collection $group) => $group->sortBy([
                fn (CalendarEvent $a, CalendarEvent $b) => (int) $a->imported_from_outlook <=> (int) $b->imported_from_outlook,
                fn (CalendarEvent $a, CalendarEvent $b) => (int) blank($a->outlook_event_id) <=> (int) blank($b->outlook_event_id),
                fn (CalendarEvent $a, CalendarEvent $b) => $b->minutes_count <=> $a->minutes_count,
                fn (CalendarEvent $a, CalendarEvent $b) => $a->id <=> $b->id,
            ])->values())
            ->values();
    }

    /**
     * The copies' minutes and matters given to the one kept, its own matter and link too; the copies deleted quietly.
     *
     * @param  Collection<int, CalendarEvent>  $copies
     */
    public static function merge(CalendarEvent $kept, Collection $copies): void
    {
        DB::transaction(function () use ($kept, $copies): void {
            $ids = $copies->pluck('id')->all();

            MatterMinutes::query()->whereIn('calendar_event_id', $ids)->update(['calendar_event_id' => $kept->id]);

            $matters = DB::table('calendar_event_matter')->whereIn('calendar_event_id', $ids)->pluck('matter_id')
                ->merge($copies->pluck('matter_id')->filter())
                ->unique()->values()->all();
            $kept->matters()->syncWithoutDetaching($matters);

            $fill = [];
            if (! $kept->matter_id && ($matter = $copies->pluck('matter_id')->filter()->first())) {
                $fill['matter_id'] = $matter;
            }
            if (blank($kept->online_meeting_url) && ($url = $copies->pluck('online_meeting_url')->filter()->first())) {
                $fill['online_meeting_url'] = $url;
            }
            if ($fill !== []) {
                $kept->forceFill($fill)->saveQuietly();
            }

            foreach ($copies as $copy) {
                try {
                    app(CalendarAlarms::class)->forget($copy);
                } catch (Throwable $e) {
                    report($e);
                }

                $copy->deleteQuietly();
            }
        });
    }
}
