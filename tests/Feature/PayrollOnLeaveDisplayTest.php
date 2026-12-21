<?php

namespace Tests\Feature;

use App\Enums\PayrollRunStatus;
use App\Enums\SalaryComponent;
use App\Filament\Mms\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Mms\Resources\PayrollRuns\RelationManagers\PayslipsRelationManager;
use App\Models\EmployeeProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\Party;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Setting;
use App\Models\User;
use App\Services\MMS\PayrollService;
use App\Services\MMS\SalaryAuthorizationFormService;
use Database\Seeders\PayrollModulePermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An employee with nothing to be paid this month reads ON LEAVE, in bold
 * capitals, instead of a 0.00 net pay — in the payslips table and on the
 * bank's printed salary form — while the totals still add every figure.
 */
class PayrollOnLeaveDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::clearCache();

        $superAdminRole = config('filament-shield.super_admin.name', 'super_admin');
        Role::firstOrCreate(['name' => $superAdminRole, 'guard_name' => 'web']);
        $this->seed(PayrollModulePermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole($superAdminRole);
        $this->actingAs($admin);

        Filament::setCurrentPanel(Filament::getPanel('mms'));
    }

    private function employee(string $name, float $basic): Party
    {
        $party = Party::factory()->employee()->create(['name' => $name]);

        EmployeeProfile::create(['party_id' => $party->id, 'date_of_joining' => '2020-01-01']);

        EmployeeSalaryComponent::create([
            'party_id' => $party->id,
            'component' => SalaryComponent::BASIC->value,
            'amount' => $basic,
            'effective_from' => '2020-01-01',
        ]);

        return $party->fresh();
    }

    /**
     * A run with one employee paid 6,000 and one with nothing to be paid.
     *
     * @return array{0: PayrollRun, 1: Payslip, 2: Payslip}
     */
    private function runWithOneOnLeave(): array
    {
        $paid = $this->employee('Paid Employee', 6000);
        $onLeave = $this->employee('Leave Employee', 4000);

        $run = PayrollRun::create(['period' => '2026-06', 'status' => PayrollRunStatus::DRAFT]);
        app(PayrollService::class)->generate($run);

        $onLeaveSlip = $run->payslips()->where('party_id', $onLeave->id)->firstOrFail();
        $onLeaveSlip->update(['net_pay' => 0, 'needs_review' => false]);

        return [$run->fresh(), $run->payslips()->where('party_id', $paid->id)->firstOrFail(), $onLeaveSlip->fresh()];
    }

    public function test_only_a_net_pay_of_exactly_nothing_counts_as_on_leave(): void
    {
        $this->assertTrue(Payslip::isOnLeavePay(0));
        $this->assertTrue(Payslip::isOnLeavePay('0.00'));
        $this->assertTrue(Payslip::isOnLeavePay(0.001));
        $this->assertFalse(Payslip::isOnLeavePay(0.01));
        $this->assertFalse(Payslip::isOnLeavePay(-250));
        $this->assertFalse(Payslip::isOnLeavePay(6000));
        $this->assertFalse(Payslip::isOnLeavePay(null));
    }

    public function test_the_payslips_table_shows_on_leave_in_bold_capitals_and_keeps_the_total(): void
    {
        [$run, $paidSlip, $onLeaveSlip] = $this->runWithOneOnLeave();

        Livewire::test(PayslipsRelationManager::class, [
            'ownerRecord' => $run,
            'pageClass' => ViewPayrollRun::class,
        ])
            ->assertCanSeeTableRecords([$paidSlip, $onLeaveSlip])
            ->assertTableColumnFormattedStateSet('net_pay', '<strong>ON LEAVE</strong>', $onLeaveSlip)
            ->assertTableColumnFormattedStateNotSet('net_pay', '<strong>ON LEAVE</strong>', $paidSlip)
            ->assertSeeHtml('<strong>ON LEAVE</strong>')
            // The Net Pay total: the paid employee's 6,000 plus the 0 behind ON LEAVE.
            ->assertSeeInOrder([__('Total'), '6,000.00']);

        $this->assertSame(0.0, (float) $onLeaveSlip->net_pay);
        $this->assertEquals(6000, $run->payslips()->sum('net_pay'));
    }

    public function test_the_printed_salary_form_shows_on_leave_in_bold_and_keeps_the_total(): void
    {
        [$run] = $this->runWithOneOnLeave();

        $form = app(SalaryAuthorizationFormService::class)->forRun($run);
        $this->assertSame(6000.0, $form['total_salary']);

        $this->get(route('payroll.run.salary-authorization-form.print', $run))
            ->assertSuccessful()
            ->assertSeeHtml('<strong>ON LEAVE</strong>')
            ->assertSeeInOrder(['Leave Employee', 'ON LEAVE', 'Total Salary', '6,000.00'], false);
    }
}
