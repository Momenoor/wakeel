<?php

namespace Tests\Feature;

use App\Enums\ProcedureDirection;
use App\Enums\ProgressType;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\ProgressRelationManager;
use App\Filament\Mms\Resources\Types\Pages\EditType;
use App\Filament\Mms\Resources\Types\RelationManagers\ProceduresRelationManager;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterEmail;
use App\Models\MatterLetter;
use App\Models\MatterMinutes;
use App\Models\Procedure;
use App\Models\Type;
use App\Models\User;
use App\Services\MMS\Letters\LetterIssuer;
use App\Services\MMS\MatterProgressRecorder;
use App\Services\MMS\ProcedureLinker;
use App\Support\ScreenPermissions;
use Carbon\Carbon;
use Database\Seeders\AccountingExpertiseProceduresSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A matter type's procedures — the accounting expertise ones from the office's procedures file — linked to the types
 * they are for and offered when a step is added to a matter's progress: its name, type and wording filled from it.
 */
class TypeProceduresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create()->assignRole(
            Role::firstOrCreate(['name' => config('filament-shield.super_admin.name', 'super_admin'), 'guard_name' => 'web'])
        ));
        Filament::setCurrentPanel('admin');
    }

    public function test_the_accounting_expertise_procedures_go_to_the_accounting_types_only_once(): void
    {
        $commercial = Type::factory()->create(['name' => 'تجاري كلي']);
        $labour = Type::factory()->create(['name' => 'عمالي جزئي']);
        $insolvency = Type::factory()->create(['name' => 'إعسار']);
        $liquidation = Type::factory()->create(['name' => 'تصفية']);
        $consultancy = Type::factory()->create(['name' => 'خبرة استشارية']);

        $this->assertSame(20, AccountingExpertiseProceduresSeeder::load());
        // Again: the same procedures, none twice.
        AccountingExpertiseProceduresSeeder::load();

        $this->assertSame(20, Procedure::count());
        $this->assertSame(20, $commercial->procedures()->count());
        $this->assertSame(20, $labour->procedures()->count());
        $this->assertSame(0, $insolvency->procedures()->count());
        $this->assertSame(0, $liquidation->procedures()->count());
        $this->assertSame(0, $consultancy->procedures()->count());

        // In the file's order, by its three sections.
        $procedures = Procedure::forType($commercial);
        $this->assertSame('استلام التكليف', $procedures->first()->name);
        $this->assertSame('عدم ورود تعقيب', $procedures->last()->name);
        $this->assertSame(ProcedureDirection::CONFIRMATION, $procedures->last()->direction);
        $this->assertSame([
            AccountingExpertiseProceduresSeeder::MEETINGS,
            AccountingExpertiseProceduresSeeder::DOCUMENTS,
            AccountingExpertiseProceduresSeeder::REPORT,
        ], array_keys(Procedure::optionsFor($commercial)));
        $this->assertSame('بحث تعقيب الأطراف على النتيجة المبدئية للتقرير', $procedures->last()->report_clause);
        $this->assertSame([], Procedure::optionsFor($insolvency));
    }

    public function test_the_wording_opens_with_the_steps_date_and_keeps_the_rest_to_fill_in(): void
    {
        $procedure = new Procedure(['wording' => 'بتاريخ [التاريخ]، قررت المحكمة توسيع نطاق المأمورية. وبتاريخ [التاريخ]، طلبت الخبرة [المطلوب].']);

        $this->assertSame(
            'بتاريخ 04/10/2026، قررت المحكمة توسيع نطاق المأمورية. وبتاريخ [التاريخ]، طلبت الخبرة [المطلوب].',
            $procedure->wordingOn(Carbon::parse('2026-10-04 11:00')),
        );
        // One that does not open with a date is left as it is.
        $this->assertSame('حتى [تاريخ التحقق]، لم يرد للخبرة تعقيب.', (new Procedure(['wording' => 'حتى [تاريخ التحقق]، لم يرد للخبرة تعقيب.']))->wordingOn(now()));
    }

    public function test_a_progress_step_is_added_as_one_of_the_matter_types_procedures(): void
    {
        $type = Type::factory()->create(['name' => 'تجاري كلي']);
        AccountingExpertiseProceduresSeeder::load();
        $matter = Matter::factory()->create(['type_id' => $type->id]);
        $procedure = Procedure::where('name', 'إرسال المحضر')->sole();

        Livewire::test(ProgressRelationManager::class, ['ownerRecord' => $matter, 'pageClass' => ViewMatter::class])
            ->mountAction(TestAction::make('create')->table())
            ->set('mountedActions.0.data.happened_at', '2026-10-04 11:00:00')
            ->set('mountedActions.0.data.procedure_id', $procedure->id)
            ->assertSet('mountedActions.0.data.title', 'إرسال المحضر')
            ->assertSet('mountedActions.0.data.type', ProgressType::MINUTES_SENT->value)
            ->assertSet('mountedActions.0.data.wording', 'بتاريخ 04/10/2026، أرسلت الخبرة محضر الاجتماع إلى [الطرف] للتوقيع.')
            // Another date: the wording, untouched, on it.
            ->set('mountedActions.0.data.happened_at', '2026-10-06 09:00:00')
            ->assertSet('mountedActions.0.data.wording', 'بتاريخ 06/10/2026، أرسلت الخبرة محضر الاجتماع إلى [الطرف] للتوقيع.')
            ->set('mountedActions.0.data.wording', 'بتاريخ 06/10/2026، أرسلت الخبرة محضر الاجتماع إلى المدعى عليه للتوقيع.')
            // Written in: kept as written.
            ->set('mountedActions.0.data.happened_at', '2026-10-07 09:00:00')
            ->assertSet('mountedActions.0.data.wording', 'بتاريخ 06/10/2026، أرسلت الخبرة محضر الاجتماع إلى المدعى عليه للتوقيع.')
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $step = $matter->progress()->sole();
        $this->assertTrue($step->procedure->is($procedure));
        $this->assertSame(ProgressType::MINUTES_SENT, $step->type);
        $this->assertSame('إرسال المحضر', $step->title);
    }

    public function test_a_type_without_procedures_adds_steps_as_before(): void
    {
        $matter = Matter::factory()->create(['type_id' => Type::factory()->create(['name' => 'إعسار'])->id]);

        Livewire::test(ProgressRelationManager::class, ['ownerRecord' => $matter, 'pageClass' => ViewMatter::class])
            ->mountAction(TestAction::make('create')->table())
            ->assertFormFieldHidden('procedure_id', 'mountedActionSchema0')
            ->set('mountedActions.0.data.type', ProgressType::SESSION->value)
            ->set('mountedActions.0.data.happened_at', '2026-10-04 11:00:00')
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertNull($matter->progress()->sole()->procedure_id);
    }

    public function test_a_types_procedures_are_kept_on_its_procedures_tab(): void
    {
        $type = Type::factory()->create(['name' => 'تجاري كلي']);
        $other = Type::factory()->create(['name' => 'عمالي']);
        AccountingExpertiseProceduresSeeder::load();
        $procedure = Procedure::where('name', 'استلام التكليف')->sole();

        $this->assertContains(ScreenPermissions::TYPE_PROCEDURES, ScreenPermissions::all());

        Livewire::test(ProceduresRelationManager::class, ['ownerRecord' => $type, 'pageClass' => EditType::class])
            ->assertCanSeeTableRecords([$procedure])
            ->assertTableColumnStateSet('shared_with', 'عمالي', $procedure)
            ->callAction(TestAction::make('create')->table(), [
                'section' => AccountingExpertiseProceduresSeeder::REPORT,
                'name' => 'إيداع التقرير النهائي',
                'direction' => ProcedureDirection::OUTGOING->value,
                'progress_type' => ProgressType::FINAL_REPORT->value,
                'wording' => 'بتاريخ [التاريخ]، أودعت الخبرة تقريرها النهائي.',
            ])
            ->assertHasNoFormErrors();

        $new = Procedure::where('name', 'إيداع التقرير النهائي')->sole();
        $this->assertTrue($type->procedures()->whereKey($new->id)->exists());
        $this->assertFalse($other->procedures()->whereKey($new->id)->exists());
        $this->assertSame(ProgressType::FINAL_REPORT, $new->progress_type);

        // Merged into another type, its procedures go with it.
        $empty = Type::factory()->create(['name' => 'تجاري جزئي']);
        $empty->procedures()->detach();
        $type->mergeInto($empty);
        $this->assertSame(21, $empty->procedures()->count());
    }

    private function letter(Matter $matter, string $name): MatterLetter
    {
        Letterhead::query()->exists() || Letterhead::create(['name' => 'Main', 'is_default' => true, 'elements' => Letterhead::defaultElements()]);
        $template = LetterTemplate::create(['name' => $name, 'slug' => 'n-'.uniqid(), 'locale' => 'ar', 'category' => 'letter', 'subject' => $name, 'body' => '<p>{{recipients}}</p>']);

        return app(LetterIssuer::class)->issue($template, $matter, [['name' => 'منى أحمد', 'role' => 'المدعي', 'emails' => ['mona@example.com']]], [], now(), userId: auth()->id());
    }

    public function test_the_steps_wakeel_records_are_put_down_as_the_procedure_they_are(): void
    {
        $type = Type::factory()->create(['name' => 'تجاري كلي']);
        AccountingExpertiseProceduresSeeder::load();
        $matter = Matter::factory()->create(['type_id' => $type->id]);
        $procedure = fn (string $name): Procedure => Procedure::where('name', $name)->sole();

        $this->assertSame(ProgressType::MEETING_HELD, $procedure('عقد اجتماع الخبرة')->system_step);
        $this->assertSame(ProgressType::LETTER_SENT, $procedure('إخطار بالانتقال والمعاينة')->system_step);

        // A meeting held, its minutes sent, the initial report: each its procedure.
        $minutes = MatterMinutes::create(['matter_id' => $matter->id, 'number' => 1, 'meeting_at' => '2026-10-01 10:00:00', 'status' => MatterMinutes::FINAL, 'attendees' => []]);
        MatterProgressRecorder::meetingHeld($minutes);
        MatterProgressRecorder::minutesSent($minutes, ['منى أحمد']);
        $matter->forceFill(['initial_report_at' => '2026-11-01'])->save();
        MatterProgressRecorder::reports($matter);

        $linked = fn (ProgressType $type): ?string => $matter->progress()->where('type', $type)->first()?->procedure?->name;
        $this->assertSame('عقد اجتماع الخبرة', $linked(ProgressType::MEETING_HELD));
        $this->assertSame('إرسال المحضر', $linked(ProgressType::MINUTES_SENT));
        $this->assertSame('إرسال التقرير المبدئي', $linked(ProgressType::INITIAL_REPORT));

        // A letter sent: four notices could be it — none until each is limited to its templates.
        $visit = $this->letter($matter, 'إشعار انتقال');
        MatterProgressRecorder::letterSent($visit, ['منى أحمد']);
        $step = $matter->progress()->where('type', ProgressType::LETTER_SENT)->sole();
        $this->assertNull($step->procedure_id);

        // Limited on the type's Procedures tab: the step there was is linked now, and the next ones as they are sent.
        $notice = $this->letter($matter, 'إشعار جلسة خبرة');
        Livewire::test(ProceduresRelationManager::class, ['ownerRecord' => $type, 'pageClass' => EditType::class])
            ->callAction(TestAction::make('edit')->table($procedure('إخطار بالانتقال والمعاينة')), [
                'system_step' => ProgressType::LETTER_SENT->value,
                'letter_templates' => [(string) $visit->letter_template_id],
            ])
            ->assertHasNoFormErrors();
        $this->assertSame('إخطار بالانتقال والمعاينة', $step->fresh()->procedure->name);

        $procedure('إخطار مباشرة المأمورية')->update(['letter_templates' => [$notice->letter_template_id]]);
        MatterProgressRecorder::letterSent($notice, ['منى أحمد']);
        $this->assertSame('إخطار مباشرة المأمورية', $matter->progress()->where('source_id', $notice->id)->where('type', ProgressType::LETTER_SENT)->sole()->procedure->name);

        // One put down by hand as another stays as it is.
        $step->update(['procedure_id' => $procedure('اجتماع إضافي')->id]);
        ProcedureLinker::linkAll();
        $this->assertSame('اجتماع إضافي', $step->fresh()->procedure->name);

        // The matter's procedures: done, and when, or still to do.
        $checklist = ProcedureLinker::checklist($matter->fresh());
        $this->assertCount(20, $checklist);
        $this->assertSame(1, $checklist->firstWhere('procedure.name', 'عقد اجتماع الخبرة')['steps']->count());
        $this->assertTrue($checklist->firstWhere('procedure.name', 'استلام التكليف')['steps']->isEmpty());

        // The Progress tab: All — every step — and Procedures: the list, done or not, and the steps done as them.
        $matter->progress()->create(['type' => ProgressType::SESSION, 'title' => 'جلسة', 'happened_at' => '2026-10-02 09:00:00']);
        $all = $matter->progress()->get();
        $asProcedures = $all->whereNotNull('procedure_id');
        $this->assertGreaterThan($asProcedures->count(), $all->count());
        $this->assertNotEmpty($all->whereNull('procedure_id'));

        Livewire::test(ProgressRelationManager::class, ['ownerRecord' => $matter, 'pageClass' => ViewMatter::class])
            ->assertSet('activeTab', ProgressRelationManager::ALL_TAB)
            ->assertCanSeeTableRecords($all)
            ->assertDontSee(__(':done of :total procedures done', ['done' => 5, 'total' => 20]))
            ->set('activeTab', ProgressRelationManager::PROCEDURES_TAB)
            ->assertCanSeeTableRecords($asProcedures)
            ->assertCanNotSeeTableRecords($all->whereNull('procedure_id'))
            ->assertSee('استلام التكليف')
            ->assertSee(__(':done of :total procedures done', ['done' => 5, 'total' => 20]));
    }

    public function test_a_meeting_held_has_its_wording_with_who_attended_and_who_did_not(): void
    {
        $type = Type::factory()->create(['name' => 'تجاري كلي']);
        AccountingExpertiseProceduresSeeder::load();
        $matter = Matter::factory()->create(['type_id' => $type->id]);
        $minutes = MatterMinutes::create(['matter_id' => $matter->id, 'number' => 1, 'meeting_at' => '2026-10-01 10:00:00', 'status' => MatterMinutes::FINAL, 'attendees' => [
            ['present' => true, 'name' => 'محمد علي', 'capacity' => 'وكيل المدعي'],
            ['present' => false, 'name' => 'شركة النور', 'capacity' => 'المدعى عليها'],
        ]]);

        MatterProgressRecorder::meetingHeld($minutes);

        $this->assertSame(
            'بتاريخ 01/10/2026، عقدت الخبرة اجتماعها عبر الاتصال المرئي، بحضور وكيل المدعي (محمد علي). ولم يحضر من ينوب عن المدعى عليها (شركة النور). وقررت الخبرة [الإجراء والأجل].',
            $matter->progress()->sole()->wording,
        );
    }

    public function test_an_email_come_in_has_its_wording_with_who_sent_it_and_what_came(): void
    {
        $type = Type::factory()->create(['name' => 'تجاري كلي']);
        AccountingExpertiseProceduresSeeder::load();
        $matter = Matter::factory()->create(['type_id' => $type->id]);
        // The only procedure done by an email come in: a party's completion.
        Procedure::where('name', 'ورود الاستكمال')->sole()->update(['system_step' => ProgressType::EMAIL_RECEIVED]);
        $email = MatterEmail::create(['matter_id' => $matter->id, 'direction' => 'in', 'sender_key' => 'iflas', 'subject' => 'المستندات', 'from' => 'وكيل المدعي <agent@law.ae>', 'files' => ['كشف حساب.pdf', 'عقد.pdf'], 'at' => '2026-10-03 12:00:00']);

        MatterProgressRecorder::emailReceived($email);

        $this->assertSame(
            'بتاريخ 03/10/2026، ورد للخبرة كشف حساب.pdf، عقد.pdf. وحتى [تاريخ التحقق]، لم يرد [المطلوب المتبقي].',
            $matter->progress()->sole()->wording,
        );
    }

    public function test_the_steps_there_were_are_linked_once_their_procedures_say_so(): void
    {
        $type = Type::factory()->create(['name' => 'تجاري كلي']);
        $matter = Matter::factory()->create(['type_id' => $type->id]);
        $minutes = MatterMinutes::create(['matter_id' => $matter->id, 'number' => 1, 'meeting_at' => '2026-10-01 10:00:00', 'status' => MatterMinutes::FINAL, 'attendees' => []]);
        // Recorded before the type had procedures.
        MatterProgressRecorder::meetingHeld($minutes);
        $this->assertNull($matter->progress()->sole()->procedure_id);

        AccountingExpertiseProceduresSeeder::load();
        $this->assertSame(1, ProcedureLinker::linkAll());
        $this->assertSame('عقد اجتماع الخبرة', $matter->progress()->sole()->procedure->name);
    }

    public function test_a_notice_sent_has_its_wording_with_the_meeting_and_what_it_asks_for_from_the_letter(): void
    {
        $type = Type::factory()->create(['name' => 'تجاري كلي']);
        AccountingExpertiseProceduresSeeder::load();
        $matter = Matter::factory()->create(['type_id' => $type->id]);
        Letterhead::create(['name' => 'Main', 'is_default' => true, 'elements' => Letterhead::defaultElements()]);
        $template = LetterTemplate::create([
            'name' => 'إشعار جلسة خبرة', 'slug' => 'meeting-notice', 'locale' => 'ar', 'category' => 'letter', 'subject' => 'إشعار جلسة خبرة', 'body' => '<p>{{recipients}}</p>',
            'inputs' => [
                ['key' => 'meeting_date', 'label' => 'تاريخ الاجتماع', 'type' => 'date'],
                ['key' => 'meeting_time', 'label' => 'وقت الاجتماع', 'type' => 'time'],
                ['key' => 'documents', 'label' => 'المستندات المطلوبة', 'type' => 'items'],
            ],
        ]);
        Procedure::where('name', 'إخطار مباشرة المأمورية')->sole()->update(['letter_templates' => [$template->id]]);

        $letter = app(LetterIssuer::class)->issue($template, $matter, [
            ['name' => 'منى أحمد', 'role' => 'المدعي', 'emails' => ['mona@example.com']],
            ['name' => 'شركة النور', 'role' => 'المدعى عليها', 'emails' => ['info@noor.ae']],
        ], ['meeting_date' => '2026-12-10', 'meeting_time' => '10:00', 'documents' => ['كشوف الحساب البنكية', 'العقود المبرمة']], now(), userId: auth()->id());
        MatterProgressRecorder::letterSent($letter, ['منى أحمد', 'شركة النور'], at: Carbon::parse('2026-12-05 09:00'));

        $step = $matter->progress()->where('type', ProgressType::LETTER_SENT)->sole();
        $this->assertSame('إخطار مباشرة المأمورية', $step->procedure->name);
        $this->assertSame(
            'بتاريخ 05/12/2026، أخطرت الخبرة المدعي (منى أحمد)، المدعى عليها (شركة النور) بموعد الاجتماع المحدد بتاريخ 10/12/2026 الساعة 10:00 عبر الاتصال المرئي، وطلبت تقديم كشوف الحساب البنكية، العقود المبرمة.',
            $step->wording,
        );

        // Changed by hand, it stays: the step recorded again keeps it.
        $step->update(['wording' => 'نص معدل']);
        ProcedureLinker::link($step->fresh());
        $this->assertSame('نص معدل', $step->fresh()->wording);
    }
}
