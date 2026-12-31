<?php

namespace Tests\Feature;

use App\Enums\LoanKind;
use App\Enums\PayrollRunStatus;
use App\Filament\Mms\Resources\EmployeeLoans\Pages\CreateEmployeeLoan;
use App\Filament\Mms\Resources\PayrollRuns\Pages\CreatePayrollRun;
use App\Filament\Pms\Widgets\PmsRevenueChartWidget;
use App\Models\EmployeeLoan;
use App\Models\Party;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\MMS\LoanScheduleService;
use App\Services\MMS\SalaryAuthorizationFormService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * On the 29th, 30th and 31st, a month is still the month it says: one with fewer days does not become the next.
 */
class EndOfMonthDatesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function lastDays(): array
    {
        return [
            'the 29th' => ['2027-03-29 10:00:00'],
            'the 30th' => ['2027-03-30 10:00:00'],
            'the 31st' => ['2027-03-31 10:00:00'],
            'the 31st of December' => ['2026-12-31 10:00:00'],
        ];
    }

    #[DataProvider('lastDays')]
    public function test_a_loan_starts_in_its_month_and_a_delay_moves_it_one_month(string $today): void
    {
        Carbon::setTestNow($today);
        $service = app(LoanScheduleService::class);

        foreach (['2027-02' => '2027-03', '2027-06' => '2027-07'] as $month => $next) {
            $loan = EmployeeLoan::create([
                'party_id' => Party::factory()->employee()->create()->id,
                'kind' => LoanKind::LOAN,
                'principal' => 1000,
                'months' => 2,
                'starts_on' => $month.'-01',
            ]);
            $service->generateFor($loan);
            $this->assertSame([$month, $next], $loan->installments()->orderBy('seq')->pluck('due_period')->all());

            $service->postpone($loan->installments()->where('seq', 1)->sole());
            $this->assertSame($next, $loan->installments()->where('seq', 1)->value('due_period'));
        }
    }

    #[DataProvider('lastDays')]
    public function test_the_salary_form_names_the_month_of_its_run(string $today): void
    {
        Carbon::setTestNow($today);
        $run = PayrollRun::create(['period' => '2027-02', 'status' => PayrollRunStatus::DRAFT]);

        $this->assertSame('February/2027', app(SalaryAuthorizationFormService::class)->forRun($run)['period']);
    }

    public function test_the_forms_offer_the_month_before_and_the_month_after(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel('mms');

        Carbon::setTestNow('2027-03-31 10:00:00');
        Livewire::test(CreatePayrollRun::class)->assertSchemaStateSet(['period' => '2027-02']);

        Carbon::setTestNow('2027-01-31 10:00:00');
        Livewire::test(CreateEmployeeLoan::class)
            ->tap(fn ($page) => $this->assertStringStartsWith('2027-02-01', (string) $page->get('data.starts_on')));
    }

    public function test_the_revenue_chart_has_each_of_the_last_twelve_months_once(): void
    {
        Carbon::setTestNow('2026-12-31 10:00:00');

        $labels = (new ReflectionMethod(PmsRevenueChartWidget::class, 'getData'))->invoke(app(PmsRevenueChartWidget::class))['labels'];

        $this->assertSame(['Jan 2026', 'Feb 2026', 'Mar 2026', 'Apr 2026', 'May 2026', 'Jun 2026', 'Jul 2026', 'Aug 2026', 'Sep 2026', 'Oct 2026', 'Nov 2026', 'Dec 2026'], $labels);
    }
}
