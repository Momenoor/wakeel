<?php

namespace Tests\Feature;

use App\Enums\FeeType;
use App\Filament\Mms\Resources\Incentive\IncentiveCalculations\Pages\ViewIncentiveCalculation;
use App\Models\Fee;
use App\Models\IncentiveAssistantLine;
use App\Models\IncentiveCalculation;
use App\Models\IncentiveExtraRule;
use App\Models\IncentiveLine;
use App\Models\IncentiveReversal;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\MatterTypeIncentiveConfig;
use App\Models\MatterTypeIncentiveTier;
use App\Models\Party;
use App\Models\Setting;
use App\Models\Type;
use App\Models\User;
use App\Services\MMS\IncentiveCalculatorService;
use App\Services\MMS\IncentiveService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * A matter paid in a finalized calculation, its type changed since: calculated again in a draft at its new rate,
 * what was paid before taken back there, so only the difference is settled.
 */
class IncentiveRecalculatePaidMatterTest extends TestCase
{
    use RefreshDatabase;

    private IncentiveCalculatorService $calculator;

    private IncentiveService $service;

    private Type $seven;

    private Type $twenty;

    private Party $assistant;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::clearCache();
        $this->calculator = app(IncentiveCalculatorService::class);
        $this->service = app(IncentiveService::class);
        $this->actingAs(User::factory()->create(['name' => 'Accountant']));
        $this->seven = $this->type('Seven', 7);
        $this->twenty = $this->type('Twenty', 20);
        $this->assistant = Party::factory()->create(['name' => 'Assistant One']);
    }

    private function type(string $name, float $percentage): Type
    {
        $config = MatterTypeIncentiveConfig::create(['name' => $name, 'calculation_type' => 'fixed', 'fixed_percentage' => $percentage, 'assistant_rate' => 100.0]);

        return Type::create(['name' => $name, 'incentive_config_id' => $config->id, 'incentive_trigger_type' => 'final_report_date']);
    }

    /** @return array{Matter, Fee} */
    private function matter(string $number, Type $type, float $amount = 10000): array
    {
        $matter = Matter::create(['number' => $number, 'year' => '2026', 'type_id' => $type->id, 'distributed_at' => '2026-06-01', 'initial_report_at' => '2026-06-10', 'final_report_at' => '2026-06-10']);
        MatterParty::create(['matter_id' => $matter->id, 'party_id' => $this->assistant->id, 'role' => 'expert', 'type' => 'assistant']);

        return [$matter, Fee::create(['matter_id' => $matter->id, 'type' => FeeType::EXPERT_FEE, 'amount' => $amount, 'date' => '2026-06-15', 'status' => 'unpaid'])];
    }

    /** @param  list<Matter>  $matters */
    private function calculation(string $name, array $matters = [], bool $finalize = false): IncentiveCalculation
    {
        $calculation = IncentiveCalculation::create(['name' => $name, 'period_start' => '2026-06-01', 'period_end' => '2026-06-30', 'status' => 'draft']);

        foreach ($matters as $matter) {
            $this->service->forceImportMatter($calculation, $matter->id);
        }

        $this->calculator->calculate($calculation);

        if ($finalize) {
            $this->calculator->finalize($calculation);
        }

        return $calculation;
    }

    private function payable(IncentiveCalculation $calculation): float
    {
        return $this->calculator->payableByParty($calculation->fresh())[$this->assistant->id] ?? 0.0;
    }

    public function test_only_the_difference_is_settled_and_the_paid_calculation_stays(): void
    {
        [$matter] = $this->matter('901', $this->seven);
        $june = $this->calculation('June', [$matter], finalize: true);
        $matter->update(['type_id' => $this->twenty->id]);
        $july = $this->calculation('July');
        // Off for previous periods: the old incentive still goes with the new one.
        $july->update(['apply_previous_adjustments' => false]);

        $this->assertSame(1, $this->service->recalculatePaidMatter($july, $matter->id));
        $this->calculator->calculate($july);
        $this->calculator->calculate($july);

        // 20% of 10,000 less the 7% paid: 1,300, once however often it is run.
        $this->assertSame(1300.0, $this->payable($july));
        $this->assertSame(700.0, $this->payable($june));

        $rows = $this->calculator->getAssistantSummary($july)->sole()['matters'];
        $this->assertEqualsCanonicalizing([2000.0, -700.0], $rows->map(fn (array $row): float => (float) $row['total_amount'])->all());
        $this->assertStringContainsString('«June»', $rows->firstWhere('reversal', true)['description']);
        $this->assertStringContainsString('901/2026', $rows->firstWhere('reversal', true)['description']);

        // Not a second time while it is in a draft.
        $this->expectException(RuntimeException::class);
        $this->service->recalculatePaidMatter($this->calculation('August'), $matter->id);
    }

    public function test_a_lower_rate_is_taken_back_and_it_can_be_calculated_again_after(): void
    {
        [$matter, $fee] = $this->matter('902', $this->twenty);
        $this->calculation('June', [$matter], finalize: true);

        $matter->update(['type_id' => $this->seven->id]);
        $july = $this->calculation('July', [$this->matter('903', $this->twenty)[0]]);
        $this->service->recalculatePaidMatter($july, $matter->id);
        $this->calculator->calculate($july);
        // 2,000 elsewhere, 700 now, less 2,000 paid.
        $this->assertSame(700.0, $this->payable($july));
        $this->calculator->finalize($july);

        // Changed back: what the latest calculation paid is taken back, not June's again.
        $matter->update(['type_id' => $this->twenty->id]);
        $august = $this->calculation('August');
        $this->service->recalculatePaidMatter($august, $matter->id);
        $this->calculator->calculate($august);
        $this->assertSame(1300.0, $this->payable($august));
        $this->calculator->finalize($august);

        // Its fee deleted: the 2,000 it came to in the end, no more.
        $fee->delete();
        $this->assertSame(2000.0, (float) IncentiveReversal::query()->where('reason', IncentiveReversal::DELETED)->sum('amount'));
    }

    public function test_taken_out_of_the_draft_nothing_is_taken_back(): void
    {
        [$matter, $fee] = $this->matter('904', $this->seven);
        $this->calculation('June', [$matter], finalize: true);
        $matter->update(['type_id' => $this->twenty->id]);

        // The draft deleted.
        $draft = $this->calculation('July');
        $this->service->recalculatePaidMatter($draft, $matter->id);
        $this->calculator->calculate($draft);
        $this->assertSame(1, IncentiveReversal::count());
        $draft->delete();
        $this->assertSame(0, IncentiveReversal::count());

        // The matter removed from it.
        $draft = $this->calculation('August');
        $this->service->recalculatePaidMatter($draft, $matter->id);
        $this->calculator->calculate($draft);
        IncentiveLine::where('incentive_calculation_id', $draft->id)->where('matter_id', $matter->id)->delete();
        $this->calculator->calculate($draft);
        $this->assertSame(0, IncentiveReversal::count());

        // Its fee deleted while it is in one: the 700 paid is taken back once, as for any paid fee.
        $this->service->recalculatePaidMatter($draft, $matter->id);
        $this->calculator->calculate($draft);
        $fee->delete();
        $this->assertSame(['700.00', IncentiveReversal::DELETED], [IncentiveReversal::sole()->amount, IncentiveReversal::sole()->reason]);
        $this->assertSame(0, IncentiveLine::where('incentive_calculation_id', $draft->id)->count());
    }

    public function test_a_matter_skipped_when_it_was_finalized_gets_its_whole_incentive(): void
    {
        $type = Type::create(['name' => 'Unlinked', 'incentive_trigger_type' => 'final_report_date']);
        [$matter] = $this->matter('905', $type);
        // As one finalized before it was refused.
        $june = $this->calculation('June', [$matter]);
        $june->update(['status' => 'finalized', 'finalized_at' => now()]);
        $this->assertSame(0.0, $this->payable($june));

        $july = $this->calculation('July');

        try {
            $this->service->recalculatePaidMatter($july, $matter->id);
            $this->fail('A type with no rule was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not linked', $e->getMessage());
        }

        $type->update(['incentive_config_id' => $this->twenty->incentive_config_id]);
        $this->service->recalculatePaidMatter($july, $matter->id);
        $this->calculator->calculate($july);
        $this->assertSame(2000.0, $this->payable($july));
        $this->assertSame(0, IncentiveReversal::count());
    }

    public function test_its_month_is_not_counted_again_and_its_bonus_percentage_is_kept(): void
    {
        $tiered = function (string $name, float $percentage): Type {
            $config = MatterTypeIncentiveConfig::create(['name' => $name, 'calculation_type' => 'tiered', 'assistant_rate' => 100.0]);
            foreach (['easy', 'medium', 'hard'] as $difficulty) {
                MatterTypeIncentiveTier::create(['config_id' => $config->id, 'difficulty' => $difficulty, 'days_from' => 0, 'days_to' => null, 'percentage' => $percentage]);
            }

            return Type::create(['name' => $name, 'incentive_config_id' => $config->id, 'incentive_trigger_type' => 'final_report_date']);
        };
        $ten = $tiered('Tiered 10', 10);
        IncentiveExtraRule::create(['min_count' => 3, 'max_count' => null, 'extra_percentage' => 5]);

        $matters = array_map(fn (string $number): Matter => $this->matter($number, $ten)[0], ['911', '912', '913']);
        $june = $this->calculation('June', $matters, finalize: true);
        // Three in the month: 1,000 and 5% each.
        $this->assertSame(3150.0, $this->payable($june));

        $matters[0]->update(['type_id' => $tiered('Tiered 20', 20)->id]);
        $july = $this->calculation('July');
        $this->service->recalculatePaidMatter($july, $matters[0]->id);
        $this->calculator->calculate($july);

        // 2,000 and its 5%, less the 1,050 paid: no below-minimum penalty for being alone here.
        $this->assertSame(1050.0, $this->payable($july));
        $share = IncentiveAssistantLine::query()->whereNull('incentive_reversal_id')->latest('id')->first();
        $this->assertSame(['5.00', '100.00', '0.00'], [$share->extra_percentage, $share->extra_amount, $share->minimum_penalty_amount]);
    }

    public function test_the_action_settles_it_from_the_calculations_page(): void
    {
        Gate::before(fn () => true);
        Filament::setCurrentPanel(Filament::getPanel('mms'));
        [$matter] = $this->matter('906', $this->seven);
        $this->calculation('June', [$matter], finalize: true);
        $matter->update(['type_id' => $this->twenty->id]);
        $july = $this->calculation('July');

        Livewire::test(ViewIncentiveCalculation::class, ['record' => $july->id])
            ->callAction('recalculatePaidMatter', data: ['matter_id' => $matter->id])
            ->assertHasNoFormErrors()
            ->assertNotified(__('Matter Calculated Again'));

        $this->assertSame(1300.0, $this->payable($july));
    }
}
