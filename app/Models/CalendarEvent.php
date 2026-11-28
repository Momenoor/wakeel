<?php

namespace App\Models;

use App\Enums\CalendarEventSource;
use App\Models\Concerns\AnnouncesChanges;
use App\Observers\CalendarEventObserver;
use App\Services\MMS\Calendar\MatterReferenceMatcher;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

#[ObservedBy(CalendarEventObserver::class)]
class CalendarEvent extends Model
{
    use AnnouncesChanges;
    use LogsActivity;
    use SoftDeletes;

    /** Its appointments: on the matter's history. */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['matter_id', 'title', 'start_datetime', 'location'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** What an event changed in Wakeel puts on Outlook (CalendarEventObserver::updated()). */
    public const OUTLOOK_FIELDS = ['title', 'start_datetime', 'end_datetime', 'location', 'description'];

    /** This save brings Outlook's own values (OutlookCalendarSync): nothing to send back. Not a column. */
    public bool $fromOutlook = false;

    protected $fillable = [
        'matter_id',
        'outlook_event_id',
        'title',
        'ignored_references',
        'description',
        'start_datetime',
        'end_datetime',
        'location',
        'type',
        'update_next_session_date',
        'synced_to_outlook',
        'imported_from_outlook',
        'is_teams_meeting',
        'online_meeting_url',
        'attendance',
        'attendance_read_at',
        'teams_ready_at',
        'created_by',
        'is_all_day',
    ];

    protected $casts = [
        'start_datetime' => 'datetime',
        'end_datetime' => 'datetime',
        'update_next_session_date' => 'boolean',
        'synced_to_outlook' => 'boolean',
        'imported_from_outlook' => 'boolean',
        'is_teams_meeting' => 'boolean',
        'is_all_day' => 'boolean',
        'ignored_references' => 'array',
        // Who joined its Teams call, and when (TeamsAttendance).
        'attendance' => 'array',
        'attendance_read_at' => 'datetime',
        // When Teams took it as asked: recording by itself, its co-organizers (OutlookCalendarService::prepare()).
        'teams_ready_at' => 'datetime',
    ];

    /**
     * The matter numbers its title names, less the ones marked as not that
     * matter for this event.
     *
     * @return list<array{number: string, year: int}>
     */
    public function matterReferences(): array
    {
        $ignored = $this->ignored_references ?? [];

        return array_values(array_filter(
            MatterReferenceMatcher::references($this->title),
            fn (array $ref): bool => ! in_array(MatterReferenceMatcher::key($ref), $ignored, true),
        ));
    }

    /** What every Outlook event made by Wakeel carries as its transactionId: the sync knows it for its own. */
    public const OUTLOOK_TRANSACTION_PREFIX = 'wakeel-';

    /**
     * The transactionId this event is put on Outlook with: the same each time it is sent, so a second try (the
     * queue trying again after Microsoft took too long to answer, two pushes at once) is the same Outlook event,
     * not a second one; and it names this event, for the sync to find it by (OutlookCalendarSync) before its
     * Outlook id is saved here. Signed with the app key and its creation time: another installation, or a database
     * started again whose ids come round once more, never takes it for its own.
     */
    public function outlookTransactionId(): string
    {
        return self::OUTLOOK_TRANSACTION_PREFIX.$this->getKey().'-'.substr(hash_hmac('sha256', $this->getKey().'|'.$this->created_at?->getTimestamp(), (string) config('app.key')), 0, 16);
    }

    /** A transactionId for an Outlook event made before its row here (a letter's meeting, LetterMeeting). */
    public static function newOutlookTransactionId(): string
    {
        return self::OUTLOOK_TRANSACTION_PREFIX.'new-'.Str::uuid();
    }

    /** Whether an Outlook event was made by Wakeel: its transactionId is one of ours. */
    public static function isOursInOutlook(?string $transactionId): bool
    {
        return is_string($transactionId) && str_starts_with($transactionId, self::OUTLOOK_TRANSACTION_PREFIX);
    }

    /** The event here an Outlook transactionId names (outlookTransactionId()) — null for another's, or none. */
    public static function forOutlookTransaction(?string $transactionId): ?self
    {
        if (! self::isOursInOutlook($transactionId) || ! preg_match('/^'.preg_quote(self::OUTLOOK_TRANSACTION_PREFIX, '/').'(\d+)-/', $transactionId, $m)) {
            return null;
        }

        $event = self::withTrashed()->find((int) $m[1]);

        return $event && hash_equals($event->outlookTransactionId(), $transactionId) ? $event : null;
    }

    /** Its alarms, for each person and time (App\Services\MMS\Calendar\CalendarAlarms). */
    public function alerts(): HasMany
    {
        return $this->hasMany(CalendarEventAlert::class);
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    /**
     * The events someone may see: every one, for whoever may see every matter; else those of the matters they may
     * see — by the matter on the event or any linked to it — and those of no matter at all (a holiday, a meeting).
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        $ids = Matter::visibleIds($user);

        if ($ids === null) {
            return;
        }

        $query->where(fn (Builder $q) => $q
            ->whereIn('calendar_events.matter_id', $ids)
            ->orWhereHas('matters', fn (Builder $matters) => $matters->whereIn('matters.id', $ids))
            ->orWhere(fn (Builder $none) => $none->whereNull('calendar_events.matter_id')->whereDoesntHave('matters')));
    }

    /** Whether someone may see this event: one of no matter, or of a matter they may view (scopeVisibleTo()). */
    public function isVisibleTo(?User $user): bool
    {
        if (! Matter::restrictedFor($user)) {
            return true;
        }

        $linked = collect([$this->matter])->merge($this->matters)->filter();

        return $linked->isEmpty() || $linked->contains(fn (Matter $matter): bool => $user->can('view', $matter));
    }

    public function matters(): BelongsToMany
    {
        return $this->belongsToMany(Matter::class, 'calendar_event_matter')->using(CalendarEventMatter::class);
    }

    /** The minutes of the meeting, when it has some. */
    public function minutes(): HasMany
    {
        return $this->hasMany(MatterMinutes::class, 'calendar_event_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Made in the system, or outside it (Outlook, Teams, a phone) and brought in by the sync. */
    public function source(): CalendarEventSource
    {
        return $this->imported_from_outlook ? CalendarEventSource::OUTSIDE : CalendarEventSource::SYSTEM;
    }

    public function scopeNotImportedFromOutlook(Builder $query): Builder
    {
        return $query->where('imported_from_outlook', false);
    }
}
