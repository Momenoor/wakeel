<?php

namespace Tests\Feature;

use App\Enums\JournalVoucherKind;
use App\Enums\LoanKind;
use App\Enums\PayrollRunStatus;
use App\Enums\SalaryComponent;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Pages\Payroll\EndOfServiceGratuityClosingVoucher as GratuityPage;
use App\Filament\Mms\Resources\FixedAssets\Pages\ManageFixedAssets;
use App\Filament\Mms\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Models\BookMonth;
use App\Models\Company;
use App\Models\DepreciationRun;
use App\Models\EmployeeLoan;
use App\Models\EmployeeProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\EosgClosingVoucher;
use App\Models\FixedAsset;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Models\PayrollRun;
use App\Models\Setting;
use App\Services\Accounting\Books;
use App\Services\Accounting\FixedAssets;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\PayrollBooks;
use App\Services\MMS\LoanScheduleService;
use App\Services\MMS\PayrollRunService;
use App\Services\MMS\PayrollService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Payroll, gratuity and depreciation: their vouchers in the books, posted, taken back and asked for before a month closes. */
class AccountingPayrollAndAssetsTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
    }

    private function employee(?Company $company = null): Party
    {
        $party = Party::factory()->employee()->create();
        EmployeeProfile::create(['party_id' => $party->id, 'date_of_joining' => '2020-01-01', 'company_id' => ($company ?? $this->company)->id]);
        EmployeeSalaryComponent::create(['party_id' => $party->id, 'component' => SalaryComponent::BASIC->value, 'amount' => 6000, 'effective_from' => '2020-01-01']);

        return $party->fresh();
    }

    private function payroll(string $period = '2027-01', PayrollRunStatus $status = PayrollRunStatus::APPROVED): PayrollRun
    {
        $run = PayrollRun::create(['period' => $period, 'status' => PayrollRunStatus::DRAFT, 'company_id' => $this->company->id]);
        app(PayrollService::class)->generate($run);
        $run->forceFill(['status' => $status])->save();

        return $run->fresh();
    }

    private function asset(array $more = []): FixedAsset
    {
        return FixedAsset::create(['company_id' => $this->company->id, 'ledger_account_id' => LedgerAccount::query()->where('code', '1520')->value('id'), 'name' => 'Laptop', 'bought_on' => '2027-01-10', 'in_service_on' => '2027-01-10', 'cost' => 3600, 'life_months' => 36, ...$more]);
    }

    public function test_an_approved_payroll_is_in_the_books_and_paid_from_the_bank(): void
    {
        $employee = $this->employee();
        Setting::set('payroll_bank_fee_amount', 25);
        $loan = EmployeeLoan::create(['party_id' => $employee->id, 'kind' => LoanKind::LOAN, 'principal' => 1000, 'months' => 2, 'starts_on' => '2027-01-01']);
        app(LoanScheduleService::class)->generateFor($loan);
        $run = $this->payroll();
        $books = app(PayrollBooks::class);

        $voucher = $books->post($run, $this->keeper);
        $this->assertSame([JournalVoucherKind::PAYROLL, '2027-01-31'], [$voucher->kind, $voucher->date->toDateString()]);
        $this->assertSame([6000.0, 25.0, -500.0, -5525.0], [$this->balance('salaries'), $this->balance('salary_transfer_fees'), $this->balance('staff_loans', $employee->id), $this->balance('net_salary_payable')]);
        $this->assertRefused(fn () => $books->post($run, $this->keeper), __('This payroll is in the books already.'));
        $this->assertRefused(fn () => app(JournalVouchers::class)->reverse($voucher, $this->manager, now(), 'x'));

        $bank = $this->bank('1190');
        $this->assertRefused(fn () => $books->pay($run, $bank, now(), $this->keeper));
        $run->forceFill(['status' => PayrollRunStatus::DISBURSED])->save();
        $this->assertRefused(fn () => $books->pay($run, $this->bank('1191', 'USD'), now(), $this->keeper));
        $books->pay($run, $bank, Carbon::parse('2027-02-01'), $this->keeper);
        $this->assertSame([0.0, -5525.0], [$this->balance('net_salary_payable'), $this->balance($bank->id)]);
        $this->assertRefused(fn () => $books->pay($run, $bank, now(), $this->keeper));
    }

    public function test_a_payroll_returned_to_draft_leaves_the_books(): void
    {
        $this->employee();
        $run = $this->payroll();
        app(PayrollBooks::class)->post($run, $this->keeper);
        app(PayrollRunService::class)->returnToDraft($run);

        $this->assertSame([0.0, 0.0], [$this->balance('salaries'), $this->balance('net_salary_payable')]);
        $this->assertNull(app(PayrollBooks::class)->voucherOf($run));
        $run->forceFill(['status' => PayrollRunStatus::APPROVED])->save();
        app(PayrollBooks::class)->post($run, $this->keeper);
        $this->assertSame(6000.0, $this->balance('salaries'));
    }

    public function test_a_month_waits_for_its_payroll(): void
    {
        $this->employee();
        $run = $this->payroll();
        $this->assertRefused(fn () => app(Books::class)->closeNext($this->company, $this->keeper), '2027-01');
        app(PayrollBooks::class)->post($run, $this->keeper);
        $this->assertSame('2027-01', app(Books::class)->closeNext($this->company, $this->keeper)->month);

        // Of before the books, or of a company without them: not theirs.
        $this->assertFalse(app(PayrollBooks::class)->concerns(PayrollRun::create(['period' => '2026-12', 'company_id' => $this->company->id])));
        $this->assertRefused(fn () => app(PayrollBooks::class)->post(PayrollRun::create(['period' => '2027-02']), $this->keeper));
    }

    public function test_the_payroll_page_posts_and_pays(): void
    {
        $this->employee();
        $run = $this->payroll(status: PayrollRunStatus::FINANCE_APPROVAL);
        $this->actingAs($this->userWith('ViewAny:PayrollRun', 'View:PayrollRun', 'FinanceApprove:PayrollRun', 'Disburse:PayrollRun', 'ViewAll:PayrollRun', 'Post:JournalVoucher'));

        Livewire::test(ViewPayrollRun::class, ['record' => $run->id])
            ->callAction('finance_approve')->assertNotified(__('Posted to the books.'))
            ->assertActionHidden('post_to_books')->assertActionHidden('pay_from_bank')
            ->callAction('disburse', ['ledger_account_id' => $this->key('cash'), 'date' => '2027-02-01'])->assertHasNoFormErrors()
            ->assertActionHidden('pay_from_bank');
        $this->assertSame([0.0, -6000.0], [$this->balance('net_salary_payable'), $this->balance('cash')]);

        // Its month was closed when it was approved: told, and the approval stands.
        $this->company->update(['books_start_on' => '2027-01-01']);
        BookMonth::create(['company_id' => $this->company->id, 'month' => '2027-02', 'closed_at' => now()]);
        $late = $this->payroll('2027-02', PayrollRunStatus::FINANCE_APPROVAL);
        Livewire::test(ViewPayrollRun::class, ['record' => $late->id])
            ->callAction('finance_approve')->assertNotified(__('Could not continue'))->assertActionVisible('post_to_books');
        $this->assertSame(PayrollRunStatus::APPROVED, $late->fresh()->status);
    }

    public function test_the_years_gratuity_is_posted_for_each_company(): void
    {
        $other = Company::create(['name' => 'Office Two']);
        [$one, $two] = [$this->employee(), $this->employee($other)];
        Carbon::setTestNow('2028-01-10 10:00:00');
        $save = function (int $year, float $amount) use ($one, $two): void {
            EosgClosingVoucher::query()->where('year', $year)->first()?->delete();
            $voucher = EosgClosingVoucher::create(['year' => $year, 'total_amount' => $amount * 2, 'generated_at' => now()]);
            foreach ([$one, $two] as $party) {
                $voucher->lines()->create(['party_id' => $party->id, 'opening_balance' => 0, 'amount' => $amount, 'closing_balance' => $amount]);
            }
        };
        $books = app(PayrollBooks::class);
        $save(2027, 900);
        $this->assertRefused(fn () => $books->postGratuity(2027, $this->keeper), '2026');
        $save(2026, 100);

        $done = $books->postGratuity(2027, $this->keeper);
        $this->assertSame([['Office One'], 1], [$done['posted'], count($done['refused'])]);
        $this->assertSame([900.0, -900.0], [$this->balance('eosg_expense', $one->id), $this->balance('eosg_provision')]);
        $this->assertSame([], $books->postGratuity(2027, $this->keeper)['posted']);

        $save(2027, 950);
        $this->actingAs($this->userWith('View:EndOfServiceGratuityClosingVoucher', 'ViewAny:EosgClosingVoucher', 'View:EosgClosingVoucher', 'Post:JournalVoucher', 'ViewAll:PayrollRun', 'FinanceApprove:PayrollRun'));
        if (GratuityPage::canAccess()) {
            Livewire::test(GratuityPage::class)->set('filters.year', 2027)->callAction('post_to_books');
        } else {
            $books->postGratuity(2027, $this->keeper);
        }
        $this->assertSame([950.0, -950.0], [$this->balance('eosg_expense'), $this->balance('eosg_provision')]);
    }

    public function test_assets_are_depreciated_evenly_and_caught_up(): void
    {
        $assets = app(FixedAssets::class);
        $laptop = $this->asset();
        // Four years old when the books started, with 12 months left of 60.
        $old = $this->asset(['name' => 'Desk', 'bought_on' => '2023-01-01', 'in_service_on' => '2023-01-01', 'cost' => 6000, 'life_months' => 60, 'opening_depreciation' => 4800]);

        $this->assertRefused(fn () => app(Books::class)->closeNext($this->company, $this->keeper), '2027-01');
        $run = $assets->depreciate($this->company, '2027-01', $this->keeper);
        $this->assertSame([200.0, -200.0, '2027-01-31'], [$this->balance('depreciation'), $this->balance('accumulated_depreciation'), $run->voucher->date->toDateString()]);
        $this->assertSame([100.0, 4900.0, 1100.0], [$laptop->accumulated(), $old->accumulated(), $old->bookValue()]);
        app(Books::class)->closeNext($this->company, $this->keeper);

        // Entered late: its first months come with the next.
        $late = $this->asset(['name' => 'Screen', 'cost' => 1000, 'residual' => 100, 'life_months' => 3, 'in_service_on' => '2027-01-20', 'bought_on' => '2027-01-20']);
        $assets->depreciate($this->company, '2027-02', $this->keeper);
        $this->assertSame([600.0, 800.0], [$late->accumulated(), $this->balance('depreciation') - 200]);
        $this->assertRefused(fn () => $assets->depreciate($this->company, '2027-02', $this->keeper));
        $this->assertRefused(fn () => $assets->depreciate($this->company, '2027-03', $this->keeper));

        $this->assertSame('2027-02', $assets->takeBack($this->company, $this->manager));
        $this->assertSame([200.0, 0.0], [$this->balance('depreciation'), $late->accumulated()]);
        $assets->depreciate($this->company, '2027-02', $this->keeper);

        Carbon::setTestNow('2031-01-15 10:00:00');
        $assets->depreciate($this->company, '2030-12', $this->keeper);
        // Nothing beyond its life, and what it is worth at the end stays.
        $this->assertSame([3600.0, 6000.0, 900.0, 100.0], [$laptop->accumulated(), $old->accumulated(), $late->accumulated(), $late->bookValue()]);
        $this->assertTrue($assets->due($this->company, Carbon::parse('2031-01-31'))->isEmpty());
    }

    public function test_an_asset_sold_leaves_the_books(): void
    {
        $assets = app(FixedAssets::class);
        $laptop = $this->asset();
        $account = (int) $laptop->ledger_account_id;
        $this->document(TradeDocumentKind::BILL, 3600, more: ['date' => '2027-01-10'], line: ['ledger_account_id' => $account]);
        $this->assertRefused(fn () => $assets->dispose($laptop, Carbon::parse('2027-02-15'), 'Sold', $this->manager), '2027-01');
        $assets->depreciate($this->company, '2027-01', $this->keeper);

        $gone = $assets->dispose($laptop, Carbon::parse('2027-02-15'), 'Sold', $this->manager);
        $this->assertSame([0.0, 0.0, 3500.0, 0.0], [$this->balance($account), $this->balance('accumulated_depreciation'), $this->balance('asset_disposal'), $gone->bookValue()]);
        $this->document(TradeDocumentKind::INVOICE, 3000, more: ['date' => '2027-02-15'], line: ['ledger_account_id' => $this->key('asset_disposal')]);
        $this->assertSame(500.0, $this->balance('asset_disposal'));
        $this->assertRefused(fn () => $gone->update(['name' => 'x']));
        $this->assertRefused(fn () => $gone->delete());
        $this->assertRefused(fn () => $assets->takeBack($this->company, $this->manager));

        $assets->takeDisposalBack($gone, $this->manager, Carbon::parse('2027-02-20'));
        $this->assertSame([3600.0, 3500.0], [$this->balance($account), $laptop->refresh()->bookValue()]);
        $this->assertRefused(fn () => $laptop->delete());
        $this->assertRefused(fn () => $this->asset(['residual' => 3601]));
    }

    public function test_the_register_goes_through_its_page(): void
    {
        $bill = $this->document(TradeDocumentKind::BILL, 2400, more: ['date' => '2027-01-10'], line: ['ledger_account_id' => LedgerAccount::query()->where('code', '1510')->value('id'), 'description' => 'Chairs']);
        $line = JournalLine::query()->where('journal_voucher_id', $bill->journal_voucher_id)->where('debit', 2400)->sole();
        $this->keeper->givePermissionTo(Permission::findOrCreate('Depreciate:FixedAsset', 'web'));

        Livewire::test(ManageFixedAssets::class)
            ->mountAction('compare')->assertMountedActionModalSee('2,400.00')->unmountAction()
            ->mountAction('create')
            ->fillForm(['company_id' => $this->company->id])
            ->fillForm(['journal_line_id' => $line->id])
            ->assertSchemaStateSet(['name' => 'Chairs', 'in_service_on' => '2027-01-10'])
            ->fillForm(['life_months' => 2])
            ->callMountedAction()->assertHasNoFormErrors();
        $asset = FixedAsset::query()->sole();
        $this->assertSame([24, 2400.0], [$asset->life_months, (float) $asset->cost]);
        $this->assertSame(0, app(FixedAssets::class)->purchasesNotRegistered($this->company->id)->count());

        Livewire::test(ManageFixedAssets::class)
            ->callAction('depreciate', ['company_id' => $this->company->id, 'month' => '2027-01'])->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$asset])->assertSee('2,300.00')
            ->assertActionHidden(TestAction::make('dispose')->table($asset))
            ->callAction(TestAction::make('edit')->table($asset), ['name' => 'Ten chairs'])->assertHasNoFormErrors();
        $this->assertSame([24, 'Ten chairs', 100.0], [$asset->refresh()->life_months, $asset->name, $asset->accumulated()]);
        $this->assertSame(1, DepreciationRun::query()->count());

        $this->actingAs($this->userWith('ViewAny:FixedAsset', 'View:FixedAsset', 'Dispose:FixedAsset'));
        Livewire::test(ManageFixedAssets::class)
            ->callAction(TestAction::make('dispose')->table($asset), ['date' => '2027-02-10', 'reason' => 'Broken']);
        $this->assertSame('2027-02-10', $asset->refresh()->disposed_on->toDateString());
        $this->assertSame(1, JournalVoucher::query()->where('kind', 'disposal')->count());
        $this->actingAs($this->userWith())->get(ManageFixedAssets::getUrl())->assertForbidden();
    }
}
