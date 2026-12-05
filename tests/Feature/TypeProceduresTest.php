<?php

namespace Tests\Feature;

use App\Enums\ProcedureDirection;
use App\Enums\ProgressType;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\ProgressRelationManager;
use App\Filament\Mms\Resources\Types\Pages\EditType;
use App\Filament\Mms\Resources\Types\RelationManagers\ProceduresRelationManager;
use App\Models\Matter;
use App\Models\Procedure;
use App\Models\Type;
use App\Models\User;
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
            ->assertSet('mountedActions.0.data.details', 'بتاريخ 04/10/2026، أرسلت الخبرة محضر الاجتماع إلى [الطرف] للتوقيع.')
            // Another date: the wording, untouched, on it.
            ->set('mountedActions.0.data.happened_at', '2026-10-06 09:00:00')
            ->assertSet('mountedActions.0.data.details', 'بتاريخ 06/10/2026، أرسلت الخبرة محضر الاجتماع إلى [الطرف] للتوقيع.')
            ->set('mountedActions.0.data.details', 'بتاريخ 06/10/2026، أرسلت الخبرة محضر الاجتماع إلى المدعى عليه للتوقيع.')
            // Written in: kept as written.
            ->set('mountedActions.0.data.happened_at', '2026-10-07 09:00:00')
            ->assertSet('mountedActions.0.data.details', 'بتاريخ 06/10/2026، أرسلت الخبرة محضر الاجتماع إلى المدعى عليه للتوقيع.')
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
}
