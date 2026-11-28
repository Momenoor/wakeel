<?php

namespace App\Services\MMS\Calendar;

use App\Models\CalendarEvent;
use App\Services\MMS\OutlookCalendarService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps Wakeel's calendar in step with the shared Outlook calendar for a
 * window of dates:
 *
 * - an Outlook event not in Wakeel yet is added;
 * - one already here (by its Outlook id) takes Outlook's title, times,
 *   place and meeting link when they changed;
 * - one imported from Outlook that is gone from it, or cancelled there, is
 *   removed here — quietly, without the observer deleting it in Outlook;
 * - every event seen is linked to the matters its title names.
 *
 * Events created in Wakeel and pushed to Outlook are never removed here.
 */
class OutlookCalendarSync
{
    public function __construct(
        private readonly OutlookCalendarService $outlook,
        private readonly EventMatterLinker $linker,
    ) {}

    /**
     * @return array{added: int, updated: int, removed: int, linked: int}
     */
    public function sync(Carbon $from, Carbon $to): array
    {
        $counts = ['added' => 0, 'updated' => 0, 'removed' => 0, 'linked' => 0];
        $seen = [];
        $toLink = [];
        // Links come from here and from CalendarEventObserver (new or
        // renamed events) — counted as what the run added in total.
        $linksBefore = DB::table('calendar_event_matter')->count();

        $remotes = $this->outlook->eventsBetween($from, $to);

        // Their events here, found in one go: one query per event made a
        // sync of a few hundred take eight seconds.
        $locals = collect(array_filter(array_map(fn ($remote) => (string) ($remote['id'] ?? ''), $remotes)))
            ->unique()
            ->chunk(500)
            ->flatMap(fn ($ids) => CalendarEvent::withTrashed()->whereIn('outlook_event_id', $ids->all())->get())
            ->keyBy('outlook_event_id');

        foreach ($remotes as $remote) {
            $id = (string) ($remote['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $local = $locals->get($id);

            if ($remote['isCancelled'] ?? false) {
                continue;
            }

            $seen[] = $id;

            // Deleted in Wakeel on purpose (which also deletes it in Outlook,
            // so this is only a moment's lag): not brought back.
            if ($local?->trashed()) {
                continue;
            }

            $values = $this->valuesFrom($remote);

            // Not found by its Outlook id: one Wakeel made, whose id is not saved here yet — sent a moment ago (the
            // queue's push, a letter's Teams meeting still waiting on its link) — or saved since this run read them.
            // Brought in, it was there twice: the event made and its copy from Outlook.
            if ($local === null) {
                $local = CalendarEvent::withTrashed()->where('outlook_event_id', $id)->first()
                    ?? $this->ownAwaitingItsId($remote, $id);

                if ($local === null && $this->madeHereJustNow($remote)) {
                    continue;
                }

                if ($local !== null) {
                    $locals->put($id, $local);

                    if ($local->trashed()) {
                        continue;
                    }
                }
            }

            if ($local === null) {
                $local = CalendarEvent::create([
                    ...$values,
                    'outlook_event_id' => $id,
                    'imported_from_outlook' => true,
                    'synced_to_outlook' => true,
                    'update_next_session_date' => false,
                    'type' => 'single',
                ]);
                // Found if Outlook lists it again in this run.
                $locals->put($id, $local);
                $counts['added']++;
            } else {
                // An event written in Wakeel keeps its own description —
                // Outlook hands it back as HTML.
                if (! $local->imported_from_outlook) {
                    unset($values['description']);
                }

                $local->fill($values);

                if ($local->isDirty()) {
                    // From Outlook: not sent back to it (CalendarEventObserver::updated()).
                    $local->fromOutlook = true;
                    $local->save();
                    $counts['updated']++;
                }
            }

            $toLink[] = $local;
        }

        // Linked to the matters they name — the matters and the links there are, read at once for all.
        $matters = MatterReferenceMatcher::matterIdsFor(collect($toLink)->flatMap(fn (CalendarEvent $event): array => $event->matterReferences())->all());
        $linked = EventMatterLinker::linkedTo(collect($toLink)->map->getKey()->all());
        foreach ($toLink as $event) {
            $this->linker->link($event, $matters, $linked[$event->getKey()] ?? []);
        }

        // Imported events in the window that Outlook no longer has.
        CalendarEvent::query()
            ->where('imported_from_outlook', true)
            ->whereNotNull('outlook_event_id')
            ->whereBetween('start_datetime', [$from, $to])
            ->whereNotIn('outlook_event_id', $seen)
            ->each(function (CalendarEvent $event) use (&$counts) {
                // Quietly, as Outlook has it gone already (the observer would delete it there again) — but its
                // reminder items in the people's calendars go too, or they would still ring for it.
                try {
                    app(CalendarAlarms::class)->forget($event);
                } catch (\Throwable $e) {
                    Log::warning('Failed to take the reminders of calendar event '.$event->id.' away: '.$e->getMessage());
                }

                $event->deleteQuietly();
                $counts['removed']++;
            });

        $counts['linked'] = max(0, DB::table('calendar_event_matter')->count() - $linksBefore);

        return $counts;
    }

    /**
     * The event here an Outlook event of Wakeel's own was made from (its transactionId names it), still without
     * its Outlook id: given it now — the push saves the same.
     *
     * @param  array<string, mixed>  $remote
     */
    private function ownAwaitingItsId(array $remote, string $id): ?CalendarEvent
    {
        $event = CalendarEvent::forOutlookTransaction($remote['transactionId'] ?? null);

        if ($event === null || filled($event->outlook_event_id)) {
            return null;
        }

        $event->forceFill(['outlook_event_id' => $id, 'synced_to_outlook' => true])->saveQuietly();

        return $event;
    }

    /**
     * Made by Wakeel within the hour, with no row here for it: its row is on its way (a letter's meeting is saved
     * once Teams gives its link), so it is left for that. One older is brought in as any other: its row was never
     * saved (a database started again), and it would not be on the calendar at all.
     *
     * @param  array<string, mixed>  $remote
     */
    private function madeHereJustNow(array $remote): bool
    {
        if (! CalendarEvent::isOursInOutlook($remote['transactionId'] ?? null)) {
            return false;
        }

        $created = filled($remote['createdDateTime'] ?? null) ? Carbon::parse($remote['createdDateTime']) : null;

        return $created === null || $created->greaterThan(now()->subHour());
    }

    /**
     * @param  array<string, mixed>  $remote
     * @return array<string, mixed>
     */
    private function valuesFrom(array $remote): array
    {
        return [
            'title' => mb_substr(trim((string) ($remote['subject'] ?? '')) ?: __('(no title)'), 0, 255),
            // Graph's dateTime is wall-clock time in its timeZone (UTC by
            // default) — see OutlookCalendarService::graphDateTimeToApp().
            'start_datetime' => $this->outlook->graphDateTimeToApp($remote['start']),
            'end_datetime' => isset($remote['end']) ? $this->outlook->graphDateTimeToApp($remote['end']) : null,
            'location' => mb_substr((string) ($remote['location']['displayName'] ?? ''), 0, 255),
            'description' => $remote['body']['content'] ?? null,
            'is_teams_meeting' => (bool) ($remote['isOnlineMeeting'] ?? false),
            'online_meeting_url' => $remote['onlineMeeting']['joinUrl'] ?? null,
            'is_all_day' => (bool) ($remote['isAllDay'] ?? false),
        ];
    }
}
