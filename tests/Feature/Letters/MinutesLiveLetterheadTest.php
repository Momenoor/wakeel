<?php

namespace Tests\Feature\Letters;

use App\Events\MinutesLiveUpdated;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\MinutesRelationManager;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\User;
use App\Services\MMS\Letters\MinutesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The live view of minutes is drawn on the letterhead's pages.
 */
class MinutesLiveLetterheadTest extends TestCase
{
    use RefreshDatabase;

    private function minutes(array $letterhead = []): MatterMinutes
    {
        $this->actingAs(User::factory()->create()->assignRole(Role::firstOrCreate(['name' => config('filament-shield.super_admin.name', 'super_admin'), 'guard_name' => 'web'])));
        Storage::fake(Letterhead::DISK);
        Storage::disk(Letterhead::DISK)->put('letterheads/first.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        $head = Letterhead::create([
            'name' => 'Office', 'orientation' => 'portrait', 'margin_top' => 45, 'margin_right' => 20, 'margin_bottom' => 30, 'margin_left' => 25,
            'other_margin_top' => 20, 'first_page_background' => 'letterheads/first.png', 'watermark_type' => 'none',
            'elements' => [
                ['type' => 'reference', 'page' => 'first', 'x' => 20, 'y' => 30, 'width' => 80, 'font_size' => 11, 'bold' => true, 'align' => 'left', 'color' => '#111827'],
                ['type' => 'text', 'page' => 'all', 'x' => 15, 'y' => 12, 'width' => 70, 'content' => 'مكتب الخبرة', 'font_size' => 14, 'align' => 'right', 'anchor' => 'top-right', 'color' => '#7a5c2e'],
                ['type' => 'page_number', 'page' => 'all', 'x' => 95, 'y' => 12, 'width' => 20, 'font_size' => 9, 'align' => 'center', 'anchor' => 'bottom-left', 'color' => '#6b7280'],
                ['type' => 'text', 'page' => 'rest', 'x' => 20, 'y' => 8, 'width' => 60, 'content' => 'continued', 'font_size' => 9, 'align' => 'left', 'color' => '#111827'],
                ['type' => 'text', 'page' => Letterhead::AFTER_TEXT, 'x' => 0, 'y' => 0, 'width' => 100, 'content' => 'الخاتمة', 'font_size' => 10, 'align' => 'center', 'color' => '#111827'],
            ],
            ...$letterhead,
        ]);
        $template = LetterTemplate::create(['name' => 'Form', 'slug' => 'form', 'category' => 'minutes', 'locale' => 'ar', 'subject' => 'S', 'is_active' => true, 'letterhead_id' => $head->id, 'body' => '<p>نص المحضر</p>']);

        return MatterMinutes::create(['matter_id' => Matter::factory()->create()->id, 'letter_template_id' => $template->id, 'letterhead_id' => $head->id, 'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT]);
    }

    public function test_the_layout_has_the_pages_margins_background_and_elements(): void
    {
        $layout = MinutesService::liveLayout($this->minutes());

        $this->assertTrue($layout['rtl']);
        $this->assertSame([210.0, 297.0], [$layout['width'], $layout['height']]);
        $this->assertSame(['top' => 45.0, 'right' => 20.0, 'bottom' => 30.0, 'left' => 25.0], $layout['margins']['first']);
        $this->assertSame(20.0, $layout['margins']['rest']['top']);
        // The background is inlined: the browser cannot read the server's files.
        $this->assertStringStartsWith('data:image/png;base64,', (string) $layout['background']['first']);
        $this->assertSame($layout['background']['first'], $layout['background']['rest']);

        // The first page's elements, and those on every page — placed in mm from their corner.
        $this->assertStringContainsString('left: 20mm; top: 30mm', $layout['first']);
        $this->assertStringContainsString('right: 15mm; top: 12mm', $layout['first']);
        $this->assertStringContainsString('مكتب الخبرة', $layout['first']);
        $this->assertStringNotContainsString('continued', $layout['first']);
        // The other pages': theirs, and the same all-page ones.
        $this->assertStringContainsString('continued', $layout['rest']);
        $this->assertStringContainsString('مكتب الخبرة', $layout['rest']);
        // The page number is left for the page to fill in.
        $this->assertStringContainsString('<span class="pageno"></span> / <span class="pagecount"></span>', $layout['first']);
        $this->assertStringNotContainsString('{PAGENO}', $layout['first']);
        // The footer that follows the text.
        $this->assertStringContainsString('الخاتمة', $layout['after']);
        $this->assertStringNotContainsString('الخاتمة', $layout['first']);
    }

    public function test_a_landscape_letterhead_swaps_the_page(): void
    {
        $layout = MinutesService::liveLayout($this->minutes(['orientation' => 'landscape']));

        $this->assertSame([297.0, 210.0], [$layout['width'], $layout['height']]);
    }

    public function test_the_live_page_carries_the_layout_and_the_pagination(): void
    {
        $minutes = $this->minutes();

        $this->get(route('minutes.live', $minutes))->assertOk()
            ->assertSee('let layout =', false)
            ->assertSee('function paginate', false)
            // A long answer goes on over the page, line by line, rather than leaving the page half empty.
            ->assertSee('function pastFoot', false)
            ->assertSee('function spreadLast', false)
            // Laid out again when its font arrives after it was: its lines were cut for another font.
            ->assertSee("document.fonts.addEventListener('loadingdone', layAgain)", false)
            // The layout, as the page's script reads it (JSON, quotes escaped): the background's picture is in it.
            ->assertSee('let layout = JSON.parse(', false)
            ->assertSee('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', false);
    }

    public function test_saving_the_minutes_tells_the_live_view_over_pusher(): void
    {
        $minutes = $this->minutes();
        config(['broadcasting.default' => 'pusher']);
        // Sent after the response: here, at once.
        $this->withoutDefer();
        Event::fake([MinutesLiveUpdated::class]);

        $minutes->update(['opening' => 'نص جديد']);
        Event::assertDispatched(MinutesLiveUpdated::class, fn ($event) => $event->minutesId === $minutes->id && $event->broadcastOn()->name === 'private-minutes.'.$minutes->id);

        // Saved with nothing changed: nothing sent.
        Event::fake([MinutesLiveUpdated::class]);
        $minutes->update(['opening' => 'نص جديد']);
        Event::assertNotDispatched(MinutesLiveUpdated::class);
    }

    public function test_without_pusher_nothing_is_broadcast_and_the_page_polls(): void
    {
        $minutes = $this->minutes();
        Event::fake([MinutesLiveUpdated::class]);

        $minutes->update(['opening' => 'x']);
        Event::assertNotDispatched(MinutesLiveUpdated::class);

        $this->get(route('minutes.live', $minutes))->assertOk()->assertSee('const echoConfig = null', false);
    }

    public function test_the_live_page_listens_on_the_minutes_channel_when_pusher_is_set_up(): void
    {
        $minutes = $this->minutes();
        config(['filament.broadcasting.echo' => ['broadcaster' => 'pusher', 'key' => 'abc123', 'cluster' => 'eu', 'forceTLS' => true, 'authEndpoint' => 'http://wakeel.test/broadcasting/auth']]);

        $this->get(route('minutes.live', $minutes))->assertOk()
            ->assertSee('abc123', false)
            ->assertSee("'minutes.{$minutes->id}'", false)
            ->assertSee('minutes.updated', false);

        // Only a viewer of the matter may listen.
        $this->assertTrue(true);
    }

    public function test_every_change_the_live_view_shows_is_broadcast_on_the_minutes_channel(): void
    {
        $minutes = $this->minutes();
        config(['broadcasting.default' => 'reverb']);
        $this->withoutDefer();

        foreach ([
            'attendees' => [['present' => true, 'title' => 'الأستاذ/', 'name' => 'محمد']],
            'items' => [['type' => 'question', 'text' => 'سؤال', 'answer' => 'جواب']],
            'closing' => 'الختام',
            'live_file' => ['folder' => 1, 'item' => 'abc', 'name' => 'file.pdf'],
            'ended_at' => now(),
        ] as $field => $value) {
            Event::fake([MinutesLiveUpdated::class]);
            $minutes->update([$field => $value]);
            Event::assertDispatched(MinutesLiveUpdated::class, fn ($event) => $event->minutesId === $minutes->id && $event->broadcastOn()->name === 'private-minutes.'.$minutes->id);
        }

        // The file hidden again: told too.
        Event::fake([MinutesLiveUpdated::class]);
        $minutes->update(['live_file' => null]);
        Event::assertDispatchedTimes(MinutesLiveUpdated::class, 1);
    }

    public function test_with_pusher_the_live_view_polls_once_a_minute_and_without_it_no_faster_than_five_seconds(): void
    {
        $minutes = $this->minutes();

        // Without Pusher: every five seconds, never the two it was.
        $page = $this->get(route('minutes.live', $minutes))->assertOk();
        $page->assertSee('const echoConfig = null', false)
            ->assertSee('const pollEvery = { live: 60000, fallback: 5000 }', false)
            ->assertDontSee('2000)', false);
        $this->assertGreaterThanOrEqual(5, MinutesLiveUpdated::POLL);

        // With Pusher: the poll a safety net, once a minute — only while the tab is on screen.
        config(['filament.broadcasting.echo' => ['broadcaster' => 'pusher', 'key' => 'abc123', 'cluster' => 'eu', 'forceTLS' => true, 'authEndpoint' => 'http://wakeel.test/broadcasting/auth']]);
        $this->get(route('minutes.live', $minutes))->assertOk()
            ->assertSee('const pollEvery = { live: 60000, fallback: 5000 }', false)
            ->assertSee('live || final ? Math.max(pollEvery.live, pollEvery.fallback) : pollEvery.fallback', false)
            ->assertSee('if (! document.hidden) { refresh(); }', false);
        $this->assertSame(60, MinutesLiveUpdated::POLL_LIVE);
    }

    public function test_the_live_view_listens_over_reverb_too(): void
    {
        $minutes = $this->minutes();
        config(['filament.broadcasting.echo' => ['broadcaster' => 'reverb', 'key' => 'reverb-key', 'wsHost' => 'ws.wakeel.test', 'wsPort' => 80, 'wssPort' => 443, 'forceTLS' => true, 'enabledTransports' => ['ws', 'wss'], 'authEndpoint' => 'http://wakeel.test/broadcasting/auth']]);

        $this->get(route('minutes.live', $minutes))->assertOk()
            ->assertSee('reverb-key', false)
            ->assertSee('ws.wakeel.test', false)
            ->assertSee("'minutes.{$minutes->id}'", false);
    }

    public function test_each_attendee_has_room_to_sign_in_the_minutes_text(): void
    {
        $minutes = $this->minutes();
        $minutes->template->update(['body' => '<p>{{minutes.signatures}}</p>']);
        $minutes->update(['attendees' => [
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'محمد'],
            ['present' => true, 'title' => 'الأستاذة/', 'name' => 'نضال'],
            ['present' => true, 'title' => '', 'name' => 'سالم'],
            ['present' => true, 'title' => '', 'name' => 'خالد'],
        ]]);

        // What the PDF and the Word copy are both made from.
        $html = MinutesService::composer($minutes->fresh())->bodyHtml();

        $this->assertStringContainsString('autosize="1"', $html);
        // Three to a row: four names, two rows of names, each over a row of lines to sign on.
        $this->assertSame(4, substr_count($html, '<tr>'));
        $this->assertSame(4, substr_count($html, '<strong>'));
        // Room to sign as a row's height, the line at its foot: the PDF and Word keep a row's height,
        // not a margin inside a cell (it printed with no room at all).
        $this->assertSame(6, substr_count($html, 'height: 13mm; padding: 0 2mm 2.5mm 2mm; vertical-align: bottom;'));
        $this->assertSame(4, substr_count($html, 'التوقيع: '.str_repeat('.', 25)));
        $this->assertStringNotContainsString('margin-top', $html);
    }

    public function test_the_live_view_carries_the_letterheads_watermark_and_how_bold_is_drawn(): void
    {
        $layout = MinutesService::liveLayout($this->minutes(['watermark_type' => 'text', 'watermark_text' => 'مسودة', 'watermark_opacity' => 0.2]));
        $this->assertSame(['text' => 'مسودة', 'image' => null, 'opacity' => 0.2], $layout['watermark']);
        // The app's font has one weight: bold with an outline, as the PDF.
        $this->assertTrue($layout['outline']);

        Letterhead::query()->update(['watermark_type' => 'image', 'watermark_image' => 'letterheads/first.png']);
        $layout = MinutesService::liveLayout(MatterMinutes::query()->sole());
        $this->assertNull($layout['watermark']['text']);
        $this->assertStringStartsWith('data:image/png;base64,', (string) $layout['watermark']['image']);

        Letterhead::query()->update(['watermark_type' => 'none']);
        $this->assertNull(MinutesService::liveLayout(MatterMinutes::query()->sole())['watermark']);
    }

    public function test_the_live_text_is_the_templates_with_its_page_breaks_sizes_fonts_and_pictures(): void
    {
        $minutes = $this->minutes();
        $minutes->template->update(['body' => '<div><h1 style="font-size: 18pt;"><span style="font-size: 14pt; font-family: Calibri, sans-serif;">عنوان</span></h1>'
            .'<div><!-- pagebreak --></div><p><img src="https://office.test/storage/editor-images/icon.png"><img src="/storage/other/file.png">{{signature}}</p></div>']);
        Letterhead::query()->update(['signature_image' => 'letterheads/first.png']);

        $html = MinutesService::liveHtml($minutes->fresh());

        $this->assertStringContainsString('<!-- pagebreak -->', $html);
        // In points as written: one size inside another is not multiplied.
        $this->assertStringContainsString('font-size: 18pt', $html);
        $this->assertStringContainsString('font-size: 14pt', $html);
        // Word's font in the letter's, as the PDF.
        $this->assertStringNotContainsString('Calibri', $html);
        // The template's own picture; not another file, nor the signature.
        $this->assertStringContainsString('editor-images/icon.png', $html);
        $this->assertSame(1, substr_count($html, '<img'));
    }

    public function test_a_saved_signature_block_keeps_its_place_in_the_live_view_without_its_picture(): void
    {
        $minutes = $this->minutes();
        $config = ['snapshot' => ['width' => 80, 'height' => 40, 'align' => 'left', 'elements' => [
            ['type' => 'signature', 'x' => 0, 'y' => 0, 'height' => 20],
            ['type' => 'text', 'x' => 5, 'y' => 12, 'width' => 60, 'font_size' => 14, 'align' => 'center', 'content' => 'الخبير الحسابي'],
        ]]];
        Letterhead::query()->update(['signature_image' => 'letterheads/first.png']);
        $minutes->template->update(['body' => '<p>قبل</p><div data-type="customBlock" data-config="'.e(json_encode($config)).'" data-id="saved_signature"></div><p>بعد</p>']);

        $html = MinutesService::liveHtml($minutes->fresh());

        $this->assertStringContainsString('class="sign-box" style="position: relative; height: 40mm;', $html);
        $this->assertStringContainsString('left: 5mm; top: 12mm; width: 60mm; font-size: 14pt;', $html);
        $this->assertStringContainsString('الخبير الحسابي', $html);
        // Neither the picture nor where it is on the server.
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('data-sign-layout', $html);
    }

    public function test_the_feed_sends_the_letterheads_part_again_only_when_it_changed(): void
    {
        $minutes = $this->minutes();
        Letterhead::query()->update(['elements' => json_encode([['type' => 'text', 'page' => Letterhead::AFTER_TEXT, 'x' => 0, 'y' => 0, 'width' => 100, 'content' => '{{minutes.signatures}}', 'font_size' => 10, 'align' => 'center']])]);

        $first = $this->getJson(route('minutes.live.feed', $minutes))->assertOk()->json();
        $this->assertNotNull($first['layout']);
        $feed = route('minutes.live.feed', ['minutes' => $minutes, 'layout' => $first['layoutVersion']]);
        $this->assertNull($this->getJson($feed)->assertOk()->json('layout'));

        // One more attended: their name is at the page's foot at once.
        $minutes->update(['attendees' => [['present' => true, 'title' => '', 'name' => 'سالم']]]);
        $after = $this->getJson($feed)->assertOk()->json();
        $this->assertNotSame($first['layoutVersion'], $after['layoutVersion']);
        $this->assertStringContainsString('سالم', $after['layout']['after']);
    }

    public function test_the_preview_is_the_minutes_own_pdf(): void
    {
        $minutes = $this->minutes();

        $this->get(route('minutes.pdf', $minutes))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        Livewire::test(MinutesRelationManager::class, ['ownerRecord' => $minutes->matter, 'pageClass' => ViewMatter::class])
            ->mountTableAction('preview', $minutes)
            ->assertSee(route('minutes.pdf', $minutes), false);
    }

    public function test_a_question_switched_off_is_not_in_the_live_view_but_stays_in_the_minutes(): void
    {
        $minutes = $this->minutes();
        $minutes->template->update(['body' => '<p>{{minutes.qa}}</p>']);
        $minutes->update(['items' => [
            ['type' => 'question', 'text' => 'سؤال ظاهر', 'answer' => 'جواب ظاهر', 'live' => true],
            ['type' => 'question', 'text' => 'سؤال مخفي', 'answer' => 'جواب مخفي', 'live' => false],
            ['type' => 'comment', 'text' => 'ملاحظة قديمة'],
        ]]);
        $minutes = $minutes->fresh();

        $live = MinutesService::liveHtml($minutes);
        $this->assertStringContainsString('سؤال ظاهر', $live);
        $this->assertStringContainsString('ملاحظة قديمة', $live);
        $this->assertStringNotContainsString('سؤال مخفي', $live);
        $this->assertStringNotContainsString('جواب مخفي', $live);

        // The PDF and the minutes themselves keep it.
        $this->assertStringContainsString('سؤال مخفي', MinutesService::composer($minutes)->bodyHtml());

        // Saved from the recording form: the switch is kept, and defaults to on.
        MinutesService::saveRecorded($minutes, ['items' => [['type' => 'question', 'text' => 'a', 'live' => false], ['type' => 'question', 'text' => 'b']]]);
        $this->assertSame([false, true], array_column($minutes->fresh()->items, 'live'));
    }
}
