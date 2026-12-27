<?php

namespace Tests\Feature;

use App\Enums\JournalVoucherKind;
use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Pages\Accounting\BookMonths;
use App\Models\BankStatement;
use App\Models\JournalVoucher;
use App\Models\MoneyEntry;
use App\Models\TradeDocument;
use App\Models\VatEntry;
use App\Services\Accounting\BankReconciliation;
use App\Services\Accounting\Books;
use App\Services\Accounting\BooksTrial;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\VatReturns;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** The test period before the books start (App\Services\Accounting\BooksTrial). */
class AccountingTestPeriodTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    private BooksTrial $trial;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks('2026-12-27');
        $this->trial = app(BooksTrial::class);
    }

    /** An invoice of the test, received, and the opening balances posted. */
    private function tried(): TradeDocument
    {
        $this->trial->open($this->company, Carbon::parse('2026-12-27'));
        $this->company->refresh();
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, more: ['date' => '2026-12-28']);
        $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 1050], ['date' => '2026-12-29']);

        $opening = JournalVoucher::create(['company_id' => $this->company->id, 'kind' => JournalVoucherKind::OPENING, 'date' => '2026-12-31', 'description' => 'Opening']);
        $opening->lines()->create(['ledger_account_id' => $this->key('cash'), 'debit' => 500, 'credit' => 0]);
        $opening->lines()->create(['ledger_account_id' => $this->key('retained_earnings'), 'debit' => 0, 'credit' => 500]);
        $vouchers = app(JournalVouchers::class);
        $vouchers->post($vouchers->approve($vouchers->submit($opening), $this->manager), $this->keeper);

        return $invoice;
    }

    public function test_entries_are_taken_from_its_first_day_until_the_books_start(): void
    {
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 1000, more: ['date' => '2026-12-28']));
        $this->assertRefused(fn () => $this->trial->open($this->company, Carbon::parse('2026-12-28')));
        TradeDocument::query()->toBase()->delete();

        $invoice = $this->tried();
        $this->assertStringStartsWith('TEST-OO26-', $invoice->refresh()->number);
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 1000, more: ['date' => '2026-12-26']));
        $this->assertRefused(fn () => $this->trial->open($this->company->refresh(), Carbon::parse('2026-12-27')));
        // One dated in the books is no test.
        $this->assertSame('OO27-001', $this->document(TradeDocumentKind::INVOICE, 10, more: ['date' => '2027-01-02'])->refresh()->number);

        // Its income shows, and the opening balances are no movement of it.
        $rows = collect(app(FinancialStatements::class)->income($this->company, [['2026-12-01', '2026-12-31']]));
        $this->assertStringContainsString('1000', json_encode($rows->last()));

        // Over: nothing more in it.
        Carbon::setTestNow('2027-01-01 08:00:00');
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 1000, more: ['date' => '2026-12-30']));
        $this->assertSame('2027-01-01', $this->company->refresh()->booksOpenFrom()->toDateString());
    }

    public function test_a_bank_statement_of_before_can_be_tried(): void
    {
        $bank = $this->bank('1191');
        $bring = fn (string $from, string $until): BankStatement => app(BankReconciliation::class)->bringIn($this->company->refresh(), $bank,
            collect([['date' => Carbon::parse($from), 'description' => 'Bank charge', 'reference' => null, 'amount' => -5.0]]), Carbon::parse($from), Carbon::parse($until), 100, 95, $this->keeper);
        $this->assertRefused(fn () => $bring('2026-11-25', '2026-12-25'));

        $this->trial->open($this->company, Carbon::parse('2026-11-25'));
        $this->assertRefused(fn () => $bring('2026-12-20', '2027-01-05'));
        $statement = $bring('2026-11-25', '2026-12-25');
        app(BankReconciliation::class)->enter($statement, $statement->lines()->sole(), ['ledger_account_id' => $this->key('bank_charges')], $this->keeper);
        $this->assertSame(-5.0, $this->balance($bank->id));

        $this->trial->clear($this->company->refresh());
        $this->assertSame([0, 0, 0.0], [BankStatement::count(), MoneyEntry::count(), $this->balance($bank->id)]);
    }

    public function test_clearing_it_leaves_the_opening_balances_and_what_came_after(): void
    {
        $invoice = $this->tried();
        $after = $this->document(TradeDocumentKind::INVOICE, 10, more: ['date' => '2027-01-02']);
        Carbon::setTestNow('2027-02-01 08:00:00');
        $this->company->refresh();

        // Its figures are in the balances: nothing is closed or filed over them.
        $why = __('Clear the test period first (Books → Months and closing): its entries are still in the balances.');
        $this->assertRefused(fn () => app(Books::class)->closeNext($this->company, $this->manager), $why);
        $this->company->update(['vat_period_months' => 1]);
        $this->assertRefused(fn () => app(VatReturns::class)->file($this->company, Carbon::parse('2027-01-31'), Carbon::parse('2027-02-01'), null, $this->keeper), $why);

        // Taken back since, by a voucher of this year: it goes with what it reverses.
        app(MoneyEntries::class)->cancel(MoneyEntry::sole(), $this->manager, Carbon::parse('2027-01-10'), 'Test');
        $later = $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 50], ['date' => '2027-01-15']);
        $this->assertRefused(fn () => $this->trial->clear($this->company));
        $this->assertSame(3, TradeDocument::count() + MoneyEntry::count() - 1);
        app(MoneyEntries::class)->cancel($later, $this->manager, Carbon::parse('2027-01-16'), 'Test');

        $this->trial->clear($this->company);
        $this->assertSame([$after->id], TradeDocument::pluck('id')->all());
        $this->assertSame([0, 1, 2], [MoneyEntry::count(), VatEntry::count(), JournalVoucher::count()]);
        $this->assertSame([500.0, 10.5, -10.0], [$this->balance('cash'), $this->balance('receivables'), $this->balance('fee_income')]);
        $this->assertNull($this->company->refresh()->books_trial_from);
        app(Books::class)->closeNext($this->company, $this->manager);
    }

    public function test_it_is_opened_and_cleared_on_the_months_page(): void
    {
        Storage::fake('local');
        $this->keeper->givePermissionTo(collect(['View:BookMonths', 'Close:BookMonth'])->map(fn (string $name) => Permission::findOrCreate($name, 'web')));
        $on = fn (string $action): TestAction => TestAction::make($action)->table($this->company);

        Livewire::test(BookMonths::class)->assertActionHidden($on('clear_trial'))
            ->callAction($on('open_trial'))->assertHasNoFormErrors()->assertNotified(__('The test period is open.'))
            ->assertActionHidden($on('open_trial'))->assertActionHidden($on('clear_trial'));
        $this->assertSame('2026-12-27', $this->company->refresh()->books_trial_from->toDateString());
        $this->document(TradeDocumentKind::INVOICE, 1000, more: ['date' => '2026-12-28']);

        // A super admin's, and with a backup of the last hour.
        $this->keeper->assignRole(Role::findOrCreate('super-admin', 'web'));
        Livewire::test(BookMonths::class)->callAction($on('clear_trial'))->assertNotified(__('Could not continue'));
        $this->assertSame(1, TradeDocument::count());
        Storage::disk('local')->put('backups/wakeel-20261227-100000.sql.gz', 'x');
        touch(Storage::disk('local')->path('backups/wakeel-20261227-100000.sql.gz'), now()->getTimestamp());
        Livewire::test(BookMonths::class)->callAction($on('clear_trial'))->assertNotified(__('The test period is cleared.'));
        $this->assertSame([0, 0], [TradeDocument::count(), JournalVoucher::count()]);
    }
}
