<?php

namespace Tests\Feature\Letters;

use App\Enums\LetterTemplateCategories;
use App\Events\MinutesLiveUpdated;
use App\Filament\Mms\Resources\LetterTemplates\Pages\EditLetterTemplate;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Filament\Mms\Resources\Matters\Pages\RecordMinutes;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\MinutesRelationManager;
use App\Filament\Mms\Resources\Matters\Schemas\MinutesRecordForm;
use App\Filament\Support\EmailSendFields;
use App\Models\CalendarEvent;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\User;
use App\Services\MMS\Letters\LetterComposer;
use App\Services\MMS\Letters\LetterDocx;
use App\Services\MMS\Letters\LetterPdf;
use App\Services\MMS\Letters\MinutesSender;
use App\Services\MMS\Letters\MinutesService;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Support\EmailGrouping;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Wizard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A meeting's minutes (محضر): prepared with the questions to ask, filled in
 * at the meeting, finalised and filed with the matter's attachments.
 */
class MinutesTest extends TestCase
{
    use RefreshDatabase;

    private Matter $matter;

    private Party $lawyer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->actingAs(User::factory()->create()->assignRole(
            Role::firstOrCreate(['name' => config('filament-shield.super_admin.name', 'super_admin'), 'guard_name' => 'web'])
        ));
        Filament::setCurrentPanel('admin');

        $this->matter = Matter::factory()->create(['number' => '3153', 'year' => '2026']);
        $company = MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'party', 'type' => 'plaintiff',
            'party_id' => Party::factory()->create(['name' => 'المهاد لخدمات صيانة السفن', 'phone' => []])->id]);
        $this->lawyer = Party::factory()->create(['name' => 'محمد عبد المقصود', 'phone' => ['0501132801'], 'extra' => ['id_number' => '784-1987-8792411-1']]);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'representative', 'type' => 'lawyer', 'parent_id' => $company->id, 'party_id' => $this->lawyer->id]);
    }

    private function minutesPage(): Testable
    {
        return Livewire::test(MinutesRelationManager::class, ['ownerRecord' => $this->matter, 'pageClass' => ViewMatter::class]);
    }

    /** The Record the meeting page for these minutes. */
    private function recordPage(MatterMinutes $minutes): Testable
    {
        return Livewire::test(RecordMinutes::class, ['record' => $this->matter->getRouteKey(), 'minutes' => $minutes->getKey()]);
    }

    public function test_a_ready_made_minutes_template_is_there(): void
    {
        $template = LetterTemplate::query()->where('category', LetterTemplateCategories::MINUTES->value)->sole();

        $this->assertStringContainsString('{{minutes.attendees}}', $template->body);
        $this->assertStringContainsString('{{minutes.qa}}', $template->body);
        $this->assertSame(['documents_deadline', 'memos_deadline'], array_column($template->inputs, 'key'));
    }

    public function test_minutes_are_prepared_on_the_calendar_meeting_and_numbered(): void
    {
        $event = CalendarEvent::create(['matter_id' => $this->matter->id, 'title' => 'اجتماع خبرة', 'type' => 'single',
            'start_datetime' => now()->addDay()->setTime(16, 0), 'end_datetime' => now()->addDay()->setTime(17, 0), 'online_meeting_url' => 'https://teams.microsoft.com/l/abc']);

        $this->minutesPage()
            ->mountAction(TestAction::make('newMinutes')->table())
            // The matter's next meeting, already chosen.
            ->assertSet('mountedActions.0.data.calendar_event_id', $event->id)
            ->fillForm(['questions' => [['text' => 'عن طبيعة العلاقة بين الطرفين؟'], ['text' => 'عن المبالغ المترصدة؟']]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $minutes = MatterMinutes::sole();
        $this->assertSame(1, $minutes->number);
        $this->assertSame($event->id, $minutes->calendar_event_id);
        $this->assertSame('https://teams.microsoft.com/l/abc', $minutes->meeting_link);
        $this->assertSame(['عن طبيعة العلاقة بين الطرفين؟', 'عن المبالغ المترصدة؟'], array_column($minutes->items, 'text'));

        $this->minutesPage()->callAction(TestAction::make('newMinutes')->table(), ['meeting_at' => '2026-10-20 10:00:00']);
        $this->assertSame([1, 2], MatterMinutes::query()->orderBy('number')->pluck('number')->all());
    }

    public function test_minutes_with_a_meeting_link_have_a_join_button(): void
    {
        $make = fn (int $number, array $extra = []) => MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => $number,
            'meeting_at' => '2026-09-30 16:00:00',
            'status' => MatterMinutes::DRAFT,
            ...$extra,
        ]);

        $own = $make(1, ['meeting_link' => 'https://teams.microsoft.com/l/meetup-join/own']);
        $event = CalendarEvent::create(['matter_id' => $this->matter->id, 'title' => 'جلسة', 'type' => 'single', 'start_datetime' => '2026-09-30 16:00:00', 'online_meeting_url' => 'https://teams.microsoft.com/l/meetup-join/event']);
        $fromEvent = $make(2, ['calendar_event_id' => $event->id]);
        $none = $make(3);
        // Not a web address: no button.
        $odd = $make(4, ['meeting_link' => 'javascript:alert(1)']);

        $this->minutesPage()
            ->assertActionVisible(TestAction::make('join')->table($own))
            ->assertActionHasUrl(TestAction::make('join')->table($own), 'https://teams.microsoft.com/l/meetup-join/own')
            ->assertActionShouldOpenUrlInNewTab(TestAction::make('join')->table($own))
            ->assertActionHasUrl(TestAction::make('join')->table($fromEvent), 'https://teams.microsoft.com/l/meetup-join/event')
            ->assertActionHidden(TestAction::make('join')->table($none))
            ->assertActionHidden(TestAction::make('join')->table($odd));

        // On Record the meeting and the live view too.
        $this->recordPage($own)
            ->assertActionVisible('join')
            ->assertActionHasUrl('join', 'https://teams.microsoft.com/l/meetup-join/own')
            ->assertActionShouldOpenUrlInNewTab('join');
        $this->recordPage($none)->assertActionHidden('join');
        $this->get(route('minutes.live', $fromEvent))->assertOk()
            ->assertSee('https://teams.microsoft.com/l/meetup-join/event')
            ->assertSee(__('Join the meeting'));
        $this->get(route('minutes.live', $none))->assertOk()->assertDontSee(__('Join the meeting'));
    }

    public function test_the_meeting_is_recorded_and_the_minutes_read_as_the_office_writes_them(): void
    {
        $minutes = MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00',
            'items' => [['type' => 'question', 'text' => 'عن طبيعة العلاقة بين الطرفين؟', 'answer' => null]],
            'status' => MatterMinutes::DRAFT,
        ]);

        $page = $this->recordPage($minutes);
        // Who may attend: the matter's parties and representatives, with what's known of them.
        $attendees = array_values($page->get('data.attendees'));
        $this->assertSame(['المهاد لخدمات صيانة السفن', 'محمد عبد المقصود'], array_column($attendees, 'name'));
        $this->assertSame('784-1987-8792411-1', $attendees[1]['id_number']);
        $this->assertSame('0501132801', $attendees[1]['phone']);

        $attendees[1]['present'] = true;
        $attendees[0]['present'] = true;
        $attendees[0]['title'] = 'السيد/';
        $attendees[0]['id_number'] = '784-1998-6110217-8';

        $page->fillForm([
            'attendees' => $attendees,
            'items' => [
                ['type' => 'question', 'text' => 'عن طبيعة العلاقة بين الطرفين؟', 'answer' => 'علاقة توريد عمالة.'],
                ['type' => 'comment', 'text' => 'عقب الحاضر بأن الرسالة مختلقة.', 'answer' => null],
            ],
            'inputs' => ['documents_deadline' => '2026-10-05', 'memos_deadline' => '2026-10-07'],
        ])->call('save')->assertHasNoFormErrors();

        // The ID number typed is remembered for next time.
        $this->assertSame('784-1998-6110217-8', Party::where('name', 'المهاد لخدمات صيانة السفن')->sole()->extra['id_number']);

        $html = MinutesService::composer($minutes->fresh())->bodyHtml();
        $this->assertStringContainsString('محضر الخبرة الحسابية عن بُعد رقم (1)', $html);
        $this->assertStringContainsString('في الدعوى رقم 3153/2026', $html);
        $this->assertStringContainsString('اليوم الأربعاء الموافق 30/09/2026 الساعة 04:00 مساءً', $html);
        // Under their capacity, each on a line.
        $this->assertStringContainsString('<p><strong>المدعي:</strong></p><p>السيد/ المهاد لخدمات صيانة السفن – رقم الهوية: <bdo dir="ltr">784-1998-6110217-8</bdo></p>', $html);
        $this->assertStringContainsString('<p><strong>وكيل المدعي:</strong></p><p>الأستاذ/ محمد عبد المقصود – رقم الهوية: <bdo dir="ltr">784-1987-8792411-1</bdo> – رقم الهاتف: <bdo dir="ltr">0501132801</bdo></p>', $html);
        $this->assertStringContainsString('<p><strong>س عن طبيعة العلاقة بين الطرفين؟</strong></p><p><strong>ج:</strong> علاقة توريد عمالة.</p><p>عقب الحاضر بأن الرسالة مختلقة.</p>', $html);
        $this->assertStringContainsString('ينتهي يوم الاثنين الموافق 05/10/2026', $html);
        $this->assertStringStartsWith('%PDF', (new LetterPdf(MinutesService::composer($minutes->fresh())))->render());

        $this->get(route('minutes.pdf', $minutes))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('minutes.docx', $minutes))->assertOk();
        // Printed at 100% on A4: its PDF drawn on a page of its own size.
        $this->get(route('minutes.print', $minutes))->assertOk()
            ->assertSee('data-pdf="'.route('minutes.pdf', $minutes).'"', false)
            ->assertSee('letter-print-', false);
    }

    public function test_the_live_view_opens_in_a_window_of_its_own(): void
    {
        $minutes = MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00',
            'items' => [],
            'status' => MatterMinutes::DRAFT,
        ]);
        $opens = "window.open(this.href, 'minutes-live-{$minutes->id}', 'popup=yes";

        // From the matter's minutes: on the live view's link, and only there.
        $html = html_entity_decode($this->minutesPage()->html(), ENT_QUOTES);
        $this->assertSame(1, substr_count($html, $opens));
        $this->assertMatchesRegularExpression('~<a\b[^>]*'.preg_quote(route('minutes.live', $minutes), '~').'"[^>]*'.preg_quote($opens, '~').'~s', $html);

        // From Record the meeting: the same window.
        $this->recordPage($minutes)->assertSee($opens);
    }

    public function test_what_is_typed_shows_on_the_live_view(): void
    {
        $minutes = MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00',
            'items' => [['type' => 'question', 'text' => 'عن طبيعة العلاقة بين الطرفين؟', 'answer' => null]],
            'status' => MatterMinutes::DRAFT,
        ]);

        $page = $this->recordPage($minutes)
            ->assertSee('Open the live view');

        $before = $this->getJson(route('minutes.live.feed', $minutes))->assertOk()->json('version');

        // Typed, not yet saved: the live bar's autosave keeps it.
        $items = array_values($page->get('data.items'));
        $items[0]['answer'] = 'علاقة توريد عمالة.';
        $page->set('data.items', $items)->call('autosaveMinutes');

        $this->assertSame('علاقة توريد عمالة.', $minutes->fresh()->items[0]['answer']);

        $feed = $this->getJson(route('minutes.live.feed', $minutes))->assertOk();
        $this->assertNotSame($before, $feed->json('version'));
        $this->assertStringContainsString('<strong>ج:</strong> علاقة توريد عمالة.', $feed->json('html'));
        $this->assertStringNotContainsString('<img', $feed->json('html'));
        $this->assertFalse($feed->json('final'));

        // Sizes as written, in points as the PDF: relative ones multiplied when one was inside another.
        $body = $minutes->template->body;
        $minutes->template->update(['body' => '<p><span data-font-size="18pt" style="font-size: 18pt">كبير</span> عادي</p>']);
        $this->assertStringContainsString('style="font-size: 18pt">كبير</span>', MinutesService::liveHtml($minutes->fresh()));
        $this->assertStringNotContainsString('em"', MinutesService::liveHtml($minutes->fresh()));
        // Word's fonts in the letter's, as the PDF; any other as itself, the letter's where the screen lacks it.
        $minutes->template->update(['body' => '<p style="font-family: \'times new roman\', times, serif;">نص</p><p style="font-family: Outfit;">Text</p>']);
        $live = MinutesService::liveHtml($minutes->fresh());
        $this->assertStringContainsString("font-family: times, 'Wakeel Letter', 'Boutros MBC Dinkum', Tahoma, sans-serif", $live);
        $this->assertStringContainsString("font-family: Outfit, 'Wakeel Letter'", $live);
        $minutes->template->update(['body' => $body]);

        $this->get(route('minutes.live', $minutes))->assertOk()
            ->assertSee('علاقة توريد عمالة.')
            // It asks for updates (the address JSON-escaped in its script).
            ->assertSee(str_replace('/', '\/', route('minutes.live.feed', $minutes)), false);

        // Final: no more autosaving.
        $minutes->update(['status' => MatterMinutes::FINAL]);
        $items[0]['answer'] = 'تغيير بعد الاعتماد';
        $page->set('data.items', $items)->call('autosaveMinutes');
        $this->assertSame('علاقة توريد عمالة.', $minutes->fresh()->items[0]['answer']);

        // Someone who can't see the matter can't watch it.
        $this->actingAs(User::factory()->create());
        $this->get(route('minutes.live', $minutes))->assertForbidden();
        $this->get(route('minutes.live.feed', $minutes))->assertForbidden();
    }

    public function test_what_is_typed_is_on_the_live_view_at_once_before_it_is_saved(): void
    {
        $minutes = MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00',
            'items' => [['type' => 'question', 'text' => 'عن طبيعة العلاقة بين الطرفين؟', 'answer' => null]],
            'status' => MatterMinutes::DRAFT,
        ]);
        config(['broadcasting.default' => 'reverb']);
        $this->withoutDefer();

        // The bar: saved every two seconds; any change to the form (typed, a switch, a row) looked for every 300 ms and sent once it rests, a failed save in red.
        $page = $this->recordPage($minutes)
            ->assertSee('this.watcher = setInterval(() => this.watch(), 300)', false)
            // The form's state, not keys: a switch or a row added is no key pressed.
            ->assertSee("JSON.stringify(\$wire.get('data'))", false)
            ->assertSee('Date.now() - this.pendingSince >= 1000', false)
            ->assertSee('setInterval(() => this.save(), 2000)', false)
            ->assertSee("second: '2-digit'", false)
            ->assertSee('Not saved — check your connection');

        Event::fake([MinutesLiveUpdated::class]);
        $items = array_values($page->get('data.items'));
        $items[0]['answer'] = 'يكتب الآن';
        $page->set('data.items', $items)->call('previewMinutes');

        // Not saved: the database has it as it was …
        $this->assertNull($minutes->fresh()->items[0]['answer']);
        // … the viewers are told, and read it as it is typed.
        Event::assertDispatched(MinutesLiveUpdated::class, fn ($event) => $event->minutesId === $minutes->id && $event->broadcastOn()->name === 'private-minutes.'.$minutes->id);
        $this->assertStringContainsString('<strong>ج:</strong> يكتب الآن', $this->getJson(route('minutes.live.feed', $minutes))->json('html'));
        $this->get(route('minutes.live', $minutes))->assertSee('يكتب الآن');

        // A switch, no key pressed: the question taken off the live view at once, still not saved.
        $items[0]['live'] = false;
        $page->set('data.items', $items)->call('previewMinutes');
        $this->assertStringNotContainsString('عن طبيعة العلاقة بين الطرفين؟', $this->getJson(route('minutes.live.feed', $minutes))->json('html'));
        $this->assertTrue($minutes->fresh()->items[0]['live'] ?? true);
        $items[0]['live'] = true;

        // Saved from anywhere: the saved text is the newest, the draft gone.
        $minutes->fresh()->update(['items' => [['type' => 'question', 'text' => 'عن طبيعة العلاقة بين الطرفين؟', 'answer' => 'محفوظ']]]);
        $html = $this->getJson(route('minutes.live.feed', $minutes))->json('html');
        $this->assertStringContainsString('<strong>ج:</strong> محفوظ', $html);
        $this->assertStringNotContainsString('يكتب الآن', $html);

        // Without Pusher, nothing sent as it is typed: the viewers ask for what was saved.
        config(['broadcasting.default' => 'log']);
        Event::fake([MinutesLiveUpdated::class]);
        $page = $this->recordPage($minutes->fresh())->assertDontSee('this.watcher = setInterval(() => this.watch(), 300)', false);
        $items[0]['answer'] = 'بلا بث';
        $page->set('data.items', $items)->call('previewMinutes');
        Event::assertNotDispatched(MinutesLiveUpdated::class);
        $this->assertStringNotContainsString('بلا بث', $this->getJson(route('minutes.live.feed', $minutes))->json('html'));

        // Finalised: nothing more previewed.
        config(['broadcasting.default' => 'reverb']);
        $minutes->update(['status' => MatterMinutes::FINAL]);
        $page = $this->recordPage($minutes->fresh());
        $items[0]['answer'] = 'بعد الاعتماد';
        $page->set('data.items', $items)->call('previewMinutes');
        $this->assertStringNotContainsString('بعد الاعتماد', $this->getJson(route('minutes.live.feed', $minutes))->json('html'));
    }

    public function test_the_attendees_sign_at_the_foot_of_every_page(): void
    {
        // A letterhead for minutes: the attendees' names at the foot of every page.
        $letterhead = Letterhead::create(['name' => 'Minutes', 'elements' => [
            ['type' => 'text', 'page' => 'all', 'x' => 20, 'y' => 260, 'width' => 170, 'content' => 'الحضور: {{minutes.signatures}} <ok>', 'font_size' => 10, 'align' => 'center', 'color' => '#111827'],
        ]]);
        $minutes = MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'letterhead_id' => $letterhead->id,
            'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00',
            'attendees' => [
                ['present' => true, 'title' => 'الأستاذ/', 'name' => 'محمد عبد المقصود', 'capacity' => 'وكيل المدعي'],
                ['present' => false, 'title' => 'الأستاذة/', 'name' => 'غائبة', 'capacity' => 'وكيل المدعى عليه'],
                ['present' => true, 'title' => 'الأستاذة/', 'name' => 'نضال قرشي', 'capacity' => 'وكيل المدعى عليه'],
            ],
            'status' => MatterMinutes::DRAFT,
        ]);
        $composer = MinutesService::composer($minutes);

        $this->assertSame(['الأستاذ/ محمد عبد المقصود', 'الأستاذة/ نضال قرشي'], $composer->signatureNames());

        // The PDF's text box: its table of names, each over a line to sign on.
        $box = (new \ReflectionMethod(LetterPdf::class, 'element'))->invoke(new LetterPdf($composer), $letterhead->elements[0], $letterhead, true);
        $this->assertStringContainsString('الحضور: <table', $box);
        $this->assertStringContainsString('<strong>الأستاذ/ محمد عبد المقصود</strong></td>', $box);
        // Room to sign: under the names, a row 13mm high with the lines at its foot.
        $this->assertStringContainsString('height: 13mm; padding: 0 2mm 2.5mm 2mm; vertical-align: bottom; font-size: 10pt;">التوقيع: '.str_repeat('.', 25).'</td>', $box);
        $this->assertStringContainsString('الأستاذة/ نضال قرشي', $box);
        $this->assertStringNotContainsString('غائبة', $box);
        // The rest of the box stays text.
        $this->assertStringContainsString('&lt;ok&gt;', $box);
        $this->assertStringStartsWith('%PDF', (new LetterPdf($composer))->render());

        // In Word, the names in a row.
        $docx = (new LetterDocx($composer))->save(storage_path('app/temp/test-minutes-signatures.docx'));
        $zip = new \ZipArchive;
        $zip->open($docx);
        $headers = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->filter(fn ($name) => str_starts_with($name, 'word/header'))
            ->map(fn ($name) => (string) $zip->getFromName($name))->implode('');
        $zip->close();
        @unlink($docx);
        $this->assertStringContainsString('محمد عبد المقصود', $headers);
        $this->assertStringContainsString('نضال قرشي', $headers);
    }

    public function test_the_opening_and_closing_are_written_while_recording_and_the_end_time_taken_when_finalised(): void
    {
        $template = LetterTemplate::query()->where('category', 'minutes')->sole();
        // The ready-made template: its opening and closing are placeholders, their wording the start.
        $this->assertStringContainsString('<p>{{minutes.opening}}</p>', $template->body);
        $this->assertStringContainsString('<p>{{minutes.closing}}</p>', $template->body);
        $this->assertStringContainsString('بتاريخه<< في تمام الساعة {{minutes.end_time}}>>.', $template->minutes_closing);

        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => $template->id, 'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes)
            ->assertSet('data.opening', $template->minutes_opening)
            ->assertSet('data.closing', $template->minutes_closing);

        $page->fillForm([
            'opening' => "افتتح الاجتماع الساعة {{meeting.time}}<< عبر الرابط {{meeting.link}}>>.\nبحضور كل من:",
            'closing' => 'وأقفل المحضر<< في تمام الساعة {{minutes.end_time}}>>.',
        ])->call('save')->assertHasNoFormErrors();

        // Not finalised: no link, no end time — those parts are left out.
        $html = MinutesService::composer($minutes->fresh())->bodyHtml();
        $this->assertStringContainsString('<p>افتتح الاجتماع الساعة 04:00 مساءً.</p><p>بحضور كل من:</p>', $html);
        $this->assertStringContainsString('<p>وأقفل المحضر.</p>', $html);

        $this->minutesPage()
            ->mountAction(TestAction::make('finalise')->table($minutes))
            ->assertSet('mountedActions.0.data.ended_at', fn ($value) => filled($value))
            ->fillForm(['ended_at' => '2026-09-30 17:30:00'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $minutes->refresh();
        $this->assertSame('2026-09-30 17:30', $minutes->ended_at->format('Y-m-d H:i'));
        $this->assertStringContainsString('<p>وأقفل المحضر في تمام الساعة 05:30 مساءً.</p>', MinutesService::composer($minutes)->bodyHtml());
    }

    public function test_attendees_of_one_capacity_are_listed_under_one_heading(): void
    {
        $attendees = [
            ['present' => true, 'name' => 'أحمد', 'capacity' => 'المدعي', 'party_id' => 1],
            ['present' => true, 'name' => 'شركة المثال', 'capacity' => 'المدعى عليها', 'party_id' => 2],
            ['present' => true, 'name' => 'سالم', 'capacity' => 'المدعي', 'party_id' => 3],
            ['present' => true, 'name' => 'منى', 'capacity' => 'وكيلاً عن المدعي', 'party_id' => 5, 'represents' => 1],
            ['present' => true, 'name' => 'خالد', 'capacity' => 'المدعي', 'party_id' => 4],
            ['present' => true, 'name' => 'بلا صفة', 'capacity' => ''],
        ];

        // Three plaintiffs: one "المدعي:" with the three names under it, numbered in order.
        $this->assertSame(
            '<p><strong>المدعي:</strong></p><p>1 أحمد</p><p>2 سالم</p><p>3 خالد</p>'
            .'<p><strong>وكيلاً عن المدعي:</strong></p><p>4 منى</p>'
            .'<p><strong>المدعى عليها:</strong></p><p>5 شركة المثال</p>'
            .'<p>6 بلا صفة</p>',
            LetterComposer::attendeesHtml($attendees, ['line' => '{{attendee.number}} {{attendee.name}}'], true),
        );
    }

    public function test_the_attendees_list_is_laid_out_as_the_template_says(): void
    {
        $attendees = [
            ['present' => true, 'title' => 'السيد/', 'name' => 'أحمد علي', 'capacity' => 'المدعي', 'id_number' => '784-1', 'phone' => ''],
            ['present' => true, 'title' => '', 'name' => 'شركة المثال', 'capacity' => 'المدعى عليها', 'id_number' => '', 'phone' => '050'],
            ['present' => false, 'name' => 'غائب', 'capacity' => 'المدعي'],
        ];
        $html = fn (array $settings) => LetterComposer::attendeesHtml($attendees, $settings, true);

        // Standard: grouped, ID and phone only when known.
        $this->assertSame('<p><strong>المدعي:</strong></p><p>السيد/ أحمد علي – رقم الهوية: <bdo dir="ltr">784-1</bdo></p><p><strong>المدعى عليها:</strong></p><p>شركة المثال – رقم الهاتف: <bdo dir="ltr">050</bdo></p>', $html([]));

        // A party and whoever stands for it together, though their agent was added last.
        $parties = [
            ['present' => true, 'name' => 'أحمد علي', 'capacity' => 'المدعي', 'party_id' => 1],
            ['present' => true, 'name' => 'شركة المثال', 'capacity' => 'المدعى عليها', 'party_id' => 2],
            ['present' => true, 'name' => 'خالد', 'capacity' => 'الخبير'],
            ['present' => true, 'name' => 'سالم', 'capacity' => 'وكيلاً عن المدعي', 'party_id' => 3, 'represents' => 1],
            ['present' => true, 'name' => 'منى', 'capacity' => 'مفوضاً عن المدعى عليها', 'party_id' => 4, 'represents' => 2],
        ];
        $this->assertSame(
            '<p><strong>المدعي:</strong></p><p>1 أحمد علي</p><p><strong>وكيلاً عن المدعي:</strong></p><p>2 سالم</p>'
            .'<p><strong>المدعى عليها:</strong></p><p>3 شركة المثال</p><p><strong>مفوضاً عن المدعى عليها:</strong></p><p>4 منى</p>'
            .'<p><strong>الخبير:</strong></p><p>5 خالد</p>',
            LetterComposer::attendeesHtml($parties, ['line' => '{{attendee.number}} {{attendee.name}}'], true),
        );
        // A heading naming the party: the party and whoever stands for it under one.
        $this->assertSame(
            '<p><strong>المدعي (أحمد علي):</strong></p><p>أحمد علي</p><p>سالم</p>'
            .'<p><strong>المدعى عليها (شركة المثال):</strong></p><p>شركة المثال</p><p>منى</p>'
            .'<p><strong>الخبير:</strong></p><p>خالد</p>',
            LetterComposer::attendeesHtml($parties, ['line' => '{{attendee.name}}', 'heading' => '{{attendee.group}}<< ({{attendee.party}})>>:'], true),
        );
        // With the matter's parties: its capacity and name, though only the agent attended.
        $this->assertSame(
            '<p><strong>الطرف المدعي – شركة الاختبار:</strong></p><p>سالم</p>',
            LetterComposer::attendeesHtml([$parties[3]], ['line' => '{{attendee.name}}', 'heading' => '{{attendee.group}} – {{attendee.party}}:'], true,
                [1 => ['id' => 1, 'name' => 'شركة الاختبار', 'role' => 'الطرف المدعي']]),
        );

        // Its own wording and heading.
        $this->assertSame(
            '<p><strong>بصفته المدعي</strong></p><p>1) أحمد علي (هوية <bdo dir="ltr">784-1</bdo>)</p><p><strong>بصفته المدعى عليها</strong></p><p>2) شركة المثال</p>',
            $html(['line' => '{{attendee.number}}) {{attendee.name}}<< (هوية {{attendee.id_number}})>>', 'heading' => 'بصفته {{attendee.capacity}}']),
        );

        // A numbered list, with the capacity on each line.
        $this->assertSame('<ol><li>أحمد علي – المدعي</li><li>شركة المثال – المدعى عليها</li></ol>', $html(['layout' => 'list', 'line' => '{{attendee.name}} – {{attendee.capacity}}']));

        // A table of the columns chosen, a blank one to sign in.
        $table = $html(['layout' => 'table', 'columns' => ['number', 'name', 'signature']]);
        $this->assertStringContainsString('>م</th>', $table);
        $this->assertStringContainsString('>التوقيع</th>', $table);
        $this->assertStringNotContainsString('الصفة', $table);
        $this->assertStringContainsString('>2</td><td style="border: 1px solid #444; padding: 4px 6px;">شركة المثال</td><td style="border: 1px solid #444; padding: 4px 6px;">&#160;</td>', $table);
        $this->assertSame(2, substr_count($table, '</tr>') - 1);

        // Set on the template, used by its minutes; previewed while editing it.
        $template = LetterTemplate::query()->where('category', 'minutes')->sole();
        Livewire::test(EditLetterTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm(['minutes_attendees' => ['layout' => 'table', 'columns' => ['number', 'name', 'signature']]])
            ->assertSee('شركة المثال')
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('table', $template->fresh()->minutes_attendees['layout']);

        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => $template->id, 'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00', 'attendees' => $attendees, 'status' => MatterMinutes::DRAFT]);
        $this->assertStringContainsString('>التوقيع</th>', MinutesService::composer($minutes)->bodyHtml());
    }

    public function test_ids_and_phones_typed_at_the_meeting_update_the_parties(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes);
        $attendees = array_values($page->get('data.attendees'));
        // The company: an ID and a phone it didn't have.
        $attendees[0] = [...$attendees[0], 'present' => true, 'id_number' => '784-1998-6110217-8', 'phone' => '0567778899'];
        // The lawyer: their own number, written another way — not added twice.
        $attendees[1] = [...$attendees[1], 'present' => true, 'phone' => '+971 50 113 2801'];
        // Added by hand, named as the company: counted as it.
        $attendees[] = ['present' => true, 'title' => 'السادة/', 'name' => ' المهاد لخدمات صيانة السفن ', 'phone' => '042223333', 'party_id' => null];
        // Not a party of the matter: one now, with the ID typed.
        $attendees[] = ['present' => true, 'title' => 'السيد/', 'name' => 'زائر', 'id_number' => '784-2000-0000000-0', 'party_id' => null];

        $page->fillForm(['attendees' => $attendees])->call('save')->assertHasNoFormErrors();

        $company->refresh();
        $this->assertSame('784-1998-6110217-8', $company->extra['id_number']);
        // Each the latest as it came: its own, the one added by hand as it — not its lawyer's (theirs only).
        $this->assertSame(['0567778899', '042223333'], $company->phone);
        $this->assertSame(['0501132801'], $this->lawyer->fresh()->phone);
        $this->assertSame('784-2000-0000000-0', Party::where('name', 'زائر')->sole()->extra['id_number']);
    }

    public function test_an_attendee_added_by_hand_becomes_a_party_kept_with_the_matter(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $companyRow = MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $company->id])->sole();
        $known = Party::factory()->create(['name' => 'خالد المعروف']);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes);
        $attendees = array_values($page->get('data.attendees'));
        // New to the office, attending for the company.
        $attendees[] = ['present' => true, 'title' => 'الأستاذ/', 'name' => 'مؤمن نور', 'phone' => '0502223344', 'email' => 'momen@example.ae',
            'party_id' => null, 'represents' => $company->id, 'as' => 'authorized'];
        // Already a party (of no matter here): that one, not another.
        $attendees[] = ['present' => true, 'title' => 'الأستاذ/', 'name' => 'خالد المعروف', 'party_id' => null];

        $page->fillForm(['attendees' => $attendees])->call('save')->assertHasNoFormErrors();

        $new = Party::where('name', 'مؤمن نور')->sole();
        $this->assertTrue(Party::query()->withRole('attendee')->whereKey($new->id)->exists());
        $this->assertSame('0502223344', $new->latestPhone());
        $this->assertSame('momen@example.ae', $new->latestEmail());
        $this->assertSame(1, Party::where('name', 'خالد المعروف')->count());
        // Belonging now to the party they attended for.
        $this->assertSame($company->id, $new->parent_id);

        // Linked to the matter as attendees — the first under the party they attended for.
        $this->assertEquals(['attendee', 'attendee', $companyRow->id],
            array_values(MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $new->id])->sole()->only(['role', 'type', 'parent_id'])));
        $this->assertSame('attendee', MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $known->id])->sole()->role);
        $this->assertEqualsCanonicalizing([$new->id, $known->id], $this->matter->attendeesOnly()->pluck('party_id')->all());

        // Each found on the minutes and on the page — saving again adds no one.
        $this->assertEqualsCanonicalizing([$new->id, $known->id], collect($minutes->fresh()->attendees)->whereIn('name', ['مؤمن نور', 'خالد المعروف'])->pluck('party_id')->all());
        $page->call('save');
        $this->assertSame(2, $this->matter->attendeesOnly()->count());
        $this->assertSame(1, Party::where('name', 'مؤمن نور')->count());

        // Not taken for the company's representative, nor one of the matter's parties.
        $this->assertSame([$this->lawyer->id], collect(LetterComposer::candidates($this->matter->fresh()))->where('of', $companyRow->id)->pluck('party_id')->values()->all());
        $this->assertCount(1, $this->matter->fresh()->mainPartiesOnly);
    }

    public function test_the_attendees_parties_are_read_at_once(): void
    {
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT,
            'attendees' => collect(range(1, 6))->map(fn ($i) => ['present' => true, 'name' => "P$i", 'party_id' => Party::factory()->create(['name' => "P$i"])->id])->all()]);

        DB::enableQueryLog();
        $this->recordPage($minutes)->assertSee('P6');
        $single = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from "parties" where "parties"."id" = \? limit 1/', $q['query']))->count();

        // Not one lookup a line.
        $this->assertLessThan(2, $single);
    }

    public function test_an_attendee_added_starts_as_present(): void
    {
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes);
        // The matter's parties as they were: not yet ticked.
        $this->assertSame([false, false], array_column(array_values($page->get('data.attendees')), 'present'));

        $page->call('mountAction', 'add', [], ['schemaComponent' => 'form.attendees']);
        $added = collect($page->get('data.attendees'))->last();
        $this->assertTrue($added['present']);
    }

    public function test_an_attendee_is_picked_from_every_party_by_name_contact_or_role(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $employee = Party::factory()->create(['name' => 'سالم الموظف', 'phone' => ['0507654321'], 'email' => ['salem@mahad.ae'],
            'role' => ['role' => ['employee']], 'parent_id' => $company->id]);
        $expert = Party::factory()->create(['name' => 'خبير حسابي', 'role' => ['role' => ['expert'], 'type' => ['certified']]]);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $found = fn (string $search): array => MinutesRecordForm::searchParties($search)->pluck('id')->all();
        $this->assertSame([$employee->id], $found('7654321'));
        $this->assertSame([$employee->id], $found('salem@mahad'));
        $this->assertContains($employee->id, $found(__('Employee')));
        $this->assertContains($expert->id, $found(__('Certified Expert')));
        $this->assertNotContains($expert->id, $found(__('Employee')));

        // Labelled with their roles and whom they belong to.
        $this->assertSame('سالم الموظف — '.__('Employee').' (المهاد لخدمات صيانة السفن)', MinutesRecordForm::partyLabel($employee->load('parent')));

        // Picked: standing for the party they belong to.
        $this->recordPage($minutes)
            ->set('data.attendees.new', ['present' => true])
            ->set('data.attendees.new.party_id', $employee->id)
            ->assertSet('data.attendees.new.represents', $company->id)
            // Their agent unless said otherwise — then authorised.
            ->assertSet('data.attendees.new.as', 'agent')
            ->assertSet('data.attendees.new.capacity', 'وكيلاً عن (السادة/ المهاد لخدمات صيانة السفن - المدعي)')
            ->set('data.attendees.new.as', 'authorized')
            ->assertSet('data.attendees.new.capacity', 'مفوضاً عن (السادة/ المهاد لخدمات صيانة السفن - المدعي)');
    }

    public function test_the_matters_lines_pick_from_its_parties_and_a_line_added_from_all(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $outsider = Party::factory()->create(['name' => 'طرف من خارج الدعوى']);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes)->set('data.attendees.new', ['present' => true]);
        $key = array_key_first($page->get('data.attendees'));
        $options = fn (string $line, ?string $search = null): array => array_keys($search === null
            ? $page->instance()->form->getComponent('attendees')->getChildSchema($line)->getComponent(fn ($c) => $c instanceof Select && $c->getName() === 'party_id')->getOptions()
            : $page->instance()->form->getComponent('attendees')->getChildSchema($line)->getComponent(fn ($c) => $c instanceof Select && $c->getName() === 'party_id')->getSearchResults($search));

        // The company's line: the matter's parties only, also when searching.
        $this->assertEqualsCanonicalizing([$company->id, $this->lawyer->id], $options($key));
        $this->assertSame([], $options($key, 'خارج'));
        // A line added: every party.
        $this->assertContains($outsider->id, $options('new'));
        $this->assertSame([$outsider->id], $options('new', 'خارج'));
    }

    public function test_a_lawyer_attending_for_a_party_is_not_made_to_belong_to_it(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $lawyer = Party::factory()->create(['name' => 'محامٍ آخر', 'role' => ['role' => ['representative']]]);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes);
        $attendees = array_values($page->get('data.attendees'));
        $attendees[] = ['present' => true, 'name' => 'محامٍ آخر', 'party_id' => $lawyer->id, 'represents' => $company->id, 'as' => 'agent'];
        $page->fillForm(['attendees' => $attendees])->call('save')->assertHasNoFormErrors();

        $this->assertNull($lawyer->fresh()->parent_id);
        // Still kept with the matter, under the party they came for.
        $this->assertSame(MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $company->id])->value('id'),
            MatterParty::where(['matter_id' => $this->matter->id, 'party_id' => $lawyer->id])->sole()->parent_id);
    }

    public function test_a_new_meeting_starts_with_the_previous_meetings_attendees(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $template = LetterTemplate::query()->where('category', 'minutes')->value('id');
        $first = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => $template,
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($first);
        $attendees = array_values($page->get('data.attendees'));
        $attendees[1]['present'] = true;
        $attendees[] = ['present' => true, 'title' => 'الأستاذ/', 'name' => 'مؤمن نور', 'phone' => '0502223344',
            'party_id' => null, 'represents' => $company->id, 'as' => 'agent', 'capacity' => 'وكيلاً عن (السادة/ المهاد لخدمات صيانة السفن - المدعي)'];
        $page->fillForm(['attendees' => $attendees])->call('save')->assertHasNoFormErrors();
        $momen = Party::where('name', 'مؤمن نور')->sole();
        // Since: his newer number, and a new party of the matter.
        $momen->addContact('0509990000');
        $defendant = Party::factory()->create(['name' => 'سعيد المدعى عليه']);
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'party', 'type' => 'defendant', 'party_id' => $defendant->id]);

        $this->minutesPage()->callAction(TestAction::make('newMinutes')->table(), ['meeting_at' => '2026-10-20 10:00:00']);
        $second = MatterMinutes::query()->latest('id')->first();

        $start = array_values($this->recordPage($second)->get('data.attendees'));
        // As last time: the company not present, its lawyer and مؤمن present, for the same party.
        $this->assertSame(['المهاد لخدمات صيانة السفن', 'محمد عبد المقصود', 'مؤمن نور', 'سعيد المدعى عليه'], array_column($start, 'name'));
        $this->assertSame([false, true, true, false], array_map(fn ($a) => (bool) $a['present'], $start));
        $this->assertEquals([$company->id, 'agent', $momen->id, '0509990000'], [$start[2]['represents'], $start[2]['as'], $start[2]['party_id'], $start[2]['phone']]);
        $this->assertSame('وكيلاً عن (السادة/ المهاد لخدمات صيانة السفن - المدعي)', $start[2]['capacity']);

        // …and changed as usual: saved as now marked.
        $start[2]['present'] = false;
        $this->recordPage($second)->fillForm(['attendees' => $start])->call('save')->assertHasNoFormErrors();
        $this->assertSame([false, true, false, false], array_column($second->fresh()->attendees, 'present'));
        // The first meeting as it was.
        $this->assertTrue($first->fresh()->attendees[2]['present']);
    }

    public function test_an_attendee_is_picked_linked_to_the_party_they_stand_for_their_contact_kept_as_theirs(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $employee = Party::factory()->create(['name' => 'سالم الموظف', 'phone' => ['0501111111'], 'email' => ['old@salem.ae', 'salem@company.ae']]);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes);

        // The lawyer stands for the company, as its agent.
        $attendees = array_values($page->get('data.attendees'));
        $this->assertEquals($company->id, $attendees[1]['represents']);
        // The main parties and their representatives can be stood for.
        $this->assertSame([
            $company->id => 'السادة/ المهاد لخدمات صيانة السفن - المدعي',
            $this->lawyer->id => 'الأستاذ/ محمد عبد المقصود - وكيل المدعي',
        ], MinutesService::mainParties($minutes));

        // Picked from the parties: name and latest contact filled in; standing
        // for the company as its employee — the capacity follows.
        $page->set('data.attendees.new', ['present' => true])
            ->set('data.attendees.new.party_id', $employee->id)
            ->assertSet('data.attendees.new.name', 'سالم الموظف')
            ->assertSet('data.attendees.new.phone', '0501111111')
            ->assertSet('data.attendees.new.email', 'salem@company.ae')
            ->set('data.attendees.new.represents', $company->id)
            ->set('data.attendees.new.as', 'authorized')
            ->assertSet('data.attendees.new.capacity', 'مفوضاً عن (السادة/ المهاد لخدمات صيانة السفن - المدعي)')
            // A new mobile and email typed at the meeting.
            ->set('data.attendees.new.phone', '0559998888')
            ->set('data.attendees.new.email', 'salem.new@company.ae')
            ->call('save')
            ->assertHasNoFormErrors();

        $saved = collect($minutes->fresh()->attendees)->firstWhere('party_id', $employee->id);
        $this->assertEquals(['represents' => $company->id, 'as' => 'authorized', 'capacity' => 'مفوضاً عن (السادة/ المهاد لخدمات صيانة السفن - المدعي)'], array_intersect_key($saved, array_flip(['represents', 'as', 'capacity'])));

        // Kept on the attendee's party as the latest — not on the party they stand for, whose contacts are its own.
        $this->assertSame('0559998888', $employee->fresh()->latestPhone());
        $this->assertSame('salem.new@company.ae', $employee->fresh()->latestEmail());
        $this->assertNotContains('0559998888', (array) $company->fresh()->phone);
        $this->assertNotContains('salem.new@company.ae', (array) $company->fresh()->email);
    }

    public function test_the_minutes_go_to_the_party_and_its_representatives_when_only_its_employee_attended(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $company->update(['email' => ['info@almehad.ae']]);
        $this->lawyer->update(['email' => ['lawyer@firm.ae']]);
        // A party no one attended for: not sent to.
        MatterParty::create(['matter_id' => $this->matter->id, 'role' => 'party', 'type' => 'defendant',
            'party_id' => Party::factory()->create(['name' => 'Absent Co', 'email' => ['absent@co.ae']])->id]);

        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT, 'attendees' => [
                ['present' => false, 'name' => $company->name, 'party_id' => $company->id],
                ['present' => false, 'name' => $this->lawyer->name, 'party_id' => $this->lawyer->id, 'represents' => $company->id],
                ['present' => true, 'title' => 'السيد/', 'name' => 'سالم الموظف', 'email' => 'salem@almehad.ae', 'represents' => $company->id, 'as' => 'authorized'],
            ]]);

        $recipients = collect(MinutesSender::recipients($minutes));

        $this->assertEqualsCanonicalizing(['salem@almehad.ae', 'info@almehad.ae', 'lawyer@firm.ae'], $recipients->pluck('emails')->flatten()->all());
        $this->assertSame('السادة/ المهاد لخدمات صيانة السفن', $recipients->first(fn ($r) => in_array('info@almehad.ae', $r['emails'], true))['name']);
    }

    public function test_someone_attending_for_the_lawyer_is_listed_so_and_the_minutes_reach_the_party(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $company->update(['email' => ['info@almehad.ae']]);
        $this->lawyer->update(['name' => 'مكتب محمد البنا للمحاماة', 'email' => ['office@albanna.ae']]);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $this->assertSame('وكيلاً عن (السادة/ مكتب محمد البنا للمحاماة - وكيل المدعي)', MinutesService::capacityFor($minutes, $this->lawyer->id, 'agent'));
        $this->assertSame('مفوضاً عن (السادة/ مكتب محمد البنا للمحاماة - وكيل المدعي)', MinutesService::capacityFor($minutes, $this->lawyer->id, 'authorized'));
        // Only these (an external expert's assistant with the expert) — an earlier choice still read on its line.
        $this->assertSame(['agent', 'authorized', MinutesService::EXTERNAL_ASSISTANT], array_keys(MinutesService::attendeeRoles()));
        $this->assertSame(['agent', 'authorized', MinutesService::EXTERNAL_ASSISTANT, 'employee'], array_keys(MinutesService::attendeeRoles('employee')));
        $this->assertSame('موظف عن (السادة/ مكتب محمد البنا للمحاماة - وكيل المدعي)', MinutesService::capacityFor($minutes, $this->lawyer->id, 'employee'));

        // Only مؤمن attended, for the lawyer's office: the office and its party still get the minutes.
        $minutes->update(['attendees' => [
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'مؤمن', 'email' => 'momen@albanna.ae', 'represents' => $this->lawyer->id, 'as' => 'authorized',
                'capacity' => 'مفوضاً عن (السادة/ مكتب محمد البنا للمحاماة - وكيل المدعي)'],
        ]]);

        $this->assertEqualsCanonicalizing(['momen@albanna.ae', 'office@albanna.ae', 'info@almehad.ae'], collect(MinutesSender::recipients($minutes))->pluck('emails')->flatten()->all());
        $this->assertStringContainsString('مفوضاً عن (السادة/ مكتب محمد البنا للمحاماة - وكيل المدعي)', MinutesService::composer($minutes)->bodyHtml());
    }

    public function test_a_new_attendee_for_a_party_keeps_the_email_and_phone_typed_for_them(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $company->update(['email' => ['info@almehad.ae']]);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);
        $page = $this->recordPage($minutes);
        $attendees = array_map(fn (array $a): array => [...$a, 'present' => (int) $a['party_id'] === $company->id], array_values($page->get('data.attendees')));
        // New, attending for the company — their email and phone theirs, not the company's.
        $attendees[] = ['present' => true, 'title' => 'السيد/', 'name' => 'سالم الجديد', 'phone' => '0507778899', 'email' => 'salem@new.ae', 'party_id' => null, 'represents' => $company->id, 'as' => 'authorized'];
        $page->fillForm(['attendees' => $attendees])->call('save')->assertHasNoFormErrors();
        $this->assertNotContains('salem@new.ae', (array) Party::find($company->id)->email);
        $this->assertSame('salem@new.ae', Party::where('name', 'سالم الجديد')->sole()->latestEmail());

        $rows = collect(MinutesSender::recipients($minutes->fresh()))->keyBy('name');

        // Theirs on their own line; the company its own — not theirs taken from them.
        $this->assertSame(['salem@new.ae'], $rows['السيد/ سالم الجديد']['emails']);
        $this->assertSame('0507778899', $rows['السيد/ سالم الجديد']['phone']);
        $this->assertSame(['info@almehad.ae'], $rows['السادة/ المهاد لخدمات صيانة السفن']['emails']);
        $this->assertNotSame('0507778899', $rows['السادة/ المهاد لخدمات صيانة السفن']['phone']);
    }

    public function test_the_send_screen_shows_the_email_with_its_placeholders_filled(): void
    {
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 7, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);
        $rows = [
            ['name' => 'الأستاذ/ محمد عبد المقصود', 'emails' => ['lawyer@firm.ae'], 'by_email' => true, 'party_id' => $this->lawyer->id],
            ['name' => 'السادة/ شركة أخرى', 'emails' => ['other@co.ae'], 'by_email' => true],
        ];

        $preview = MinutesSender::preview($minutes, $rows, EmailGrouping::SEPARATE, 'محضر رقم ({{minutes.number}}) — {{matter.reference}}', '<p>{{recipient.name}} {{recipient.suffix}}</p>');

        // For the first one: their name, the minutes' number and the matter's reference — no placeholder left.
        $this->assertSame('الأستاذ/ محمد عبد المقصود <lawyer@firm.ae>', $preview['to']);
        $this->assertSame(1, $preview['others']);
        $this->assertStringContainsString('محضر رقم (7)', $preview['subject']);
        // {{recipient.name}} is the name without its title (that is {{recipient.title}}).
        $this->assertStringContainsString('محمد عبد المقصود المحترم', $preview['html']);
        $this->assertStringNotContainsString('{{', $preview['subject'].$preview['html']);
    }

    public function test_the_matters_other_contacts_can_be_sent_the_minutes_too(): void
    {
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 8, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);
        $this->lawyer->update(['email' => ['lawyer@firm.ae']]);
        $rows = [['name' => 'السادة/ شركة أخرى', 'emails' => ['other@co.ae'], 'by_email' => true]];

        // Offered: the lawyer, on the matter's Contacts tab; ticked, a recipient of their own, by email.
        $this->assertArrayHasKey('lawyer@firm.ae', EmailSendFields::alsoTo($this->matter, ['other@co.ae'])->getOptions());
        $lines = EmailSendFields::alsoToLines($this->matter, ['lawyer@firm.ae']);
        $this->assertSame([['name' => $this->lawyer->name, 'capacity' => '', 'emails' => ['lawyer@firm.ae'], 'by_email' => true, 'by_whatsapp' => false]], $lines);

        $preview = MinutesSender::preview($minutes, [...$rows, ...$lines], EmailGrouping::SEPARATE, 'محضر', '<p>{{recipient.name}}</p>');
        $this->assertSame('السادة/ شركة أخرى <other@co.ae>', $preview['to']);
        $this->assertSame(1, $preview['others']);
    }

    public function test_a_party_and_its_lawyer_each_keep_their_own_contact_though_they_share_one(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $company->update(['email' => ['old@almehad.ae', 'Shared@Office.ae'], 'phone' => ['0501234567']]);
        $this->lawyer->update(['email' => ['shared@office.ae', 'lawyer@firm.ae'], 'phone' => ['+971 50 123 4567']]);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT, 'attendees' => [
                ['present' => true, 'name' => $company->name, 'party_id' => $company->id],
                ['present' => true, 'name' => $this->lawyer->name, 'party_id' => $this->lawyer->id, 'represents' => $company->id],
            ]]);

        $rows = MinutesSender::recipients($minutes);

        // All the company's emails, its latest first; the lawyer's all theirs — the shared inbox and number on both.
        $this->assertSame(['Shared@Office.ae', 'old@almehad.ae'], $rows[0]['emails']);
        $this->assertSame(['lawyer@firm.ae', 'shared@office.ae'], $rows[1]['emails']);
        $this->assertSame('0501234567', $rows[0]['phone']);
        $this->assertSame('+971 50 123 4567', $rows[1]['phone']);
        $this->assertTrue($rows[1]['by_whatsapp']);
        // Each with their capacity: whom the lawyer stands for.
        $this->assertStringContainsString('وكيلاً عن', (string) $rows[1]['capacity']);
    }

    public function test_an_attendee_cannot_represent_themselves(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $page = $this->recordPage($minutes);

        // Standing for the company, then picked as the company: they stand for themselves.
        $page->set('data.attendees.new', ['present' => true, 'name' => 'زائر'])
            ->set('data.attendees.new.represents', $company->id)
            ->set('data.attendees.new.as', 'authorized')
            ->set('data.attendees.new.party_id', $company->id)
            ->assertSet('data.attendees.new.represents', null)
            ->assertSet('data.attendees.new.as', null);

        // And never saved so, however it arrives.
        MinutesService::saveRecorded($minutes, ['attendees' => [
            ['present' => true, 'name' => $company->name, 'party_id' => $company->id, 'represents' => $company->id],
        ]]);
        $this->assertNull($minutes->fresh()->attendees[0]['represents']);
    }

    public function test_the_opening_says_الحاضر_or_الحاضرين_by_how_many_attended(): void
    {
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT,
            'opening' => 'عُقد الاجتماع بحضور {{if minutes.attendees.count > 1 ? الحاضرين : الحاضر}} أدناه.',
            'attendees' => [
                ['present' => true, 'name' => 'المهاد لخدمات صيانة السفن'],
                ['present' => false, 'name' => 'محمد عبد المقصود'],
            ]]);

        $this->assertStringContainsString('بحضور الحاضر أدناه', MinutesService::composer($minutes)->bodyHtml());

        $minutes->update(['attendees' => [
            ['present' => true, 'name' => 'المهاد لخدمات صيانة السفن'],
            ['present' => true, 'name' => 'محمد عبد المقصود'],
        ]]);

        $this->assertStringContainsString('بحضور الحاضرين أدناه', MinutesService::composer($minutes->fresh())->bodyHtml());
    }

    public function test_the_meeting_is_recorded_on_a_page_in_three_steps(): void
    {
        $template = LetterTemplate::query()->where('category', 'minutes')->firstOrFail();
        // The template puts one item with the attendees; the other keeps the default (the last step).
        $template->update(['inputs' => collect($template->inputs)->map(fn (array $input) => $input['key'] === 'documents_deadline' ? [...$input, 'step' => 1] : $input)->all()]);
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => $template->id,
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        // From the minutes tab: to the page.
        $this->minutesPage()->assertActionHasUrl(TestAction::make('recordMeeting')->table($minutes), RecordMinutes::getUrl(['record' => $this->matter, 'minutes' => $minutes]));

        $page = $this->recordPage($minutes)
            ->assertOk()
            ->assertActionHasLabel('save', __('Save'))
            ->assertSee(__('Attendees and opening'))
            ->assertSee(__('Questions and answers'))
            ->assertSee(__('Other items and closing'))
            // Save beside Next, on every step.
            ->assertSeeHtml('<div class="wk-wizard-save">')
            ->assertSeeHtml('wire:click="save"');

        // Each item in its step.
        $wizard = collect($page->instance()->form->getFlatComponents(withHidden: true))->first(fn ($c) => $c instanceof Wizard);
        $fieldsOf = fn (int $step): array => collect($wizard->getChildSchema()->getComponents()[$step - 1]->getChildSchema()->getFlatFields(withHidden: true))
            ->map(fn ($field) => str($field->getStatePath(isAbsolute: false))->afterLast('.')->toString())->values()->all();
        $this->assertContains('documents_deadline', $fieldsOf(1));
        $this->assertNotContains('memos_deadline', $fieldsOf(1));
        $this->assertContains('memos_deadline', $fieldsOf(3));
        $this->assertContains('items', $fieldsOf(2));

        // Save: kept, and still on the page.
        $page->set('data.items', [['type' => 'question', 'text' => 'سؤال', 'answer' => 'جواب']])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNoRedirect();
        $this->assertSame('جواب', $minutes->fresh()->items[0]['answer']);

        // Save and close: back to the matter's minutes.
        $page->call('saveAndClose')->assertRedirect(MatterResource::getUrl('view', ['record' => $this->matter, 'tab' => 'minutes']));

        // Finalised: not recorded any more.
        $minutes->update(['status' => MatterMinutes::FINAL]);
        $this->recordPage($minutes)->assertRedirect();
    }

    public function test_new_minutes_start_with_the_templates_letterhead_else_the_default(): void
    {
        $default = Letterhead::create(['name' => 'Main', 'is_default' => true, 'elements' => Letterhead::defaultElements()]);
        $own = Letterhead::create(['name' => 'Minutes paper', 'elements' => Letterhead::defaultElements()]);
        $template = LetterTemplate::query()->where('category', 'minutes')->firstOrFail();
        $template->update(['letterhead_id' => null, 'is_default' => true]);
        $other = $template->replicate(['slug'])->fill(['name' => 'Other minutes', 'slug' => 'other-minutes', 'is_default' => false, 'letterhead_id' => $own->id]);
        $other->save();

        $this->minutesPage()
            ->mountAction(TestAction::make('newMinutes')->table())
            // The default template, with no letterhead of its own: the default letterhead.
            ->assertSet('mountedActions.0.data.letter_template_id', $template->id)
            ->assertSet('mountedActions.0.data.letterhead_id', $default->id)
            // Another template: its own.
            ->set('mountedActions.0.data.letter_template_id', $other->id)
            ->assertSet('mountedActions.0.data.letterhead_id', $own->id);
    }

    public function test_a_contact_given_again_becomes_the_latest_without_a_duplicate(): void
    {
        $party = Party::factory()->create(['phone' => ['0501111111', '0502222222'], 'email' => ['A@x.ae', 'b@x.ae']]);

        $party->addContact('+971 50 111 1111', 'a@x.ae');

        $this->assertSame(['0502222222', '0501111111'], $party->fresh()->phone);
        $this->assertSame(['b@x.ae', 'a@x.ae'], $party->fresh()->email);
        $this->assertSame('0501111111 · a@x.ae', $party->fresh()->contactLine());
    }

    public function test_the_matter_shows_each_partys_latest_phone_and_email(): void
    {
        $company = Party::where('name', 'المهاد لخدمات صيانة السفن')->sole();
        $company->update(['phone' => ['0401111111', '0402222222'], 'email' => ['old@almehad.ae', 'info@almehad.ae']]);

        Livewire::test(ViewMatter::class, ['record' => $this->matter->getRouteKey()])
            ->assertSee('0402222222 · info@almehad.ae')
            ->assertDontSee('0401111111 · ');
    }

    public function test_the_title_reads_right_in_word(): void
    {
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 2, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $path = (new LetterDocx(MinutesService::composer($minutes)))->save(storage_path('app/temp/minutes-title.docx'));
        $zip = new \ZipArchive;
        $zip->open($path);
        $document = (string) $zip->getFromName('word/document.xml');
        $styles = (string) $zip->getFromName('word/styles.xml');
        $zip->close();
        @unlink($path);

        // "(2)" one left-to-right run — not "((2".
        $this->assertMatchesRegularExpression('~<w:r>(?:<w:rPr/>|<w:rPr>(?:(?!</w:rPr>|<w:rtl/>).)*</w:rPr>)<w:t[^>]*>\(2\)</w:t>~s', $document);

        // The heading in the document's font and the PDF's size, black — not
        // Word's own Heading 2.
        $this->assertMatchesRegularExpression('~w:styleId="Heading2".*?<w:rFonts w:ascii="Calibri"[^>]*/>.*?<w:color w:val="000000"/>.*?<w:sz w:val="32"/>~s', $styles);
        $this->assertStringContainsString('<w:pStyle w:val="Heading2"/>', $document);
    }

    public function test_companies_are_addressed_as_messrs(): void
    {
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $titles = collect(MinutesService::attendeeCandidates($minutes))->pluck('title', 'name')->all();
        $this->assertSame('السادة/', $titles['المهاد لخدمات صيانة السفن']);
        $this->assertSame('الأستاذ/', $titles['محمد عبد المقصود']);

        foreach (['شركة ألفا للتجارة', 'مكتب الأول للمحاماة', 'Alpha Trading LLC', 'Beta FZE', 'مؤسسة النور', 'الفا ذ.م.م'] as $company) {
            $this->assertTrue(MinutesService::isCompany($company), $company);
        }
        foreach (['محمد شركاوي', 'Ahmed Banker', 'سارة علي'] as $person) {
            $this->assertFalse(MinutesService::isCompany($person), $person);
        }
    }

    public function test_an_empty_date_and_an_on_off_field_decide_their_parts(): void
    {
        $template = new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'inputs' => [
            ['key' => 'documents_deadline', 'label' => 'م', 'type' => 'date'],
            ['key' => 'extension', 'label' => 'تمديد', 'type' => 'toggle'],
        ], 'body' => '<p>وعليه قد تقرر، [[ مع منح الأطراف أجلاً ينتهي يوم {{input.documents_deadline.day}} الموافق {{input.documents_deadline}}، ]][[ وقد مُدد الأجل بناءً على طلب الأطراف{{input.extension}}، ]] وأقفل المحضر.</p>']);
        $body = fn (array $inputs) => (new LetterComposer($template, $this->matter, $inputs, [], 'REF/1', now()))->bodyHtml();

        // Nothing filled: both parts go, no brackets left.
        $this->assertSame('<p>وعليه قد تقرر، وأقفل المحضر.</p>', $body([]));
        $this->assertSame('<p>وعليه قد تقرر، وأقفل المحضر.</p>', $body(['documents_deadline' => null, 'extension' => false]));

        // The date given and the switch on: both in — and no "true" printed.
        $html = $body(['documents_deadline' => '2026-10-05', 'extension' => true]);
        $this->assertSame('<p>وعليه قد تقرر، مع منح الأطراف أجلاً ينتهي يوم الاثنين الموافق 05/10/2026، وقد مُدد الأجل بناءً على طلب الأطراف، وأقفل المحضر.</p>', $html);
        $this->assertStringNotContainsString(PlaceholderRenderer::ON, $html);
    }

    public function test_the_signatures_can_follow_the_text_on_every_page(): void
    {
        $letterhead = Letterhead::create(['name' => 'Minutes', 'margin_bottom' => 20, 'elements' => [
            ['type' => 'text', 'page' => Letterhead::AFTER_TEXT, 'x' => 0, 'y' => 0, 'width' => 170, 'content' => '{{minutes.signatures}}', 'font_size' => 10, 'align' => 'center', 'color' => '#111827'],
        ]]);
        $template = LetterTemplate::query()->where('category', 'minutes')->sole();
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => $template->id, 'letterhead_id' => $letterhead->id,
            'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT,
            'attendees' => [['present' => true, 'title' => 'الأستاذ/', 'name' => 'محمد عبد المقصود']]]);

        $pdf = new LetterPdf(MinutesService::composer($minutes));
        $html = (new \ReflectionMethod(LetterPdf::class, 'html'))->invoke($pdf, $letterhead, true);

        // The page's footer, on the bottom margin — and, on the last page,
        // straight after the text.
        $this->assertStringContainsString('footer: html_letterAfterText; margin-footer: 20mm;', $html);
        $this->assertSame(2, substr_count($html, 'التوقيع: '));
        // At the element's size (10 pt) — on the table and every cell,
        // never shrunk to fit.
        $this->assertStringContainsString('<table autosize="1" style="width: 100%; border-collapse: collapse; font-size: 10pt;">', $html);
        $this->assertStringContainsString('vertical-align: top; font-size: 10pt;">', $html);

        // In the text: at the size its placeholder was written in.
        $template->update(['body' => '<p><span data-font-size="9pt" style="font-size: 9pt">{{minutes.signatures}}</span></p>']);
        $body = MinutesService::composer($minutes->fresh())->bodyHtml();
        $this->assertStringContainsString('<table autosize="1" style="font-size: 9pt; width: 100%;', $body);
        $this->assertStringContainsString('<td style="font-size: 9pt; width: 33.3%;', $body);
        $this->assertStringNotContainsString('position: absolute; left: 0mm; top: 0mm', $html);
        $this->assertStringStartsWith('%PDF', $pdf->render());

        // Word: at the foot of each page.
        $path = (new LetterDocx(MinutesService::composer($minutes)))->save(storage_path('app/test-minutes-after-text.docx'));
        $zip = new \ZipArchive;
        $zip->open($path);
        $footers = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->filter(fn ($n) => str_starts_with($n, 'word/footer'))
            ->map(fn ($n) => $zip->getFromName($n))->implode('');
        $zip->close();
        @unlink($path);
        $this->assertStringContainsString('محمد عبد المقصود', $footers);
    }

    public function test_finalised_minutes_are_filed_and_keep_their_wording(): void
    {
        $template = LetterTemplate::query()->where('category', 'minutes')->sole();
        $minutes = MatterMinutes::create(['matter_id' => $this->matter->id, 'letter_template_id' => $template->id, 'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);

        $this->minutesPage()->callAction(TestAction::make('finalise')->table($minutes))->assertHasNoFormErrors();

        $minutes->refresh();
        $this->assertTrue($minutes->isFinal());
        $attachment = $this->matter->attachments()->sole();
        $this->assertSame('minutes', $attachment->type);
        $this->assertSame($attachment->id, $minutes->attachment_id);
        $this->assertStringStartsWith('%PDF', Storage::disk('public')->get($attachment->path));

        // The template changed later: these minutes read as finalised.
        $template->update(['body' => '<p>نص آخر.</p>']);
        $this->assertStringContainsString('محضر الخبرة الحسابية', MinutesService::composer($minutes->fresh())->bodyHtml());

        // Final: no more recording, until reopened.
        $this->minutesPage()->assertActionHidden(TestAction::make('recordMeeting')->table($minutes))->callAction(TestAction::make('reopen')->table($minutes));
        $this->assertFalse($minutes->fresh()->isFinal());
    }
}
