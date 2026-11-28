<?php

namespace Tests\Feature;

use App\Filament\Mms\Resources\Matters\Pages\EditMatter;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\LettersRelationManager;
use App\Jobs\PushCalendarEventToOutlook;
use App\Models\CalendarEvent;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\User;
use App\Services\MMS\Calendar\OutlookCalendarSync;
use App\Services\MMS\Letters\LetterComposer;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An event made for a matter is on the calendar once: not again as its copy brought in from Outlook (the sync
 * running while Wakeel had sent it but not yet saved its Outlook id), not again on Outlook when the push is tried
 * once more, and not offered again for a session date the matter already has an event at.
 */
class CalendarEventDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private const JOIN_URL = 'https://teams.microsoft.com/l/meetup-join/19%3ameeting_abc%40thread.v2/0';

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('en');
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole('super-admin'));
        config(['services.outlook' => [
            'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'user_email' => 'office@firm.ae', 'redirect_uri' => null,
        ]]);
        cache()->forget('outlook_access_token');
    }

    /** @param  array<string, mixed>  $extra */
    private function remote(string $id, string $subject, array $extra = []): array
    {
        $start = now()->addDays(2)->utc()->format('Y-m-d\T10:00:00');

        return [
            'id' => $id,
            'subject' => $subject,
            'start' => ['dateTime' => $start, 'timeZone' => 'UTC'],
            'end' => ['dateTime' => Carbon::parse($start)->addHour()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
            'location' => ['displayName' => 'Microsoft Teams'],
            'isOnlineMeeting' => false,
            'isAllDay' => false,
            ...$extra,
        ];
    }

    /** @param  list<array<string, mixed>>  $remotes */
    private function sync(array $remotes): array
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token']),
            'graph.microsoft.com/*' => Http::response(['value' => $remotes]),
        ]);

        return app(OutlookCalendarSync::class)->sync(now()->subDay(), now()->addMonth());
    }

    private function event(array $attributes = []): CalendarEvent
    {
        return CalendarEvent::create([
            'title' => 'Session',
            'start_datetime' => now()->addDays(2),
            'end_datetime' => now()->addDays(2)->addHour(),
            'type' => 'single',
            ...$attributes,
        ]);
    }

    public function test_an_event_is_put_on_outlook_with_its_own_transaction_id_each_time(): void
    {
        $event = $this->event();
        $sent = [];

        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token']),
            'graph.microsoft.com/*' => function (Request $request) use (&$sent) {
                $sent[] = $request['transactionId'] ?? null;

                return Http::response(['id' => 'outlook-1'], 201);
            },
        ]);

        PushCalendarEventToOutlook::dispatchSync($event->id);

        // The same on every try (Outlook keeps the one event), and naming this event.
        $this->assertSame([$event->outlookTransactionId()], $sent);
        $this->assertSame($event->outlookTransactionId(), $event->fresh()->outlookTransactionId());
        $this->assertTrue($event->is(CalendarEvent::forOutlookTransaction($sent[0])));
        $this->assertSame('outlook-1', $event->fresh()->outlook_event_id);

        // Another event's, or one signed otherwise (another installation, a database started again): not this one.
        $this->assertNotSame($event->outlookTransactionId(), $this->event()->outlookTransactionId());
        $this->assertNull(CalendarEvent::forOutlookTransaction(CalendarEvent::OUTLOOK_TRANSACTION_PREFIX.$event->id.'-0000000000000000'));
    }

    public function test_the_sync_does_not_bring_in_an_event_made_here_whose_outlook_id_is_not_saved_yet(): void
    {
        // Sent to Outlook a moment ago by the queue: its Outlook id not saved yet.
        $event = $this->event(['matter_id' => Matter::factory()->create()->id]);

        $counts = $this->sync([$this->remote('outlook-9', 'Session', ['transactionId' => $event->outlookTransactionId()])]);

        $this->assertSame(1, CalendarEvent::count());
        $this->assertSame('outlook-9', $event->fresh()->outlook_event_id);
        $this->assertTrue($event->fresh()->synced_to_outlook);
        $this->assertFalse($event->fresh()->imported_from_outlook);
        $this->assertSame(0, $counts['added']);
    }

    public function test_a_meeting_just_made_here_with_no_row_yet_is_left_for_it_and_an_old_one_is_brought_in(): void
    {
        $counts = $this->sync([
            // A letter's Teams meeting, its row saved once Teams gives its link.
            $this->remote('just-made', 'Meeting', ['transactionId' => CalendarEvent::newOutlookTransactionId(), 'createdDateTime' => now()->subMinute()->utc()->toIso8601String()]),
            // Made by Wakeel days ago and never saved here: on the calendar as any other.
            $this->remote('long-ago', 'Old meeting', ['transactionId' => CalendarEvent::newOutlookTransactionId(), 'createdDateTime' => now()->subDays(3)->utc()->toIso8601String()]),
            // Made in Outlook itself.
            $this->remote('outlook-own', 'Their meeting'),
        ]);

        $this->assertSame(['long-ago', 'outlook-own'], CalendarEvent::orderBy('outlook_event_id')->pluck('outlook_event_id')->all());
        $this->assertSame(2, $counts['added']);
    }

    public function test_a_letters_teams_meeting_is_one_event_when_the_sync_runs_while_it_waits_for_its_link(): void
    {
        Sleep::fake();
        Filament::setCurrentPanel('admin');

        $matter = Matter::factory()->create(['number' => '571', 'year' => '2009']);
        MatterParty::create(['matter_id' => $matter->id, 'role' => 'party', 'type' => 'plaintiff',
            'party_id' => Party::factory()->create(['name' => 'منى أحمد', 'email' => ['mona@example.com']])->id]);
        $template = LetterTemplate::create([
            'name' => 'دعوة لاجتماع', 'slug' => 'meeting', 'locale' => 'ar', 'category' => 'letter', 'subject' => 'دعوة',
            'inputs' => [
                ['key' => 'meeting_date', 'label' => 'تاريخ الاجتماع', 'type' => 'date'],
                ['key' => 'meeting_time', 'label' => 'الوقت', 'type' => 'time'],
            ],
            'body' => '<p>{{recipients}}</p><p>{{meeting.link}}</p>',
        ]);

        $made = null;
        $synced = false;

        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token']),
            'graph.microsoft.com/*' => function (Request $request) use (&$made, &$synced) {
                // Made — Teams adds the link a moment later.
                if ($request->method() === 'POST' && str_ends_with($request->url(), '/events')) {
                    $made = $request->data();

                    return Http::response(['id' => 'outlook-1', 'onlineMeeting' => null], 201);
                }

                // The calendar, as the sync reads it: the meeting there already.
                if (str_contains($request->url(), '/calendarView')) {
                    return Http::response(['value' => [$this->remote('outlook-1', $made['subject'], [
                        'transactionId' => $made['transactionId'] ?? null,
                        'createdDateTime' => now()->utc()->toIso8601String(),
                    ])]]);
                }

                // Asked for the link: the five-minute sync runs meanwhile.
                if ($request->method() === 'GET' && str_contains($request->url(), '/events/outlook-1')) {
                    if (! $synced) {
                        $synced = true;
                        app(OutlookCalendarSync::class)->sync(now()->subDay(), now()->addMonth());
                    }

                    return Http::response(['id' => 'outlook-1', 'onlineMeeting' => ['joinUrl' => self::JOIN_URL]]);
                }

                return Http::response(['value' => []]);
            },
        ]);

        Livewire::test(LettersRelationManager::class, ['ownerRecord' => $matter, 'pageClass' => ViewMatter::class])
            ->callAction(TestAction::make('issue')->table(), [
                'letter_template_id' => $template->id,
                'recipients' => array_keys(LetterComposer::candidates($matter)),
                'inputs' => ['meeting_date' => now()->addDays(2)->toDateString(), 'meeting_time' => '10:30'],
                'create_meeting' => true,
            ])
            ->assertHasNoFormErrors();

        $this->assertTrue($synced, 'the sync ran while the meeting waited for its link');
        $event = CalendarEvent::withTrashed()->sole();
        $this->assertSame('outlook-1', $event->outlook_event_id);
        $this->assertFalse($event->imported_from_outlook);
        $this->assertSame($matter->id, $event->matter_id);
    }

    public function test_the_copies_already_made_are_listed_and_removed_keeping_the_one_made_here(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token']),
            // Outlook still has the copy sent again.
            'graph.microsoft.com/*' => Http::response(['value' => [$this->remote('o-2', 'Session 1/2026')]]),
        ]);
        $matter = Matter::factory()->create();
        $start = now()->addDays(2)->setTime(10, 0);

        // Made here, and its copy brought in from Outlook by the sync — the same Outlook id.
        $ours = $this->event(['matter_id' => $matter->id, 'title' => 'Session 1/2026', 'start_datetime' => $start, 'outlook_event_id' => 'o-1']);
        $copy = $this->event(['title' => 'Session 1/2026', 'start_datetime' => $start, 'outlook_event_id' => 'o-1', 'imported_from_outlook' => true, 'online_meeting_url' => 'https://teams.test/o-1']);
        $copy->matters()->syncWithoutDetaching([$other = Matter::factory()->create()->id]);
        $minutes = MatterMinutes::forceCreate(['matter_id' => $matter->id, 'calendar_event_id' => $copy->id, 'number' => 1]);
        // A second Outlook event from a send tried again: another id, the same title and time.
        $retry = $this->event(['title' => 'Session  1/2026', 'start_datetime' => $start->copy()->addSeconds(20), 'outlook_event_id' => 'o-2', 'imported_from_outlook' => true]);
        // Another meeting at that time: kept.
        $another = $this->event(['title' => 'Another meeting', 'start_datetime' => $start]);

        // Listed only, without --apply.
        $this->artisan('calendar:remove-duplicates')->assertSuccessful();
        $this->assertSame(4, CalendarEvent::count());

        $this->artisan('calendar:remove-duplicates', ['--apply' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing([$ours->id, $another->id], CalendarEvent::pluck('id')->all());
        $this->assertSoftDeleted($copy);
        $this->assertSoftDeleted($retry);
        $this->assertSame($ours->id, $minutes->fresh()->calendar_event_id);
        $this->assertContains($other, $ours->matters()->pluck('matters.id')->all());
        $this->assertSame('https://teams.test/o-1', $ours->fresh()->online_meeting_url);
        // In Wakeel only: nothing deleted in Outlook.
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');

        // Kept deleted with their Outlook ids: the sync does not bring them back.
        app(OutlookCalendarSync::class)->sync(now()->subDay(), now()->addMonth());
        $this->assertSame(2, CalendarEvent::count());
    }

    public function test_a_session_date_on_the_calendar_among_a_bulk_sessions_matters_is_not_offered_again(): void
    {
        Filament::setCurrentPanel('mms');
        $matter = Matter::factory()->create(['next_session_date' => '2026-11-01 10:00:00', 'level' => 'congestion']);

        // A bulk session: the matter among its matters, not its own.
        $this->event(['type' => 'bulk', 'start_datetime' => '2026-12-05 11:00:00'])->matters()->attach($matter->id);

        Livewire::test(EditMatter::class, ['record' => $matter->getKey()])
            ->fillForm(['next_session_date' => '2026-12-05 11:00'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('mountedActions', []);
    }

    public function test_a_session_date_brought_in_from_outlook_and_linked_is_not_offered_again(): void
    {
        Filament::setCurrentPanel('mms');
        $matter = Matter::factory()->create(['next_session_date' => '2026-11-01 10:00:00', 'level' => 'congestion']);

        // Made in Outlook a few seconds into the minute, linked to the matter by its title.
        $this->event(['start_datetime' => '2026-12-05 11:00:30', 'imported_from_outlook' => true, 'outlook_event_id' => 'x'])
            ->matters()->syncWithoutDetaching([$matter->id]);

        Livewire::test(EditMatter::class, ['record' => $matter->getKey()])
            ->fillForm(['next_session_date' => '2026-12-05 11:00'])
            ->call('save')
            ->assertSet('mountedActions', []);

        // Another time is still offered.
        Livewire::test(EditMatter::class, ['record' => $matter->getKey()])
            ->fillForm(['next_session_date' => '2026-12-06 11:00'])
            ->call('save')
            ->assertActionMounted('confirmCreateCalendarEvent');
    }
}
