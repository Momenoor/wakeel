<?php

namespace Tests\Feature\Letters;

use App\Filament\Mms\Resources\Matters\Pages\RecordMinutes;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\MinutesRelationManager;
use App\Filament\Mms\Resources\Matters\Schemas\MinutesRecordForm;
use App\Models\CalendarEvent;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The meeting of a matter's minutes picked from the matter's calendar — preparing them, or later while recording
 * the meeting: its date, time and Teams link filled in.
 */
class MinutesMeetingPickTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://teams.microsoft.com/l/meetup-join/picked';

    private Matter $matter;

    private CalendarEvent $meeting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create()->assignRole(
            Role::firstOrCreate(['name' => config('filament-shield.super_admin.name', 'super_admin'), 'guard_name' => 'web'])
        ));
        Filament::setCurrentPanel('admin');

        $this->matter = Matter::factory()->create(['number' => '3153', 'year' => '2026']);
        // On the calendar among a bulk session's matters, not as its own.
        $this->meeting = CalendarEvent::create(['title' => 'اجتماع خبرة', 'type' => 'bulk',
            'start_datetime' => '2026-12-10 11:30:00', 'end_datetime' => '2026-12-10 12:30:00', 'online_meeting_url' => self::LINK]);
        $this->meeting->matters()->syncWithoutDetaching([$this->matter->id]);
    }

    private function minutes(array $extra = []): MatterMinutes
    {
        return MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1,
            'meeting_at' => '2026-12-01 09:00:00',
            'status' => MatterMinutes::DRAFT,
            ...$extra,
        ]);
    }

    public function test_new_minutes_take_the_date_and_link_of_the_meeting_picked(): void
    {
        Livewire::test(MinutesRelationManager::class, ['ownerRecord' => $this->matter, 'pageClass' => ViewMatter::class])
            ->mountAction(TestAction::make('newMinutes')->table())
            ->fillForm(['calendar_event_id' => null, 'meeting_at' => '2026-12-01 09:00:00', 'meeting_link' => null])
            ->fillForm(['calendar_event_id' => $this->meeting->id])
            ->assertSchemaStateSet(['meeting_at' => '2026-12-10 11:30', 'meeting_link' => self::LINK])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $minutes = MatterMinutes::sole();
        $this->assertSame($this->meeting->id, $minutes->calendar_event_id);
        $this->assertSame('2026-12-10 11:30:00', $minutes->meeting_at->format('Y-m-d H:i:s'));
        $this->assertSame(self::LINK, $minutes->meeting_link);
    }

    public function test_the_meeting_is_picked_while_recording_it(): void
    {
        $minutes = $this->minutes();

        Livewire::test(RecordMinutes::class, ['record' => $this->matter->getRouteKey(), 'minutes' => $minutes->getKey()])
            ->assertSet('data.calendar_event_id', null)
            ->set('data.calendar_event_id', $this->meeting->id)
            ->assertSet('data.meeting_link', self::LINK)
            ->assertSet('data.meeting_at', '2026-12-10 11:30')
            ->call('save');

        $minutes->refresh();
        $this->assertSame($this->meeting->id, $minutes->calendar_event_id);
        $this->assertSame('2026-12-10 11:30:00', $minutes->meeting_at->format('Y-m-d H:i:s'));
        $this->assertSame(self::LINK, $minutes->meeting_link);
        $this->assertSame(self::LINK, $minutes->joinUrl());
    }

    public function test_only_the_matters_own_meetings_are_offered_and_kept(): void
    {
        $elsewhere = CalendarEvent::create(['matter_id' => Matter::factory()->create()->id, 'title' => 'Another matter', 'type' => 'single', 'start_datetime' => '2026-12-11 10:00:00']);
        $minutes = $this->minutes(['calendar_event_id' => $this->meeting->id]);

        $page = Livewire::test(RecordMinutes::class, ['record' => $this->matter->getRouteKey(), 'minutes' => $minutes->getKey()])
            // Its meeting already: its link shown with it.
            ->assertSet('data.calendar_event_id', $this->meeting->id)
            ->assertSet('data.meeting_link', self::LINK);

        $this->assertSame([$this->meeting->id], array_keys(MinutesRecordForm::meetingOptions($this->matter)));

        // Another matter's, sent all the same: not taken.
        $page->set('data.calendar_event_id', $elsewhere->id)->call('save');
        $this->assertNotSame($elsewhere->id, $minutes->fresh()->calendar_event_id);
    }
}
