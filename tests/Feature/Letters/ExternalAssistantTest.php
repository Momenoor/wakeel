<?php

namespace Tests\Feature\Letters;

use App\Filament\Mms\Resources\Matters\Pages\EditMatter;
use App\Filament\Mms\Resources\Matters\Pages\RecordMinutes;
use App\Filament\Mms\Resources\Matters\Schemas\MatterForm;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\User;
use App\Services\MMS\Letters\LetterComposer;
use App\Services\MMS\Letters\MinutesService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An external expert's assistant (مساعد الخبير الخارجي): on the matter an expert of type external assistant
 * linked to the external expert they assist, and in the minutes listed with that expert.
 */
class ExternalAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Matter $matter;

    private Party $company;

    private Party $expert;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create()->assignRole(
            Role::firstOrCreate(['name' => config('filament-shield.super_admin.name', 'super_admin'), 'guard_name' => 'web'])
        ));
        Filament::setCurrentPanel('admin');

        $this->matter = Matter::factory()->create(['number' => '3153', 'year' => '2026', 'commissioning' => 'committee', 'level' => 'congestion', 'next_session_date' => '2026-12-20 10:00:00']);
        $this->company = Party::factory()->create(['name' => 'المهاد لخدمات صيانة السفن', 'phone' => []]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'party', 'type' => 'plaintiff', 'party_id' => $this->company->id]);
        $this->expert = Party::factory()->create(['name' => 'خالد الخبير', 'role' => ['role' => ['expert'], 'type' => ['external']]]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'expert', 'type' => 'external', 'party_id' => $this->expert->id]);
    }

    private function minutes(): MatterMinutes
    {
        return MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);
    }

    private function recordPage(MatterMinutes $minutes): Testable
    {
        return Livewire::test(RecordMinutes::class, ['record' => $this->matter->getRouteKey(), 'minutes' => $minutes->getKey()]);
    }

    private function assistant(?int $assists): Party
    {
        $assistant = Party::factory()->create(['name' => 'سارة المساعدة', 'role' => ['role' => ['expert'], 'type' => ['external-assistant']]]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'expert', 'type' => 'external-assistant', 'party_id' => $assistant->id, 'assists_party_id' => $assists]);

        return $assistant;
    }

    public function test_an_external_assistant_on_the_matter_is_linked_to_the_external_expert_they_assist(): void
    {
        Filament::setCurrentPanel('mms');
        $assistant = $this->assistant(null);
        $row = MatterParty::where('party_id', $assistant->id)->sole();

        // Whom they can assist: the external experts picked on the form.
        $this->assertSame([$this->expert->id => 'خالد الخبير'], MatterForm::externalExpertOptions([
            ['type' => 'certified', 'party_id' => 7358],
            ['type' => 'external', 'party_id' => $this->expert->id],
            ['type' => 'external-assistant', 'party_id' => $assistant->id],
        ]));

        Livewire::test(EditMatter::class, ['record' => $this->matter->getKey()])
            ->set('data.expertsOnly.record-'.$row->id.'.assists_party_id', $this->expert->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($this->expert->id, (int) $row->fresh()->assists_party_id);
        $this->assertSame('خالد الخبير', $row->fresh()->assists->name);
    }

    public function test_the_minutes_offer_the_external_expert_followed_by_their_assistant(): void
    {
        $assistant = $this->assistant($this->expert->id);
        $minutes = $this->minutes();

        $lines = collect(MinutesService::attendeeCandidates($minutes))->keyBy('party_id');
        $this->assertSame(['الخبير الخارجي', null, null], [$lines[$this->expert->id]['capacity'], $lines[$this->expert->id]['represents'], $lines[$this->expert->id]['as']]);
        $this->assertSame(
            ['مساعد الخبير الخارجي (الأستاذ/ خالد الخبير)', $this->expert->id, MinutesService::EXTERNAL_ASSISTANT],
            [$lines[$assistant->id]['capacity'], $lines[$assistant->id]['represents'], $lines[$assistant->id]['as']],
        );
        // The assistant right after their expert.
        $order = collect(MinutesService::attendeeCandidates($minutes))->pluck('party_id')->all();
        $this->assertSame(array_search($this->expert->id, $order, true) + 1, array_search($assistant->id, $order, true));

        // The external expert can be attended with, as their assistant.
        $this->assertSame('الأستاذ/ خالد الخبير - الخبير الخارجي', MinutesService::externalExperts($minutes)[$this->expert->id]);
        $this->assertArrayHasKey(MinutesService::EXTERNAL_ASSISTANT, MinutesService::attendeeRoles());
    }

    public function test_an_assistant_added_at_the_meeting_with_the_external_expert_is_kept_as_their_external_assistant(): void
    {
        $minutes = $this->minutes();

        $this->recordPage($minutes)
            ->set('data.attendees.new', ['present' => true, 'title' => 'الأستاذة/', 'name' => 'منى المساعدة'])
            ->set('data.attendees.new.represents', $this->expert->id)
            // With the external expert: their assistant, the capacity following.
            ->assertSet('data.attendees.new.as', MinutesService::EXTERNAL_ASSISTANT)
            ->assertSet('data.attendees.new.capacity', 'مساعد الخبير الخارجي (الأستاذ/ خالد الخبير)')
            ->call('save')
            ->assertHasNoFormErrors();

        $assistant = Party::where('name', 'منى المساعدة')->sole();
        // An expert of type external assistant, on the matter assisting the external expert — not an attendee.
        $this->assertTrue(Party::query()->withRole('expert', 'external-assistant')->whereKey($assistant->id)->exists());
        $this->assertNull($assistant->parent_id);
        $row = MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $assistant->id])->sole();
        $this->assertEquals(['expert', 'external-assistant', null, $this->expert->id], array_values($row->only(['role', 'type', 'parent_id', 'assists_party_id'])));
        $this->assertContains($assistant->id, $this->matter->fresh()->expertsOnly->pluck('party_id')->all());
        $this->assertSame(0, $this->matter->attendeesOnly()->count());

        // Saving again adds no one.
        $this->recordPage($minutes->fresh())->call('save');
        $this->assertSame(1, MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $assistant->id])->count());
    }

    public function test_an_attendee_already_on_the_matter_becomes_the_external_assistant(): void
    {
        $person = Party::factory()->create(['name' => 'سالم', 'role' => ['role' => ['attendee']]]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'attendee', 'type' => 'attendee', 'party_id' => $person->id]);
        $minutes = $this->minutes();

        MinutesService::saveRecorded($minutes, ['attendees' => [
            ['present' => true, 'name' => 'سالم', 'party_id' => $person->id, 'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT],
        ]]);
        MinutesService::registerAttendees($minutes->fresh());

        $row = MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $person->id])->sole();
        $this->assertEquals(['expert', 'external-assistant', $this->expert->id], array_values($row->only(['role', 'type', 'assists_party_id'])));
        $this->assertEqualsCanonicalizing(['attendee', 'expert'], $person->fresh()->role['role']);
        $this->assertSame(['external-assistant'], $person->fresh()->role['type']);
    }

    public function test_picking_the_matters_external_assistant_puts_them_with_their_expert(): void
    {
        $assistant = $this->assistant($this->expert->id);
        $minutes = $this->minutes();

        $this->recordPage($minutes)
            ->set('data.attendees.new', ['present' => true])
            ->set('data.attendees.new.party_id', $assistant->id)
            ->assertSet('data.attendees.new.represents', $this->expert->id)
            ->assertSet('data.attendees.new.as', MinutesService::EXTERNAL_ASSISTANT)
            ->assertSet('data.attendees.new.capacity', 'مساعد الخبير الخارجي (الأستاذ/ خالد الخبير)')
            // Standing for a party instead: their agent again.
            ->set('data.attendees.new.represents', $this->company->id)
            ->assertSet('data.attendees.new.as', 'agent');
    }

    public function test_the_assistant_is_listed_under_their_expert_in_the_minutes(): void
    {
        $attendees = [
            ['present' => true, 'name' => 'سارة', 'capacity' => 'مساعد الخبير الخارجي (الأستاذ/ خالد الخبير)', 'party_id' => 9, 'represents' => 7, 'as' => MinutesService::EXTERNAL_ASSISTANT],
            ['present' => true, 'name' => 'أحمد', 'capacity' => 'المدعي', 'party_id' => 1],
            ['present' => true, 'name' => 'خالد الخبير', 'capacity' => 'الخبير الخارجي', 'party_id' => 7],
        ];

        // However the lines were ordered, the expert then their assistant.
        $this->assertSame(
            '<p><strong>الخبير الخارجي:</strong></p><p>1 خالد الخبير</p>'
            .'<p><strong>مساعد الخبير الخارجي (الأستاذ/ خالد الخبير):</strong></p><p>2 سارة</p>'
            .'<p><strong>المدعي:</strong></p><p>3 أحمد</p>',
            LetterComposer::attendeesHtml($attendees, ['line' => '{{attendee.number}} {{attendee.name}}'], true),
        );
    }

    public function test_an_external_assistant_put_on_the_minutes_is_introduced_beside_the_experts_own_assistant(): void
    {
        $own = Party::factory()->create(['name' => 'عمرو', 'legal_name' => null]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'expert', 'type' => 'assistant', 'party_id' => $own->id]);
        $minutes = $this->minutes();
        $minutes->update(['opening' => '{{matter.assistants.introduction}}', 'attendees' => [
            ['present' => true, 'name' => 'عمرو', 'party_id' => $own->id],
            // Added at the meeting with the external expert, not saved yet: on no matter row.
            ['present' => true, 'name' => 'منى المساعدة', 'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT],
            ['present' => true, 'name' => 'أحمد', 'represents' => $this->company->id, 'as' => 'agent'],
        ]]);

        $values = MinutesService::composer($minutes->fresh())->values();

        $this->assertSame('كما قاموا بتعريف مساعدي لجنة الخبرة وهم الأستاذ/ عمرو والأستاذ/ منى المساعدة', $values['matter.assistants.introduction']);
        $this->assertSame('2', $values['matter.assistants.count']);
        $this->assertStringContainsString('كما قاموا بتعريف مساعدي لجنة الخبرة وهم الأستاذ/ عمرو والأستاذ/ منى المساعدة', $values['minutes.opening']);
    }

    public function test_an_external_assistant_on_the_matter_and_on_the_minutes_is_introduced_once_after_the_experts_own(): void
    {
        // The external expert's assistant put on the matter first, the expert's own after.
        $external = $this->assistant($this->expert->id);
        $external->update(['legal_name' => null]);
        $own = Party::factory()->create(['name' => 'عمرو', 'legal_name' => null]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'expert', 'type' => 'assistant', 'party_id' => $own->id]);
        $minutes = $this->minutes();
        $minutes->update(['attendees' => [
            ['present' => true, 'name' => 'سارة المساعدة', 'party_id' => $external->id, 'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT],
            // The same typed again by hand: still once.
            ['present' => false, 'name' => ' سارة  المساعدة ', 'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT],
        ]]);

        $values = MinutesService::composer($minutes->fresh())->values();

        $this->assertSame('كما قاموا بتعريف مساعدي لجنة الخبرة وهم الأستاذ/ عمرو والأستاذ/ سارة المساعدة', $values['matter.assistants.introduction']);
        $this->assertSame('الأستاذ/ عمرو والأستاذ/ سارة المساعدة', $values['matter.assistants.titled']);
        $this->assertSame('2', $values['matter.assistants.count']);
    }

    public function test_an_external_assistant_added_at_the_meeting_and_saved_stays_introduced(): void
    {
        $minutes = $this->minutes();
        $minutes->update(['opening' => '{{matter.assistants.introduction}}']);

        $this->recordPage($minutes->fresh())
            ->set('data.attendees.new', ['present' => true])
            ->set('data.attendees.new.name', 'منى المساعدة')
            ->set('data.attendees.new.represents', $this->expert->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $values = MinutesService::composer($minutes->fresh())->values();

        $this->assertSame('كما قاموا بتعريف مساعد لجنة الخبرة الأستاذ/ منى المساعدة', $values['matter.assistants.introduction']);
        $this->assertSame('1', $values['matter.assistants.count']);
    }

    public function test_an_external_assistant_is_introduced_and_not_listed_among_the_attendees(): void
    {
        $minutes = $this->minutes();
        $minutes->update(['attendees' => [
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'خالد الخبير', 'capacity' => 'الخبير الخارجي', 'party_id' => $this->expert->id],
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'منى المساعدة', 'capacity' => 'مساعد الخبير الخارجي (الأستاذ/ خالد الخبير)',
                'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT],
        ]]);

        $values = MinutesService::composer($minutes->fresh())->values();

        $this->assertSame('كما قاموا بتعريف مساعد لجنة الخبرة الأستاذ/ منى المساعدة', $values['matter.assistants.introduction']);
        $this->assertStringContainsString('خالد الخبير', $values['minutes.attendees']);
        $this->assertStringNotContainsString('منى المساعدة', $values['minutes.attendees']);
        $this->assertStringNotContainsString('مساعد الخبير الخارجي', $values['minutes.attendees']);
        $this->assertSame('1', $values['minutes.attendees.count']);
        $this->assertSame('الأستاذ/ خالد الخبير', $values['minutes.attendees.others']);
    }

    public function test_an_external_assistant_is_introduced_only_when_ticked_present(): void
    {
        $own = Party::factory()->create(['name' => 'عمرو', 'legal_name' => null]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'expert', 'type' => 'assistant', 'party_id' => $own->id]);
        $external = $this->assistant($this->expert->id);
        $external->update(['legal_name' => null]);
        $minutes = $this->minutes();
        $line = ['name' => 'سارة المساعدة', 'party_id' => $external->id, 'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT];
        $introduction = fn (): string => MinutesService::composer($minutes->fresh())->values()['matter.assistants.introduction'];

        // On the matter, not on the minutes' attendees: the experts' own assistant alone.
        $this->assertSame('كما قاموا بتعريف مساعد لجنة الخبرة الأستاذ/ عمرو', $introduction());

        // On the attendees, not ticked present: still not.
        $minutes->update(['attendees' => [['present' => false, ...$line], ['present' => false, 'name' => 'منى', 'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT]]]);
        $this->assertSame('كما قاموا بتعريف مساعد لجنة الخبرة الأستاذ/ عمرو', $introduction());

        // Ticked present: beside the experts' own.
        $minutes->update(['attendees' => [['present' => true, ...$line]]]);
        $this->assertSame('كما قاموا بتعريف مساعدي لجنة الخبرة وهم الأستاذ/ عمرو والأستاذ/ سارة المساعدة', $introduction());
    }

    public function test_an_external_assistant_has_no_signature_line(): void
    {
        $minutes = $this->minutes();
        $minutes->update(['attendees' => [
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'خالد الخبير', 'capacity' => 'الخبير الخارجي', 'party_id' => $this->expert->id],
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'منى المساعدة', 'represents' => $this->expert->id, 'as' => MinutesService::EXTERNAL_ASSISTANT],
        ]]);

        $composer = MinutesService::composer($minutes->fresh());

        $this->assertSame(['الأستاذ/ خالد الخبير'], $composer->signatureNames());
        $this->assertStringContainsString('خالد الخبير', $composer->signaturesHtml());
        $this->assertStringNotContainsString('منى المساعدة', $composer->signaturesHtml());
        $this->assertStringNotContainsString('منى المساعدة', $composer->values()[LetterComposer::SIGNATURES]);
    }
}
