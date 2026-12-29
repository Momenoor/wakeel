<?php

namespace Tests\Feature;

use App\Enums\FeeType;
use App\Filament\Mms\Resources\Incentive\IncentiveCalculations\Pages\ViewIncentiveCalculation;
use App\Models\Fee;
use App\Models\IncentiveCalculation;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\MatterTypeIncentiveConfig;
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
 * A matter whose type has no incentive rule is skipped by the run: it is named, and the calculation is not
 * finalized with it — its fees would be locked with nothing paid on them.
 */
class IncentiveSkippedMattersTest extends TestCase
{
    use RefreshDatabase;

    private IncentiveCalculatorService $calculator;

    private MatterTypeIncentiveConfig $config;

    private Type $unlinked;

    private IncentiveCalculation $calculation;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::clearCache();
        Gate::before(fn () => true);
        Filament::setCurrentPanel(Filament::getPanel('mms'));
        $this->actingAs(User::factory()->create());
        $this->calculator = app(IncentiveCalculatorService::class);

        $this->config = MatterTypeIncentiveConfig::create(['name' => 'Fixed 20', 'calculation_type' => 'fixed', 'fixed_percentage' => 20.0, 'assistant_rate' => 100.0]);
        $linked = Type::create(['name' => 'Linked', 'incentive_config_id' => $this->config->id, 'incentive_trigger_type' => 'final_report_date']);
        $this->unlinked = Type::create(['name' => 'New Type', 'incentive_trigger_type' => 'final_report_date']);
        $assistant = Party::factory()->create();
        $this->calculation = IncentiveCalculation::create(['name' => 'June', 'period_start' => '2026-06-01', 'period_end' => '2026-06-30', 'status' => 'draft']);

        foreach (['801' => $linked, '802' => $this->unlinked] as $number => $type) {
            $matter = Matter::create(['number' => (string) $number, 'year' => '2026', 'type_id' => $type->id]);
            MatterParty::create(['matter_id' => $matter->id, 'party_id' => $assistant->id, 'role' => 'expert', 'type' => 'assistant']);
            Fee::create(['matter_id' => $matter->id, 'type' => FeeType::EXPERT_FEE, 'amount' => 10000, 'date' => '2026-06-15', 'status' => 'unpaid']);
            app(IncentiveService::class)->forceImportMatter($this->calculation, $matter->id);
        }
    }

    private function page()
    {
        return Livewire::test(ViewIncentiveCalculation::class, ['record' => $this->calculation->id]);
    }

    public function test_the_run_names_the_skipped_matter_and_finalizing_is_refused_until_its_type_is_linked(): void
    {
        $this->page()->callAction('calculate')->assertNotified(__('Matters Skipped'));

        $label = $this->calculation->uncalculatedMattersLabel();
        $this->assertStringContainsString('802/2026', $label);
        $this->assertStringContainsString('New Type', $label);
        $this->assertStringNotContainsString('801/2026', $label);

        $this->page()->callAction('finalize')->assertNotified(__('Finalization Failed'));
        $this->assertTrue($this->calculation->fresh()->isDraft());

        $this->unlinked->update(['incentive_config_id' => $this->config->id]);
        $this->calculator->calculate($this->calculation);
        $this->assertNull($this->calculation->uncalculatedMattersLabel());

        // Its type's link taken off after a run: skipped again, nothing of that run left on it.
        $this->unlinked->update(['incentive_config_id' => null]);
        $this->calculator->calculate($this->calculation);
        $this->assertSame('0.00', $this->calculation->uncalculatedLines()->sole()->net_amount);

        $this->unlinked->update(['incentive_config_id' => $this->config->id]);
        $this->calculator->calculate($this->calculation);
        $this->page()->callAction('finalize')->assertNotified(__('Calculation Finalized'));
        $this->assertTrue($this->calculation->fresh()->isFinalized());
    }

    public function test_skipped_matters_can_be_removed_and_the_rest_finalized(): void
    {
        $this->calculator->calculate($this->calculation);
        $this->page()->callAction('removeSkippedMatters');
        $this->assertSame(1, $this->calculation->lines()->count());

        $this->page()->assertActionHidden('removeSkippedMatters');
        $this->calculator->finalize($this->calculation);
        $this->assertTrue($this->calculation->fresh()->isFinalized());
    }

    public function test_a_matter_imported_and_not_run_yet_is_not_finalized(): void
    {
        $this->unlinked->update(['incentive_config_id' => $this->config->id]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not calculated yet');
        $this->calculator->finalize($this->calculation);
    }
}
