<?php

namespace Tests\Feature\Letters;

use App\Enums\LetterTemplateCategories;
use App\Filament\Mms\Resources\LetterTemplates\Actions\PreviewLetterTemplateAction;
use App\Models\ExpertiseArea;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\Type;
use App\Models\User;
use App\Services\MMS\Letters\LetterComposer;
use App\Services\MMS\Letters\LetterDocx;
use App\Services\MMS\Letters\LetterPdf;
use App\Services\MMS\Letters\MinutesService;
use App\Services\Placeholders\ExpertPlaceholders;
use App\Services\Placeholders\MatterPlaceholders;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Support\Marks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/**
 * The form-like parts of minutes: {{if …}} with a word, {{box …}} and
 * {{radio …}} as pictures, and who attended / was absent, by side.
 */
class MinutesAttendanceMarksTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_choice_can_compare_with_a_word(): void
    {
        $values = ['input.meeting_type' => 'Online', 'input.n' => '3'];

        $this->assertSame('YES', PlaceholderRenderer::apply('{{if input.meeting_type = online ? YES : NO}}', $values));
        $this->assertSame('NO', PlaceholderRenderer::apply('{{if input.meeting_type = visit ? YES : NO}}', $values));
        $this->assertSame('YES', PlaceholderRenderer::apply('{{if input.meeting_type != visit ? YES : NO}}', $values));
        $this->assertSame('YES', PlaceholderRenderer::apply('{{if input.meeting_type = "Online" ? YES : NO}}', ['input.meeting_type' => 'online']));
        // A phrase in quotes; Arabic too.
        $this->assertSame('YES', PlaceholderRenderer::apply('{{if input.t = "عن بعد" ? YES : NO}}', ['input.t' => 'عن بعد']));
        // Numbers still compare as numbers.
        $this->assertSame('YES', PlaceholderRenderer::apply('{{if input.n > 2 ? YES : NO}}', $values));
        $this->assertSame('YES', PlaceholderRenderer::apply('{{if input.n = 3.0 ? YES : NO}}', $values));
        // A tag not known here is left to be decided later.
        $this->assertSame('{{if input.later = x ? YES : NO}}', PlaceholderRenderer::apply('{{if input.later = x ? YES : NO}}', $values));
    }

    public function test_box_and_radio_are_pictures_ticked_where_the_condition_holds(): void
    {
        $values = ['minutes.attendees.claimant.count' => '2', 'minutes.attendees.interpreter.count' => '0', 'input.meeting_type' => 'online'];

        $on = Marks::box(true);
        $off = Marks::box(false);
        $this->assertNotSame($on, $off);
        $this->assertStringStartsWith('<img src="data:image/png;base64,', $on);

        $this->assertSame($on, PlaceholderRenderer::apply('{{box minutes.attendees.claimant.count > 0}}', $values));
        // The editor writes > as &gt;.
        $this->assertSame($on, PlaceholderRenderer::apply('{{box minutes.attendees.claimant.count &gt; 0}}', $values));
        $this->assertSame($off, PlaceholderRenderer::apply('{{box minutes.attendees.interpreter.count > 0}}', $values));
        $this->assertSame(Marks::radio(true), PlaceholderRenderer::apply('{{radio input.meeting_type = online}}', $values));
        $this->assertSame(Marks::radio(false), PlaceholderRenderer::apply('{{radio input.meeting_type = visit}}', $values));
        // A tag alone: ticked when not empty. Not known yet: left as it is.
        $this->assertSame($on, PlaceholderRenderer::apply('{{box input.meeting_type}}', $values));
        $this->assertSame('{{box input.later}}', PlaceholderRenderer::apply('{{box input.later}}', $values));
    }

    public function test_attendees_and_absentees_are_told_apart_by_side(): void
    {
        $this->actingAs(User::factory()->create());
        $matter = Matter::factory()->create();
        $claimant = $this->party($matter, 'plaintiff', 'شركة المدعي');
        $defendant = $this->party($matter, 'defendant', 'شركة المدعى عليه');
        $claimantLawyer = MatterParty::create(['matter_id' => $matter->id, 'role' => 'representative', 'type' => 'lawyer', 'parent_id' => $claimant->id, 'party_id' => Party::factory()->create()->id]);

        $attendees = [
            ['present' => true, 'title' => 'السيد/', 'name' => 'مندوب المدعي', 'party_id' => $claimant->party_id],
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'محامي المدعي', 'party_id' => $claimantLawyer->party_id, 'represents' => $claimant->party_id],
            ['present' => false, 'title' => '', 'name' => 'مندوب المدعى عليه', 'party_id' => $defendant->party_id],
            ['present' => true, 'title' => '', 'name' => 'فلان', 'capacity' => 'مترجم'],
            ['present' => true, 'title' => '', 'name' => 'Jane', 'capacity' => 'Interpreter'],
            ['present' => true, 'title' => '', 'name' => 'شخص آخر', 'party_id' => 999999],
            ['present' => false, 'title' => '', 'name' => 'غائب آخر'],
            ['present' => true, 'title' => '', 'name' => ''],   // no name: not counted
        ];

        $composer = new LetterComposer(new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'body' => '<p>x</p>']), $matter, [LetterComposer::MINUTES => ['attendees' => $attendees]]);
        $values = $composer->values();

        $this->assertSame('السيد/ مندوب المدعي، الأستاذ/ محامي المدعي', $values['minutes.attendees.claimant']);
        $this->assertSame('2', $values['minutes.attendees.claimant.count']);
        $this->assertSame('0', $values['minutes.attendees.defendant.count']);
        $this->assertSame('', $values['minutes.attendees.defendant']);
        $this->assertSame('1', $values['minutes.absentees.defendant.count']);
        $this->assertSame('مندوب المدعى عليه', $values['minutes.absentees.defendant']);
        $this->assertSame('فلان، Jane', $values['minutes.attendees.interpreter']);
        $this->assertSame('2', $values['minutes.attendees.interpreter.count']);
        $this->assertSame('شخص آخر', $values['minutes.attendees.others']);
        $this->assertSame('غائب آخر', $values['minutes.absentees.others']);
        $this->assertSame('2', $values['minutes.absentees.count']);
        // The block of everyone who attended counts as before.
        $this->assertSame('5', $values['minutes.attendees.count']);
    }

    public function test_the_attendance_table_reaches_the_pdf_and_word_with_its_marks(): void
    {
        $this->actingAs(User::factory()->create());
        $matter = Matter::factory()->create();
        $claimant = $this->party($matter, 'plaintiff', 'شركة المدعي');
        $body = '<table><tr><td><p>{{box minutes.attendees.claimant.count > 0}}</p></td><td><p>{{minutes.attendees.claimant}}</p></td></tr>'
            .'<tr><td><p>{{box minutes.attendees.defendant.count > 0}}</p></td><td><p>{{minutes.attendees.defendant}}</p></td></tr></table>'
            .'<p>{{radio input.type = online}} عن بعد {{radio input.type = visit}} انتقال</p>';
        $template = new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'body' => $body, 'inputs' => [['key' => 'type', 'label' => 'Type', 'type' => 'select']]]);
        $composer = new LetterComposer($template, $matter, [
            'type' => 'online',
            LetterComposer::MINUTES => ['attendees' => [['present' => true, 'name' => 'مندوب', 'party_id' => $claimant->party_id]]],
        ]);

        $html = $composer->bodyHtml();
        $this->assertStringContainsString(Marks::box(true), $html);
        $this->assertStringContainsString(Marks::box(false), $html);
        $this->assertStringContainsString(Marks::radio(true), $html);
        $this->assertStringContainsString(Marks::radio(false), $html);
        $this->assertStringContainsString('مندوب', $html);
        $this->assertStringNotContainsString('{{', $html);
        $this->assertStringStartsWith('%PDF', (new LetterPdf($composer))->render());

        $docx = (new LetterDocx($composer))->save(storage_path('app/temp/test-marks.docx'));
        $zip = new ZipArchive;
        $zip->open($docx);
        $media = collect(range(0, $zip->numFiles - 1))->map(fn (int $i) => $zip->getNameIndex($i))->filter(fn ($name) => str_starts_with((string) $name, 'word/media/'))->count();
        $zip->close();
        @unlink($docx);

        $this->assertGreaterThan(0, $media, 'the marks are in the Word file as pictures');
    }

    public function test_the_experts_areas_of_expertise_are_one_placeholder_with_commas(): void
    {
        $this->actingAs(User::factory()->create());
        // Areas are seeded; named here so the test does not depend on their wording.
        ExpertiseArea::updateOrCreate(['key' => 'accounting'], ['name_en' => 'Accounting', 'name_ar' => 'المحاسبة']);
        ExpertiseArea::updateOrCreate(['key' => 'engineering'], ['name_en' => 'Engineering', 'name_ar' => 'الهندسة']);

        $matter = Matter::factory()->create();
        foreach (['accounting', 'engineering', 'accounting'] as $field) {
            MatterParty::create(['matter_id' => $matter->id, 'role' => 'expert', 'type' => 'certified',
                'party_id' => Party::factory()->create(['role' => ['role' => ['expert'], 'type' => ['certified'], 'field' => $field]])->id]);
        }
        // An assistant's expertise is not the matter's.
        MatterParty::create(['matter_id' => $matter->id, 'role' => 'expert', 'type' => 'assistant',
            'party_id' => Party::factory()->create(['role' => ['role' => ['expert'], 'type' => ['assistant'], 'field' => 'other']])->id]);

        $make = fn (string $locale) => (new LetterComposer(new LetterTemplate(['locale' => $locale, 'subject' => 'S', 'body' => '<p>{{matter.expertise}}</p>']), $matter->fresh()))->values()['matter.expertise'];

        // Each once, a comma between, in the letter's own language.
        $this->assertSame('المحاسبة, الهندسة', $make('ar'));
        $this->assertSame('Accounting, Engineering', $make('en'));
        $this->assertSame('', ExpertPlaceholders::expertise([]));
        $this->assertStringContainsString('المحاسبة, الهندسة', (new LetterComposer(new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'body' => '<p>{{matter.expertise}}</p>']), $matter->fresh()))->bodyHtml());
        $this->assertArrayHasKey('matter.expertise', LetterComposer::catalog());
    }

    public function test_each_sides_lawyers_come_from_the_matters_parties(): void
    {
        $this->actingAs(User::factory()->create());
        $matter = Matter::factory()->create();
        $claimant = $this->party($matter, 'plaintiff', 'شركة المدعي');
        $defendant = $this->party($matter, 'defendant', 'شركة المدعى عليه');
        foreach ([[$claimant, 'ريما الجرشي'], [$claimant, 'محامٍ ثانٍ'], [$defendant, 'مسلم الكثيري']] as [$main, $name]) {
            MatterParty::create(['matter_id' => $matter->id, 'role' => 'representative', 'type' => 'lawyer', 'parent_id' => $main->id, 'party_id' => Party::factory()->create(['name' => $name])->id]);
        }
        // Someone who only attended for the claimant is no lawyer.
        MatterParty::create(['matter_id' => $matter->id, 'role' => 'attendee', 'type' => 'attendee', 'parent_id' => $claimant->id, 'party_id' => Party::factory()->create(['name' => 'حاضر فقط'])->id]);

        $values = (new LetterComposer(new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'body' => '<p>x</p>']), $matter->fresh()))->values();

        $this->assertSame('ريما الجرشي, محامٍ ثانٍ', $values['matter.plaintiffs.representatives']);
        $this->assertSame('2', $values['matter.plaintiffs.representatives.count']);
        $this->assertSame('مسلم الكثيري', $values['matter.defendants.representatives']);
        $this->assertSame('1', $values['matter.defendants.representatives.count']);
        $this->assertArrayHasKey('matter.plaintiffs.representatives', LetterComposer::catalog());
        // And one by one, for {{each …}}.
        $this->assertSame("ريما الجرشي\u{1F}محامٍ ثانٍ", $values[PlaceholderRenderer::EACH.'matter.plaintiffs.representatives']);
    }

    public function test_the_templates_preview_of_minutes_has_a_sample_meeting(): void
    {
        $this->actingAs(User::factory()->create());
        $matter = Matter::factory()->create();
        $claimant = $this->party($matter, 'plaintiff', 'شركة المدعي');
        $this->party($matter, 'defendant', 'شركة المدعى عليه');
        MatterParty::create(['matter_id' => $matter->id, 'role' => 'representative', 'type' => 'lawyer', 'parent_id' => $claimant->id, 'party_id' => Party::factory()->create(['name' => 'محامي المدعي'])->id]);
        $matter = $matter->fresh();

        $minutes = new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'category' => LetterTemplateCategories::MINUTES, 'body' => '<p>x</p>']);
        $values = (new LetterComposer($minutes, $matter, PreviewLetterTemplateAction::sampleInputs($minutes, $matter)))->values();

        // The claimant's side (the party and its lawyer) attended, the defendant did not, an interpreter did.
        $this->assertSame('2', $values['minutes.attendees.claimant.count']);
        $this->assertSame('0', $values['minutes.attendees.defendant.count']);
        $this->assertSame('1', $values['minutes.absentees.defendant.count']);
        $this->assertSame('1', $values['minutes.attendees.interpreter.count']);
        $this->assertSame('1', $values['minutes.number']);
        $this->assertNotSame('', $values['meeting.date']);
        $this->assertNotSame('', $values['meeting.time']);

        // A letter has no meeting: nothing added.
        $letter = new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'category' => LetterTemplateCategories::LETTER, 'body' => '<p>x</p>']);
        $this->assertArrayNotHasKey(LetterComposer::MINUTES, PreviewLetterTemplateAction::sampleInputs($letter, $matter));
    }

    public function test_the_live_view_of_minutes_keeps_the_forms_pictures_and_styles_its_tables(): void
    {
        $this->actingAs(User::factory()->create()->assignRole(Role::firstOrCreate(['name' => config('filament-shield.super_admin.name', 'super_admin'), 'guard_name' => 'web'])));
        $matter = Matter::factory()->create();
        $claimant = $this->party($matter, 'plaintiff', 'شركة المدعي');
        $template = LetterTemplate::create(['name' => 'Form', 'slug' => 'form', 'category' => 'minutes', 'locale' => 'ar', 'subject' => 'S', 'is_active' => true,
            'body' => '<table><tbody><tr><td data-bw="1"><p>{{box minutes.attendees.claimant.count > 0}}</p></td><td><p>{{minutes.attendees.claimant}}</p></td></tr></tbody></table>'
                .'<p><img src="/storage/signature.png"></p>']);
        $minutes = MatterMinutes::create([
            'matter_id' => $matter->id, 'letter_template_id' => $template->id, 'number' => 1, 'meeting_at' => '2026-09-30 16:00:00', 'status' => MatterMinutes::DRAFT,
            'attendees' => [['present' => true, 'name' => 'مندوب المدعي', 'party_id' => $claimant->party_id]],
        ]);

        $html = MinutesService::liveHtml($minutes);
        // The ticked box is there; a signature file is not (it is on the server, not for the screen).
        $this->assertStringContainsString(Marks::box(true), $html);
        $this->assertStringContainsString('مندوب المدعي', $html);
        $this->assertStringNotContainsString('/storage/signature.png', $html);

        // The page and its feed carry it, and the page styles tables as the PDF does.
        $this->get(route('minutes.live', $minutes))->assertOk()
            ->assertSee('border-collapse: collapse', false)
            ->assertSee(substr(Marks::box(true), strpos(Marks::box(true), ',') + 1, 60), false);
        $this->assertStringContainsString(Marks::box(true), (string) $this->getJson(route('minutes.live.feed', $minutes))->assertOk()->json('html'));
    }

    public function test_a_sides_capacity_is_a_placeholder_and_an_item_of_each(): void
    {
        $matter = Matter::factory()->create();
        $matter->type->update(['party_capacities' => ['plaintiff' => 'المتنازع']]);
        $this->party($matter->fresh(), 'plaintiff', 'شركة أ');
        $this->party($matter, 'plaintiff', 'شركة ب');
        $this->party($matter, 'defendant', 'شركة ج');
        $matter = $matter->fresh();

        $values = MatterPlaceholders::values($matter);
        $this->assertSame('المتنازع', $values['matter.plaintiff_capacity']);
        $this->assertSame(Type::sideLabel($matter->type, 'defendant'), $values['matter.defendant_capacity']);

        $text = '<p>{{each matter.plaintiffs}}</p><p>{{item.number}} {{item.name}} ({{item.capacity}})</p><p>{{/each}}</p>';
        $out = PlaceholderRenderer::each($text, $values);
        $this->assertStringContainsString('1 شركة أ (المتنازع)', $out);
        $this->assertStringContainsString('2 شركة ب (المتنازع)', $out);
    }

    private function party(Matter $matter, string $type, string $name): MatterParty
    {
        return MatterParty::create(['matter_id' => $matter->id, 'role' => 'party', 'type' => $type, 'party_id' => Party::factory()->create(['name' => $name])->id]);
    }

    public function test_the_main_parties_absent_are_named_with_their_capacities_without_their_representatives(): void
    {
        $this->actingAs(User::factory()->create());
        $matter = Matter::factory()->create();
        $claimant = $this->party($matter, 'plaintiff', 'شركة المدعي');
        $defendant = $this->party($matter, 'defendant', 'شركة النور');
        $second = $this->party($matter, 'defendant', 'مؤسسة الأمل');
        $lawyer = MatterParty::create(['matter_id' => $matter->id, 'role' => 'representative', 'type' => 'lawyer', 'parent_id' => $defendant->id, 'party_id' => Party::factory()->create(['name' => 'مكتب الهاشمي'])->id]);
        $values = fn (array $attendees): array => (new LetterComposer(new LetterTemplate(['locale' => 'ar', 'subject' => 'S', 'body' => '<p>x</p>']), $matter, [LetterComposer::MINUTES => ['attendees' => $attendees]]))->values();

        // The claimant came itself; neither defendant did, and their lawyer stayed away too: both absent, by their own
        // names with their capacities — the lawyer, a representative, not among them.
        $v = $values([
            ['present' => true, 'title' => 'السيد/', 'name' => 'مندوب المدعي', 'party_id' => $claimant->party_id, 'capacity' => 'المدعي'],
            ['present' => false, 'title' => 'السادة/', 'name' => 'مندوب النور', 'party_id' => $defendant->party_id, 'capacity' => 'المدعى عليه الأول'],
            ['present' => false, 'title' => '', 'name' => 'مندوب الأمل', 'party_id' => $second->party_id],
            ['present' => false, 'title' => 'الأستاذ/', 'name' => 'محامي النور', 'party_id' => $lawyer->party_id, 'represents' => $defendant->party_id],
        ]);
        $this->assertSame('السادة/ شركة النور (المدعى عليه الأول)، مؤسسة الأمل ('.Type::sideLabel($matter->type, 'defendant').')', $v['minutes.absentees.parties']);
        $this->assertSame('2', $v['minutes.absentees.parties.count']);
        // Every absent person by side still counts the lawyer.
        $this->assertSame('3', $v['minutes.absentees.defendant.count']);

        // The lawyer came for the first defendant: it is not absent; the second still is.
        $v = $values([
            ['present' => true, 'title' => 'السيد/', 'name' => 'مندوب المدعي', 'party_id' => $claimant->party_id],
            ['present' => false, 'title' => 'السادة/', 'name' => 'مندوب النور', 'party_id' => $defendant->party_id],
            ['present' => false, 'title' => '', 'name' => 'مندوب الأمل', 'party_id' => $second->party_id, 'capacity' => 'المدعى عليه الثاني'],
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'محامي النور', 'party_id' => $lawyer->party_id, 'represents' => $defendant->party_id],
        ]);
        $this->assertSame('مؤسسة الأمل (المدعى عليه الثاني)', $v['minutes.absentees.parties']);
        $this->assertSame('1', $v['minutes.absentees.parties.count']);

        // The lawyer there without the line saying for whom: a representative of the first defendant on the matter, so it is not absent either.
        $v = $values([
            ['present' => false, 'title' => 'السادة/', 'name' => 'مندوب النور', 'party_id' => $defendant->party_id],
            ['present' => true, 'title' => 'الأستاذ/', 'name' => 'محامي النور', 'party_id' => $lawyer->party_id],
        ]);
        $this->assertSame(['', '0'], [$v['minutes.absentees.parties'], $v['minutes.absentees.parties.count']]);

        // Everyone there: none.
        $v = $values([
            ['present' => true, 'name' => 'مندوب المدعي', 'party_id' => $claimant->party_id],
            ['present' => true, 'name' => 'مندوب النور', 'party_id' => $defendant->party_id],
            ['present' => true, 'name' => 'مندوب الأمل', 'party_id' => $second->party_id],
        ]);
        $this->assertSame(['', '0'], [$v['minutes.absentees.parties'], $v['minutes.absentees.parties.count']]);
        // In the placeholders list for templates.
        $this->assertArrayHasKey('minutes.absentees.parties', LetterComposer::catalog());
    }
}
