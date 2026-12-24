<?php

namespace Tests\Feature;

use App\Enums\JournalVoucherKind;
use App\Enums\JournalVoucherStatus;
use App\Enums\LedgerAccountType;
use App\Filament\Mms\Pages\Accounting\BookMonths;
use App\Filament\Mms\Pages\Accounting\GeneralLedger;
use App\Filament\Mms\Pages\Accounting\TrialBalance;
use App\Filament\Mms\Resources\JournalVouchers\Pages\CreateJournalVoucher;
use App\Filament\Mms\Resources\JournalVouchers\Pages\EditJournalVoucher;
use App\Filament\Mms\Resources\JournalVouchers\Pages\ListJournalVouchers;
use App\Filament\Mms\Resources\JournalVouchers\Pages\ViewJournalVoucher;
use App\Filament\Mms\Resources\LedgerAccounts\Pages\ManageLedgerAccounts;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Models\User;
use App\Services\Accounting\Books;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\LedgerReports;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The accounting module's ledger: the chart, vouchers and their way into the books, months closed, and the two reports. */
class AccountingLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const KEEPER = ['ViewAny:JournalVoucher', 'View:JournalVoucher', 'Create:JournalVoucher', 'Update:JournalVoucher', 'Delete:JournalVoucher', 'Post:JournalVoucher',
        'ViewAny:LedgerAccount', 'View:LedgerAccount', 'Create:LedgerAccount', 'Update:LedgerAccount', 'Delete:LedgerAccount',
        'View:TrialBalance', 'View:GeneralLedger', 'View:BookMonths', 'Close:BookMonth'];

    private const MANAGER = ['ViewAny:JournalVoucher', 'View:JournalVoucher', 'Approve:JournalVoucher', 'Reverse:JournalVoucher', 'View:BookMonths', 'Reopen:BookMonth'];

    private Company $company;

    private User $keeper;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-03-15 10:00:00');
        Filament::setCurrentPanel('mms');

        $this->company = Company::create(['name' => 'Office One']);
        app(Books::class)->start($this->company, Carbon::parse('2027-01-01'));
        $this->company->refresh();

        $this->keeper = $this->userWith(self::KEEPER);
        $this->manager = $this->userWith(self::MANAGER);
        $this->actingAs($this->keeper);
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));

        return $user;
    }

    private function account(string|int $code): LedgerAccount
    {
        return LedgerAccount::query()->where('code', (string) $code)->firstOrFail();
    }

    /** @param list<array{0: int, 1: float|int, 2: float|int, 3?: int|null}> $lines [code, debit, credit, party] */
    private function draft(array $lines, string $date = '2027-01-10', JournalVoucherKind $kind = JournalVoucherKind::MANUAL, ?Company $company = null): JournalVoucher
    {
        $voucher = JournalVoucher::create(['company_id' => ($company ?? $this->company)->id, 'kind' => $kind, 'date' => $date, 'description' => 'Test']);

        foreach ($lines as $line) {
            $voucher->lines()->create(['ledger_account_id' => $this->account($line[0])->id, 'debit' => $line[1], 'credit' => $line[2], 'party_id' => $line[3] ?? null]);
        }

        return $voucher->refresh();
    }

    private function posted(array $lines, string $date = '2027-01-10', JournalVoucherKind $kind = JournalVoucherKind::MANUAL, ?Company $company = null): JournalVoucher
    {
        $service = app(JournalVouchers::class);
        $voucher = $service->submit($this->draft($lines, $date, $kind, $company));

        return $service->post($service->approve($voucher, $this->manager), $this->keeper);
    }

    private function assertRefused(callable $step, string $because): void
    {
        try {
            $step();
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString($because, $refusal->getMessage());

            return;
        }

        $this->fail('Not refused: '.$because);
    }

    public function test_the_chart_starts_with_the_accounts_wakeel_posts_to(): void
    {
        $partner = LedgerAccount::system(LedgerAccount::PARTNER_CURRENT);

        $this->assertSame(LedgerAccountType::EQUITY, $partner->type);
        $this->assertTrue($partner->needs_party);

        // Every account under a group is of the group's type, and only groups head others.
        foreach (LedgerAccount::query()->with('parent')->whereNotNull('parent_id')->get() as $account) {
            $this->assertTrue($account->parent->is_group, $account->code);
            $this->assertSame($account->parent->type, $account->type, $account->code);
        }

        foreach (['Net Salary Payable', 'EOSG Provision (Liability)', 'Salaries Expense', 'Staff Loans Receivable'] as $name) {
            $this->assertTrue(LedgerAccount::query()->where('name', $name)->exists(), $name);
        }
    }

    public function test_an_account_in_use_keeps_what_it_is(): void
    {
        $this->posted([[1110, 100, 0], [4900, 0, 100]]);

        $this->assertRefused(fn () => $this->account(4900)->delete(), 'has entries');
        $this->assertRefused(fn () => $this->account(1110)->delete(), 'by itself');
        $this->assertRefused(fn () => $this->account(1100)->update(['parent_id' => $this->account(1100)->id]), 'under itself');
        $this->assertRefused(fn () => $this->account(4900)->update(['is_group' => true]), 'cannot become a group');
        $this->assertRefused(fn () => LedgerAccount::create(['code' => '9', 'name' => 'X', 'type' => 'asset', 'parent_id' => $this->account(1110)->id]), 'under a group');
    }

    public function test_a_voucher_is_approved_by_another_and_numbered_when_posted(): void
    {
        $service = app(JournalVouchers::class);
        $voucher = $this->draft([[1120, 500, 0], [4900, 0, 500]]);

        $this->assertRefused(fn () => $service->post($voucher, $this->keeper), 'Draft now');
        $service->submit($voucher);
        $this->assertRefused(fn () => $service->approve($voucher, $this->keeper), 'other than who prepared it');
        $service->approve($voucher, $this->manager);
        $this->assertNull($voucher->sequence);

        $service->post($voucher, $this->keeper);
        $this->assertSame('JV-2027-0001', $voucher->number());
        $this->assertSame('JV-2027-0002', $this->posted([[1120, 1, 0], [4900, 0, 1]])->number());

        // Each company numbers its own.
        $other = Company::create(['name' => 'Office Two', 'books_start_on' => '2027-01-01']);
        $this->assertSame('JV-2027-0001', $this->posted([[1120, 1, 0], [4900, 0, 1]], company: $other)->number());
    }

    public function test_a_voucher_that_is_wrong_is_not_sent_for_approval(): void
    {
        $service = app(JournalVouchers::class);

        $this->assertRefused(fn () => $service->submit($this->draft([[1120, 500, 0], [4900, 0, 499.99]])), 'not equal');
        $this->assertRefused(fn () => $service->submit($this->draft([[1120, 0, 0]])), 'at least two lines');
        $this->assertRefused(fn () => $service->submit($this->draft([[1120, 5, 5], [4900, 0, 0]])), 'Line 1 needs');
        $this->assertRefused(fn () => $service->submit($this->draft([[1100, 5, 0], [4900, 0, 5]])), 'nothing can be posted to 1100');
        $this->assertRefused(fn () => $service->submit($this->draft([[1120, 5, 0], [3200, 0, 5]])), 'needs the party');
        $this->assertRefused(fn () => $service->submit($this->draft([[1120, 5, 0], [4900, 0, 5]], '2026-12-31')), 'start on');

        // Tenths that floats do not add exactly.
        $this->assertSame(JournalVoucherStatus::AWAITING_APPROVAL, $service->submit($this->draft([[1120, 0.1, 0], [1110, 0.2, 0], [4900, 0, 0.3]]))->status);
    }

    public function test_only_a_draft_changes_and_a_posted_voucher_never_does(): void
    {
        $service = app(JournalVouchers::class);
        $voucher = $service->submit($this->draft([[1120, 5, 0], [4900, 0, 5]]));
        $line = $voucher->lines()->first();

        $this->assertRefused(fn () => $line->update(['debit' => 6]), 'only while it is a draft');
        $this->assertRefused(fn () => $line->delete(), 'only while it is a draft');
        $this->assertRefused(fn () => $voucher->update(['description' => 'Other']), 'Only a draft');

        $service->approve($voucher->refresh(), $this->manager);
        $service->returnToDraft($voucher);
        $this->assertNull($voucher->approved_by);

        $posted = $this->posted([[1120, 5, 0], [4900, 0, 5]]);
        $this->assertRefused(fn () => $posted->update(['description' => 'Other']), 'cannot be changed');
        $this->assertRefused(fn () => $posted->refresh()->delete(), 'Only a draft');
        $this->assertRefused(fn () => $service->returnToDraft($posted), 'Posted now');
        $this->assertFalse($this->keeper->can('update', $posted));
        $this->assertFalse($this->keeper->can('delete', $posted));
    }

    public function test_a_reversal_takes_a_voucher_back_once(): void
    {
        $service = app(JournalVouchers::class);
        $partner = Party::factory()->create();
        $voucher = $this->posted([[1120, 700, 0], [3200, 0, 700, $partner->id]]);

        $this->assertRefused(fn () => $service->reverse($voucher, $this->manager, Carbon::parse('2027-01-01'), 'Wrong'), 'not dated before');
        $reversal = $service->reverse($voucher, $this->manager, Carbon::parse('2027-02-01'), 'Wrong partner');

        $this->assertTrue($reversal->isPosted());
        $this->assertSame('JV-2027-0002', $reversal->number());
        $back = $reversal->lines()->where('party_id', $partner->id)->sole();
        $this->assertSame('700.00', $back->debit);
        $this->assertSame([], app(LedgerReports::class)->trialBalance($this->company->id, '2027-01-01', '2027-12-31')->get()
            ->filter(fn ($row) => (float) $row->closing_debit || (float) $row->closing_credit)->all());

        $this->assertRefused(fn () => $service->reverse($voucher, $this->manager, Carbon::parse('2027-02-01'), 'Again'), 'already reversed');
        $this->assertRefused(fn () => $service->reverse($reversal, $this->manager, Carbon::parse('2027-02-01'), 'Again'), 'not itself a reversal');
    }

    public function test_months_close_in_order_and_open_again_from_the_last(): void
    {
        $books = app(Books::class);
        $draft = $this->draft([[1120, 5, 0], [4900, 0, 5]], '2027-01-31');

        $this->assertRefused(fn () => $books->closeNext($this->company, $this->keeper), 'not posted yet');
        $draft->delete();
        $this->assertSame(0, JournalLine::query()->count());

        $waiting = app(JournalVouchers::class)->submit($this->draft([[1120, 5, 0], [4900, 0, 5]], '2027-02-10'));
        $this->assertSame('2027-01', $books->closeNext($this->company, $this->keeper)->month);
        $this->assertRefused(fn () => app(JournalVouchers::class)->submit($this->draft([[1120, 5, 0], [4900, 0, 5]], '2027-01-31')), '2027-01 is closed');

        JournalVoucher::query()->where('status', 'draft')->get()->each->delete();
        app(JournalVouchers::class)->approve($waiting, $this->manager);
        app(JournalVouchers::class)->post($waiting, $this->keeper);
        $books->closeNext($this->company, $this->keeper);
        $this->assertRefused(fn () => app(JournalVouchers::class)->reverse($waiting, $this->manager, Carbon::parse('2027-02-10'), 'x'), '2027-02 is closed');
        // March has not ended.
        $this->assertRefused(fn () => $books->closeNext($this->company, $this->keeper), 'not ended');

        $this->assertSame('2027-02', $books->reopenLast($this->company, $this->manager, 'Late bill')->month);
        $this->assertSame('2027-01', $books->lastClosed($this->company));
        $this->assertSame('2027-02', $books->nextToClose($this->company));
    }

    public function test_opening_balances_are_dated_the_day_before_and_posted_once(): void
    {
        $opening = $this->posted([[1120, 1000, 0], [3100, 0, 1000]], '2026-12-31', JournalVoucherKind::OPENING);
        $service = app(JournalVouchers::class);

        $this->assertTrue(app(Books::class)->hasOpening($this->company));
        $this->assertRefused(fn () => $service->submit($this->draft([[1120, 1, 0], [3100, 0, 1]], '2026-12-31', JournalVoucherKind::OPENING)), 'already posted');
        $this->assertRefused(fn () => $service->submit($this->draft([[1120, 1, 0], [3100, 0, 1]], '2027-01-01', JournalVoucherKind::OPENING)), 'the day before');
        $this->assertRefused(fn () => app(Books::class)->start($this->company, Carbon::parse('2027-02-01')), 'already has vouchers');

        // Taken back on its own date, it can be entered again.
        $this->assertSame('2026-12-31', $service->reverse($opening, $this->manager, Carbon::parse('2027-03-01'), 'Wrong bank balance')->date->toDateString());
        $this->posted([[1120, 900, 0], [3100, 0, 900]], '2026-12-31', JournalVoucherKind::OPENING);
        $this->assertTrue(app(Books::class)->hasOpening($this->company));
    }

    public function test_the_reports_read_posted_vouchers_of_one_company(): void
    {
        $this->posted([[1120, 1000, 0], [3100, 0, 1000]], '2026-12-31', JournalVoucherKind::OPENING);
        $this->posted([[1120, 300, 0], [4100, 0, 300]], '2027-01-10');
        $this->posted([[5410, 20, 0], [1120, 0, 20]], '2027-02-28');
        $this->draft([[1120, 9999, 0], [4100, 0, 9999]], '2027-02-01');
        $other = Company::create(['name' => 'Office Two', 'books_start_on' => '2027-01-01']);
        $this->posted([[1120, 77, 0], [4100, 0, 77]], company: $other);

        $rows = app(LedgerReports::class)->trialBalance($this->company->id, '2027-02-01', '2027-02-28')->get()->keyBy('code');

        $this->assertEqualsWithDelta(1300, $rows['1120']->opening, 0.001);
        $this->assertEqualsWithDelta(20, $rows['1120']->period_credit, 0.001);
        $this->assertEqualsWithDelta(1280, $rows['1120']->closing_debit, 0.001);
        $this->assertEqualsWithDelta(300, $rows['4100']->closing_credit, 0.001);
        $this->assertEqualsWithDelta($rows->sum('closing_debit'), $rows->sum('closing_credit'), 0.001);

        // The next year: income and expenses from nothing, last year's result in retained earnings.
        $next = app(LedgerReports::class)->trialBalance($this->company->id, '2028-01-01', '2028-01-31')->get()->keyBy('code');
        $this->assertArrayNotHasKey('4100', $next->all());
        $this->assertEqualsWithDelta(280, $next['3300']->closing_credit, 0.001);
        $this->assertEqualsWithDelta($next->sum('closing_debit'), $next->sum('closing_credit'), 0.001);
        $this->assertSame(-280.0, app(LedgerReports::class)->balanceBefore($this->company->id, [$this->account(3300)->id], '2028-01-01'));
        $this->assertSame(0.0, app(LedgerReports::class)->balanceBefore($this->company->id, [$this->account(4100)->id], '2028-01-01'));

        // A group: the entries of every account under it, with their running balance.
        $entries = app(LedgerReports::class)->entries($this->company->id, $this->account(1000)->withDescendantIds(), '2027-01-01', '2027-02-28')->get();
        $this->assertSame([300.0, 280.0], $entries->map(fn ($line) => round((float) $line->running, 2))->all());
    }

    public function test_a_voucher_goes_from_the_form_to_the_books(): void
    {
        Livewire::test(CreateJournalVoucher::class)
            ->fillForm([
                'company_id' => $this->company->id,
                'date' => '2027-01-20',
                'description' => 'Bank charges of January',
                'lines' => [
                    ['ledger_account_id' => $this->account(5410)->id, 'debit' => 25.5, 'credit' => null],
                    ['ledger_account_id' => $this->account(1120)->id, 'debit' => null, 'credit' => 25.5],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $voucher = JournalVoucher::query()->sole();
        $this->assertSame($this->keeper->id, $voucher->created_by);
        $this->assertSame([25.5, 25.5], [$voucher->totalDebit(), $voucher->totalCredit()]);

        Livewire::test(EditJournalVoucher::class, ['record' => $voucher->id])->fillForm(['reference' => 'JAN-1'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('JAN-1', $voucher->refresh()->reference);

        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])
            ->assertSee('5410')
            ->assertActionHidden('approve')
            ->callAction('submit_for_approval')
            ->assertActionHidden('submit_for_approval')
            ->assertActionHidden('approve');

        $this->actingAs($this->manager);
        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])->callAction('approve')->assertActionHidden('post');

        $this->actingAs($this->keeper);
        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])->callAction('post')->assertActionHidden('reverse');
        $this->assertTrue($voucher->refresh()->isPosted());
        Livewire::test(EditJournalVoucher::class, ['record' => $voucher->id])->assertForbidden();
        $this->get(route('accounting.journal-voucher.print', $voucher))->assertOk()->assertSee('JV-2027-0001')->assertSee('25.50');
        Livewire::test(ListJournalVouchers::class)->assertCanSeeTableRecords([$voucher])->searchTable('JV-2027-0001')->assertCanSeeTableRecords([$voucher])
            ->searchTable('2027-0002')->assertCanNotSeeTableRecords([$voucher]);

        $this->actingAs($this->manager);
        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])->callAction('reverse', ['date' => '2027-02-01', 'reason' => 'Twice'])->assertHasNoFormErrors();
        $this->assertNotNull($voucher->reversal()->first());
    }

    public function test_not_even_a_super_administrator_edits_a_posted_voucher(): void
    {
        $voucher = $this->posted([[1120, 5, 0], [4900, 0, 5]]);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate(Utils::getSuperAdminName(), 'web'));
        $this->actingAs($admin);

        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])->assertActionHidden('edit')->assertActionVisible('reverse');
        Livewire::test(EditJournalVoucher::class, ['record' => $voucher->id])->assertForbidden();
        Livewire::test(ListJournalVouchers::class)
            ->assertActionHidden(TestAction::make('edit')->table($voucher))
            ->assertActionHidden(TestAction::make('delete')->table($voucher));
    }

    public function test_the_form_dates_opening_balances_itself_and_an_unbalanced_one_is_refused_in_words(): void
    {
        Livewire::test(CreateJournalVoucher::class)
            ->fillForm(['company_id' => $this->company->id, 'kind' => 'opening', 'description' => 'Opening',
                'lines' => [['ledger_account_id' => $this->account(1120)->id, 'debit' => 10], ['ledger_account_id' => $this->account(3100)->id, 'credit' => 9]]])
            ->call('create')
            ->assertHasNoFormErrors();

        $voucher = JournalVoucher::query()->sole();
        $this->assertSame('2026-12-31', $voucher->date->toDateString());

        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])->callAction('submit_for_approval')->assertNotified(__('Could not continue'));
        $this->assertTrue($voucher->refresh()->isDraft());
    }

    public function test_the_report_pages_show_the_books(): void
    {
        $voucher = $this->posted([[1120, 1234.5, 0], [4100, 0, 1234.5]], '2027-01-10');

        Livewire::test(TrialBalance::class)->assertOk()->assertSee('1120')->assertSee('1,234.50')
            ->set('filters.until', '2027-01-05')->assertDontSee('1,234.50');

        Livewire::withQueryParams(['company' => $this->company->id, 'account' => $this->account(1120)->id, 'from' => '2027-02-01'])
            ->test(GeneralLedger::class)->assertOk()->assertSee('1,234.50 Dr')->assertCountTableRecords(0)
            ->set('filters.from', '2027-01-01')->assertCountTableRecords(1)->assertSee($voucher->number());
    }

    public function test_months_are_closed_and_opened_again_on_their_page(): void
    {
        $new = Company::create(['name' => 'Office Two']);

        Livewire::test(BookMonths::class)
            ->callAction(TestAction::make('open_books')->table($new), ['on' => '2027-01-15'])
            ->assertNotified(__('Could not continue'))
            ->callAction(TestAction::make('open_books')->table($new), ['on' => '2027-02-01'])
            ->callAction(TestAction::make('close_month')->table($this->company))
            ->assertActionHidden(TestAction::make('reopen_month')->table($this->company));

        $this->assertSame('2027-02-01', $new->refresh()->books_start_on->toDateString());
        $this->assertSame('2027-01', app(Books::class)->lastClosed($this->company));

        $this->actingAs($this->manager);
        Livewire::test(BookMonths::class)
            ->assertActionHidden(TestAction::make('close_month')->table($this->company))
            ->callAction(TestAction::make('reopen_month')->table($this->company), ['reason' => 'Late bill']);
        $this->assertNull(app(Books::class)->lastClosed($this->company));
    }

    public function test_the_chart_is_kept_on_its_page(): void
    {
        Livewire::test(ManageLedgerAccounts::class)
            ->callAction('create', ['code' => '1125', 'name' => 'Second bank', 'parent_id' => $this->account(1100)->id])
            ->assertHasNoFormErrors()
            ->assertActionHidden(TestAction::make('delete')->table($this->account(1110)))
            ->callAction(TestAction::make('edit')->table($this->account(1110)), ['name' => 'Petty cash'])
            ->assertHasNoFormErrors();

        $this->assertSame(LedgerAccountType::ASSET, $this->account(1125)->type);
        $this->assertSame('Petty cash', $this->account(1110)->name);
    }

    public function test_without_the_permission_or_the_module_nothing_opens(): void
    {
        $voucher = $this->draft([[1120, 5, 0], [4900, 0, 5]]);

        $this->actingAs(User::factory()->create());
        $this->assertFalse(TrialBalance::canAccess());
        $this->assertFalse(BookMonths::canAccess());
        $this->get(route('accounting.journal-voucher.print', $voucher))->assertForbidden();

        $this->actingAs($this->keeper);
        $this->assertTrue(TrialBalance::canAccess());
        config(['modules.mms_accounting' => false]);
        $this->assertFalse(TrialBalance::canAccess());
        $this->get(route('accounting.journal-voucher.print', $voucher))->assertForbidden();
    }
}
