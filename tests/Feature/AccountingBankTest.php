<?php

namespace Tests\Feature;

use App\Enums\BookEntryStatus;
use App\Enums\FeeType;
use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Mms\Pages\Accounting\VatReturns as VatReturnsPage;
use App\Filament\Mms\Resources\BankStatements\Pages\ListBankStatements;
use App\Filament\Mms\Resources\BankStatements\Pages\ViewBankStatement;
use App\Models\Allocation;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\ExchangeRate;
use App\Models\Fee;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\MoneyEntry;
use App\Services\Accounting\BankReconciliation;
use App\Services\Accounting\BankStatementFile;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\Revaluation;
use App\Services\Accounting\VatReturns;
use App\Support\Dates;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Spatie\Permission\Models\Permission;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** The bank's statement read, matched with the books, entered in them and reconciled. */
class AccountingBankTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    private LedgerAccount $bank;

    private BankReconciliation $reconciliation;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
        $this->bank = $this->bank('1190');
        $this->reconciliation = app(BankReconciliation::class);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    private function csv(string $text): string
    {
        return $this->files[] = tap(tempnam(sys_get_temp_dir(), 'bank').'.csv', fn (string $path) => file_put_contents($path, $text));
    }

    /** @param list<array{string, float, 2?: string}> $lines */
    private function statement(array $lines, float $opening = 0, string $from = '2027-01-01', string $until = '2027-01-31', ?float $closing = null, ?LedgerAccount $account = null): BankStatement
    {
        $rows = collect($lines)->map(fn (array $line): array => ['date' => Carbon::parse($line[0]), 'description' => $line[2] ?? 'Movement', 'reference' => null, 'amount' => $line[1]]);

        return $this->reconciliation->bringIn($this->company, $account ?? $this->bank, $rows, Carbon::parse($from), Carbon::parse($until), $opening, $closing ?? round($opening + $rows->sum('amount'), 2), $this->keeper);
    }

    private function income(float $amount, string $date = '2027-01-10', array $more = []): MoneyEntry
    {
        return $this->moved(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('fee_income'), 'net' => $amount, 'vat_code' => VatCode::OUT_OF_SCOPE], ['ledger_account_id' => $this->bank->id, 'date' => $date, ...$more]);
    }

    private function expense(float $amount, string $date = '2027-01-12', array $more = []): MoneyEntry
    {
        return $this->moved(MoneyEntryKind::PAYMENT, ['ledger_account_id' => $this->key('marketing_commissions'), 'net' => $amount, 'vat_code' => VatCode::OUT_OF_SCOPE, 'party_id' => $this->supplier->id], ['ledger_account_id' => $this->bank->id, 'date' => $date, ...$more]);
    }

    public function test_a_statement_is_read_whatever_its_layout(): void
    {
        $file = app(BankStatementFile::class);

        $first = $file->read($this->csv("Account,123\nStatement of account\n\nTransaction Date,Value Date,Description,Reference,Debit,Credit,Balance\n05/01/2027,06/01/2027,\"Transfer, Client\",T-1,,\"1,050.00\",\"2,050.00\"\n,,for the January work,,,,\n07/01/2027,07/01/2027,Cheque 1234,,300.00,,\"1,750.00\"\nTotal,,,,300.00,1050.00,\n"), true);
        $this->assertSame([1000.0, 1750.0], [$first['opening'], $first['closing']]);
        $this->assertSame([['2027-01-05', 'Transfer, Client for the January work', 'T-1', 1050.0], ['2027-01-07', 'Cheque 1234', null, -300.0]], $first['lines']->map(fn (array $line): array => [$line['date']->toDateString(), $line['description'], $line['reference'], $line['amount']])->all());

        // The newest first, one column with its side, and semicolons.
        $second = $file->read($this->csv("Date;Narration;Amount;Dr/Cr;Balance\n09-Jan-2027;Second;50.00;DR;150.00\n09-Jan-2027;First;200.00;CR;200.00\n"), true);
        $this->assertSame([['First', 200.0], ['Second', -50.0]], $second['lines']->map(fn (array $line): array => [$line['description'], $line['amount']])->all());
        $this->assertSame([0.0, 150.0], [$second['opening'], $second['closing']]);

        // In Arabic, signed, and with no balance.
        $third = $file->read($this->csv("التاريخ,البيان,المبلغ\n2027-01-03,إيداع,75\n2027-01-04,سحب,(25.50)\n"), true);
        $this->assertSame([75.0, -25.5, null], [$third['lines'][0]['amount'], $third['lines'][1]['amount'], $third['opening']]);

        $excel = $this->files[] = tempnam(sys_get_temp_dir(), 'bank').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($excel);
        foreach ([['Date', 'Details', 'Withdrawals', 'Deposits', 'Balance'], [new \DateTimeImmutable('2027-01-05'), 'In', '', 10.5, 10.5], [new \DateTimeImmutable('2027-01-06'), 'Out', 0.5, '', 10]] as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();
        $this->assertSame([10.5, -0.5], $file->read($excel, false)['lines']->pluck('amount')->all());

        $this->assertRefused(fn () => $file->read($this->csv("Date,Description,Debit,Credit,Balance\n01/01/2027,a,,10,10\n02/01/2027,b,,10,30\n"), true), __('The amounts in this file do not lead from its first balance to its last: a row may be missing.'));
        $this->assertRefused(fn () => $file->read($this->csv("Name,Phone\nA,1\n"), true));
        $this->assertRefused(fn () => $file->read($this->csv("Date,Description,Debit,Credit\n"), true));
    }

    /** A page of words as the browser reads them: [left, right, down, text]. */
    private function page(array ...$words): array
    {
        return array_map(fn (array $word): array => [$word[0], $word[1] - $word[0], $word[2], 9, 0, $word[3]], $words);
    }

    public function test_a_pdf_statement_is_read_by_where_its_words_stand(): void
    {
        $heading = fn (float $down): array => [[20, 60, $down, 'Date'], [80, 140, $down, 'Description'], [330, 360, $down, 'Debit'], [400, 435, $down, 'Credit'], [480, 520, $down, 'Balance']];
        $pages = [
            $this->page(...[
                [20, 200, 20, 'Example Bank'], [20, 90, 40, 'Account 123'], [300, 520, 40, 'Statement of account'],
                ...$heading(80),
                [20, 65, 95, '01/01/2027'], [80, 170, 95, 'Opening balance'], [483, 520, 95, '1,000.00'],
                // Its words apart, its description on two lines and as wide as the next column.
                [20, 65, 110, '05/01/2027'], [80, 120, 110, 'Transfer'], [122, 335, 110, 'from a client with a long name'], [398, 435, 110, '1,050.00'], [483, 520, 110, '2,050.00'],
                [80, 180, 121, 'for the January work'],
                [20, 65, 135, '07/01/2027'], [80, 150, 135, 'Cheque 1234'], [330, 360, 135, '300.00'], [483, 520, 135, '1,750.00'],
                // Its day is the one above.
                [80, 150, 150, 'Bank charge'], [336, 360, 150, '5.25'], [483, 520, 150, '1,744.75'],
                [80, 200, 780, 'Page 1 of 2'], [80, 300, 792, 'Example Bank is licensed'],
            ]),
            $this->page(...[
                [20, 200, 20, 'Example Bank'], [80, 300, 32, 'Statement of account, continued'],
                ...$heading(80),
                // Its description stands on both sides of its row.
                [80, 150, 90, 'Cash'], [80, 150, 101, 'deposit'], [20, 65, 95, '20/01/2027'], [405, 435, 95, '55.25'], [483, 520, 95, '1,800.00'],
                [80, 150, 125, 'Available balance as of'], [483, 520, 125, '1,800.00'], [80, 150, 136, 'Statement date'],
            ]),
        ];

        $read = app(BankStatementFile::class)->readPdf(json_encode($pages));
        $this->assertSame([
            ['2027-01-05', 'Transfer from a client with a long name for the January work', 1050.0],
            ['2027-01-07', 'Cheque 1234', -300.0],
            ['2027-01-07', 'Bank charge', -5.25],
            ['2027-01-20', 'Cash deposit', 55.25],
        ], $read['lines']->map(fn (array $line): array => [$line['date']->toDateString(), $line['description'], $line['amount']])->all());
        $this->assertSame([1000.0, 1800.0], [$read['opening'], $read['closing']]);

        // Headings on two lines, one column of amounts, and Arabic joined from the right.
        $arabic = [[[20, 40, 50, 9, 0, 'Value'], [20, 40, 60, 9, 0, 'Date'], [100, 60, 60, 9, 0, 'Details'], [400, 40, 60, 9, 0, 'Amount'],
            [20, 45, 80, 9, 0, '03/01/2027'], [100, 30, 80, 9, 1, 'عميل'], [132, 30, 80, 9, 1, 'تحويل'], [403, 37, 80, 9, 0, '-75.00']]];
        $line = app(BankStatementFile::class)->readPdf(json_encode($arabic))['lines']->sole();
        $this->assertSame(['تحويل عميل', -75.0], [$line['description'], $line['amount']]);

        $this->assertRefused(fn () => app(BankStatementFile::class)->readPdf('[]'));
        $this->assertRefused(fn () => app(BankStatementFile::class)->readPdf('not json'));
        $this->assertRefused(fn () => app(BankStatementFile::class)->readPdf(json_encode([$this->page([20, 60, 20, 'A letter'])])));

        Livewire::test(ListBankStatements::class)
            ->callAction('bringIn', ['company_id' => $this->company->id, 'ledger_account_id' => $this->bank->id, 'pdf' => json_encode($pages)])->assertHasNoFormErrors()->assertRedirect();
        $this->assertSame([4, 1800.0], [BankStatement::sole()->lines()->count(), (float) BankStatement::sole()->closing_balance]);
    }

    public function test_transactions_are_added_one_by_one_and_linked_to_a_matter(): void
    {
        $matter = Matter::factory()->create();
        $statement = $this->statement([], closing: 940);
        $page = Livewire::test(ViewBankStatement::class, ['record' => $statement->id])
            ->callAction('add_line', ['date' => '2027-01-05', 'way' => 'in', 'amount' => 1000, 'description' => 'Expert fee', 'matter_id' => $matter->id], ['another' => true])
            ->assertHasNoFormErrors()->assertActionMounted('add_line')->assertSchemaStateSet(['date' => '2027-01-05', 'amount' => null, 'description' => null])
            ->unmountAction()
            ->callAction('add_line', ['date' => '2027-01-06', 'way' => 'out', 'amount' => 60, 'description' => 'Courier'])->assertHasNoFormErrors()
            ->callAction('add_line', ['date' => '2027-02-06', 'way' => 'out', 'amount' => 60, 'description' => 'Outside'])->assertHasFormErrors(['date']);
        [$fee, $courier] = $statement->lines()->get()->all();
        $this->assertSame([1000.0, $matter->id, -60.0, null], [(float) $fee->amount, $fee->matter_id, (float) $courier->amount, $courier->matter_id]);

        $page->unmountAction()
            ->callAction(TestAction::make('edit_line')->table($courier), ['date' => '2027-01-07', 'way' => 'out', 'amount' => 55, 'description' => 'Courier, corrected'])->assertHasNoFormErrors()
            ->callAction(TestAction::make('link_matter')->table($courier), ['matter_id' => $matter->id])->assertHasNoFormErrors();
        $this->assertSame([-55.0, 'Courier, corrected', $matter->id], [(float) $courier->refresh()->amount, $courier->description, $courier->matter_id]);

        // Entered in the books, on the matter it was linked to.
        $page->callAction(TestAction::make('enter')->table($fee), ['ledger_account_id' => $this->key('fee_income'), 'vat_code' => VatCode::OUT_OF_SCOPE])->assertHasNoFormErrors();
        $entry = MoneyEntry::sole();
        $this->assertSame([$matter->id, $matter->id, true], [$entry->matter_id, $entry->lines->sole()->matter_id, $entry->isPosted()]);
        $this->assertFalse($fee->refresh()->isOpen());
        $this->assertRefused(fn () => $this->reconciliation->write($statement, ['date' => '2027-01-05', 'description' => 'x', 'amount' => 1], $fee));
        $page->callAction(TestAction::make('link_matter')->table($fee), ['matter_id' => null]);
        $this->assertSame([null, $matter->id], [$fee->refresh()->matter_id, $entry->refresh()->matter_id]);
    }

    public function test_money_in_is_recorded_as_a_matters_collections(): void
    {
        $matter = Matter::factory()->create();
        $fee = Fee::create(['matter_id' => $matter->id, 'type' => FeeType::EXPERT_FEE, 'date' => '2027-01-02', 'amount' => 1000, 'vat' => 50]);
        [$one, $two] = array_map(fn (float $amount) => Allocation::create(['fee_id' => $fee->id, 'matter_id' => $matter->id, 'date' => '2027-01-03', 'amount' => $amount]), [600, 450]);
        $statement = $this->statement([['2027-01-05', 1050]]);
        $line = $statement->lines()->sole();

        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])
            ->callAction(TestAction::make('collections')->table($line), ['matter_id' => $matter->id, 'allocations' => [$one->id]])->assertNotified(__('Could not continue'));
        $this->assertSame([0, true], [MoneyEntry::count(), $line->refresh()->isOpen()]);

        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])
            ->callAction(TestAction::make('collections')->table($line), ['matter_id' => $matter->id, 'allocations' => [$one->id, $two->id]])->assertHasNoFormErrors();
        $entry = MoneyEntry::sole();
        $this->assertSame([$matter->id, '2027-01-05', false, $matter->id], [$entry->matter_id, $entry->date->toDateString(), $line->refresh()->isOpen(), $line->matter_id]);
        $this->assertSame([-1000.0, 1050.0], [$this->balance('fee_income'), $this->balance($this->bank->id)]);
        $this->reconciliation->close($statement, $this->keeper);
        $this->assertRefused(fn () => $this->reconciliation->linkMatter($statement, $line, null));
    }

    public function test_the_same_amounts_are_found_and_the_statement_reconciled(): void
    {
        $this->income(1000, '2027-01-10');
        $this->income(500, '2027-01-11', ['reference' => 'CHQ 004411']);
        $this->income(500, '2027-01-12', ['reference' => 'CHQ 004412']);
        $this->expense(200);
        $late = $this->expense(70, '2027-01-30');
        // Reversed before the bank saw it: no money.
        $wrong = $this->income(33);
        app(MoneyEntries::class)->cancel($wrong, $this->manager, Carbon::parse('2027-01-20'), 'Twice');

        $statement = $this->statement([['2027-01-10', 1000], ['2027-01-15', 500, 'CLEARING 4412'], ['2027-01-15', 500, 'CLEARING 4411'], ['2027-01-13', -200], ['2027-01-31', -5, 'Charges']]);
        $this->assertSame(4, $this->reconciliation->matchSuggested($statement, $this->keeper));
        $line = $statement->lines()->where('description', 'CLEARING 4412')->first();
        $this->assertSame('CHQ 004412', $line->match->entries->first()->voucher->source->reference);

        $summary = $this->reconciliation->summary($statement);
        $this->assertSame([1795.0, 1730.0, 0.0, -70.0, 0.0, 1], [$summary['bank'], $summary['books'], $summary['in_transit'], $summary['outstanding'], $summary['from_before'], $summary['open']]);
        $this->assertRefused(fn () => $this->reconciliation->close($statement, $this->keeper));

        $charge = $this->reconciliation->enter($statement, $statement->lines()->open()->first(), ['ledger_account_id' => $this->key('bank_charges'), 'vat_code' => VatCode::STANDARD, 'vat' => 0.24], $this->keeper);
        $this->assertTrue($charge->isPosted());
        $this->assertSame([4.76, 0.24], [$this->balance('bank_charges'), $this->balance('vat_recoverable')]);
        $this->reconciliation->close($statement, $this->keeper);
        $this->assertTrue($statement->refresh()->isClosed());

        // Closed, it stays as it was: nothing on it is reversed within its days, nor matched.
        $this->assertRefused(fn () => $this->reconciliation->unmatch($statement, $line->match));
        $this->assertRefused(fn () => app(MoneyEntries::class)->cancel($charge, $this->manager, Carbon::parse('2027-01-31'), 'x'));
        $this->assertRefused(fn () => $statement->delete());

        // The next goes on from it; the late payment is on it, and this one's report does not change.
        $this->assertRefused(fn () => $this->statement([['2027-01-31', -70]], 1795, '2027-01-31', '2027-02-28'));
        $next = $this->statement([['2027-02-02', -70]], 1795, '2027-02-01', '2027-02-28');
        $this->assertSame(1, $this->reconciliation->matchSuggested($next, $this->keeper));
        $this->assertSame(-70.0, $this->reconciliation->summary($statement)['outstanding']);
        $this->reconciliation->close($next, $this->keeper);
        $this->assertRefused(fn () => $this->reconciliation->reopen($statement), __('Only the last reconciled statement of an account is opened again.'));
        $this->assertFalse($this->reconciliation->reopen($next)->isClosed());
        $this->assertTrue($late->isPosted());
    }

    public function test_a_statement_does_not_close_over_a_gap(): void
    {
        $first = $this->statement([], 100);
        $this->reconciliation->close($first, $this->keeper);
        $next = $this->statement([], 90, '2027-02-01', '2027-02-28');
        $this->assertRefused(fn () => $this->reconciliation->close($next, $this->keeper), '90.00');
        $next->delete();
        $short = $this->statement([['2027-02-02', 10]], 100, '2027-02-01', '2027-02-28', 115);
        $short->lines()->update(['from_before' => true]);
        $this->assertRefused(fn () => $this->reconciliation->close($short, $this->keeper), '5.00');
        $this->assertRefused(fn () => $this->statement([], 0, '2026-12-01', '2026-12-31'));
        $this->assertRefused(fn () => $this->reconciliation->bringIn($this->company, $this->bank, collect(), now(), now(), null, null, $this->keeper));
    }

    public function test_a_cheque_from_before_the_books_started(): void
    {
        $opening = JournalVoucher::create(['company_id' => $this->company->id, 'kind' => 'opening', 'date' => '2026-12-31', 'description' => 'Opening']);
        $opening->lines()->create(['ledger_account_id' => $this->bank->id, 'debit' => 900]);
        $opening->lines()->create(['ledger_account_id' => $this->key('retained_earnings'), 'credit' => 900]);
        $vouchers = app(JournalVouchers::class);
        $vouchers->submit($opening);
        $vouchers->approve($opening->refresh(), $this->manager);
        $vouchers->post($opening->refresh(), $this->keeper);

        // The bank had 1,000: a cheque of 100 was out.
        $statement = $this->statement([['2027-01-05', -60, 'Part'], ['2027-01-06', -40, 'Rest']], 1000);
        $this->assertSame(-100.0, $this->reconciliation->summary($statement)['from_before'] + 0.0);
        foreach ($statement->lines as $line) {
            $this->reconciliation->markFromBefore($statement, $line, true);
        }
        $summary = $this->reconciliation->summary($statement);
        $this->assertSame([900.0, 900.0, 0.0, 0], [$summary['bank'], $summary['books'], $summary['from_before'], $summary['open']]);
        $this->reconciliation->close($statement, $this->keeper);
    }

    public function test_one_entry_shown_in_parts_and_entries_that_cancel_each_other(): void
    {
        $paid = $this->expense(300);
        $statement = $this->statement([['2027-01-12', -100], ['2027-01-12', -200], ['2027-01-13', 40]]);
        $lines = $statement->lines->pluck('id')->all();
        $entry = $paid->voucher->lines->firstWhere('ledger_account_id', $this->bank->id)->id;

        $this->assertRefused(fn () => $this->reconciliation->match($statement, [$lines[0]], [$entry], $this->keeper), '-100.00');
        $match = $this->reconciliation->match($statement, [$lines[0], $lines[1]], [$entry], $this->keeper);
        $this->assertRefused(fn () => app(MoneyEntries::class)->cancel($paid, $this->manager, now(), 'x'), __('This is matched on the bank statement until :date. Take the match back first.', ['date' => Dates::date($statement->ends_on)]));
        $this->reconciliation->unmatch($statement, $match);
        $this->assertSame(3, $statement->lines()->open()->count());

        $one = $this->income(25);
        $two = $this->expense(25);
        $ids = collect([$one, $two])->map(fn (MoneyEntry $money): int => $money->voucher->lines->firstWhere('ledger_account_id', $this->bank->id)->id)->all();
        $this->assertRefused(fn () => $this->reconciliation->match($statement, [], [$ids[0]], $this->keeper));
        $this->reconciliation->match($statement, [], $ids, $this->keeper);
        $this->assertSame([$entry], $this->reconciliation->uncleared($statement)->pluck('journal_lines.id')->all());
    }

    public function test_a_payment_entered_from_the_bank_waits_for_approval(): void
    {
        $bill = $this->document(TradeDocumentKind::BILL, 100, more: ['date' => '2027-01-05']);
        $invoice = $this->document(TradeDocumentKind::INVOICE, 100, more: ['date' => '2027-01-05']);
        $statement = $this->statement([['2027-01-12', -105], ['2027-01-13', 105]]);
        [$out, $in] = $statement->lines->all();

        $draft = $this->reconciliation->enter($statement, $out, ['trade_document_id' => $bill->id], $this->keeper);
        $this->assertTrue($draft->isDraft() && $out->refresh()->isOpen());
        $this->postMoney($draft);
        $this->assertSame([$out->id], array_keys($this->reconciliation->suggestions($statement)));

        $this->reconciliation->enter($statement, $in, ['trade_document_id' => $invoice->id], $this->keeper);
        $this->assertSame([0.0, false], [$invoice->openAmount(), $in->refresh()->isOpen()]);
        $this->assertRefused(fn () => app(MoneyEntries::class)->postTakenByBank($this->moved(MoneyEntryKind::PAYMENT, ['ledger_account_id' => $this->key('salaries'), 'net' => 5, 'vat_code' => VatCode::OUT_OF_SCOPE], post: false), $this->keeper));
    }

    public function test_an_account_in_another_currency_is_reconciled_in_it(): void
    {
        $euros = $this->bank('1191', 'EUR');
        ExchangeRate::create(['currency' => 'EUR', 'date' => '2027-01-31', 'rate' => 4.5]);
        $this->income(100, more: ['ledger_account_id' => $euros->id, 'rate' => 4]);
        // The month end's rates are no money.
        app(Revaluation::class)->run($this->company, '2027-01', $this->keeper);

        $statement = $this->statement([['2027-01-11', 100], ['2027-01-20', 10]], account: $euros);
        $this->assertSame(1, $this->reconciliation->matchSuggested($statement, $this->keeper));
        $this->reconciliation->enter($statement, $statement->lines()->open()->first(), ['ledger_account_id' => $this->key('fee_income'), 'rate' => 4.2], $this->keeper);
        $summary = $this->reconciliation->summary($statement);
        $this->assertSame([110.0, 110.0, 0, 0.0], [$summary['bank'], $summary['books'], $summary['open'], $summary['in_transit']]);
        $this->reconciliation->close($statement, $this->keeper);
        $this->assertSame(442.0, $this->balance($euros->id));
    }

    public function test_the_statement_goes_through_its_page(): void
    {
        $this->income(1000);
        // Livewire clears uploads older than a day: by the test's clock, a file just written is.
        Carbon::setTestNow();
        $csv = "Date,Description,Debit,Credit,Balance\n10/01/2027,Transfer in,,1000,1000\n12/01/2027,Service fee,10.50,,989.50\n14/01/2027,Client pays,,50,1039.50\n";

        Livewire::test(ListBankStatements::class)
            ->callAction('bringIn', ['company_id' => $this->company->id, 'ledger_account_id' => $this->bank->id, 'file' => UploadedFile::fake()->createWithContent('january.csv', $csv), 'ends_on' => '2027-01-31'])
            ->assertHasNoFormErrors();
        $statement = BankStatement::query()->sole();
        [$first, $second, $third] = $statement->lines->all();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Livewire::test(ListBankStatements::class)->assertCanSeeTableRecords([$statement]);

        $page = Livewire::test(ViewBankStatement::class, ['record' => $statement->id])
            ->assertCanSeeTableRecords([$first, $second, $third])
            ->assertActionVisible('take_suggestions')
            ->callAction('take_suggestions')
            ->assertActionHidden(TestAction::make('accept')->table($second))
            ->callAction(TestAction::make('enter')->table($second), ['vat_code' => 'standard'])->assertHasNoFormErrors();
        // Its account was guessed from the bank's words, its VAT taken out of it.
        $this->assertSame([10.0, 0.5], [$this->balance('bank_charges'), $this->balance('vat_recoverable')]);
        $page->callAction(TestAction::make('from_before')->table($third))
            ->callAction(TestAction::make('unmatch')->table($third));
        $this->assertTrue($third->refresh()->isOpen());
        $this->income(50, '2027-01-14');
        $entry = $this->reconciliation->uncleared($statement)->first();
        $page->callAction(TestAction::make('choose')->table($third), ['entries' => [$entry->id]])->assertHasNoFormErrors()
            ->callAction('close_statement');
        $this->assertTrue($statement->refresh()->isClosed());
        $page->assertActionHidden('close_statement')->assertActionHidden('reopen_statement');

        $this->expense(5, '2027-01-30');
        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])->callAction('switch_side')->assertSee('-5.00');

        $this->manager->givePermissionTo(Permission::findOrCreate('Reopen:BankStatement', 'web'));
        $this->actingAs($this->manager);
        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])->callAction('reopen_statement');
        $this->assertFalse($statement->refresh()->isClosed());
        // Matching is not the manager's.
        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])->assertActionHidden('close_statement')->assertActionHidden('add_line');
        $this->actingAs($this->userWith())->get(ListBankStatements::getUrl())->assertForbidden();
    }

    public function test_the_banks_charges_are_told_from_fees_and_commission_paid(): void
    {
        $is = fn (string $description, float $amount = -10): bool => BankReconciliation::isBankCharge(new BankStatementLine(['description' => $description, 'amount' => $amount]));

        foreach (['SALARY ADVANCE CB CHARGES', 'CHEQUE BOOK ISSUANCE CHARGES', 'Bank charge', 'Transfer fee', 'رسوم بنكية', 'عمولة التحويل'] as $charge) {
            $this->assertTrue($is($charge), $charge);
        }
        foreach (['COMMISSION DIBIPP COMMISSION LAWYER ONE', 'OUTGOING DOMESTIC FUND TRANS CASE 1 2027 FEES', 'رسوم المحكمة'] as $paid) {
            $this->assertFalse($is($paid), $paid);
        }
        $this->assertFalse($is('CHARGES RETURNED', 10));
    }

    public function test_a_vat_return_is_paid_and_what_is_above_it_is_bank_charges(): void
    {
        $this->company->update(['vat_period_months' => 1]);
        $this->document(TradeDocumentKind::INVOICE, 20000);
        $returns = app(VatReturns::class);
        foreach (['2027-01-31', '2027-02-28'] as $end) {
            $return = $returns->file($this->company, Carbon::parse($end), Carbon::parse('2027-03-01'), null, $this->keeper);
        }
        $this->assertSame([1000.0, -1000.0], [$returns->owed($return), $this->balance('vat_due')]);
        $this->keeper->givePermissionTo(collect(['View:VatReturns', 'File:VatReturn'])->map(fn (string $name) => Permission::findOrCreate($name, 'web')));
        $bank = $this->bank('1191');

        // A part of it: the rest is still due, and no charge.
        $page = Livewire::test(VatReturnsPage::class)->set('filters.period', '2027-02-28')
            ->callAction('pay', ['ledger_account_id' => $bank->id, 'date' => '2027-03-05', 'amount' => 400])->assertHasNoFormErrors()->assertNotified(__('Sent for approval.'));
        $part = MoneyEntry::sole();
        $this->assertSame([BookEntryStatus::AWAITING_APPROVAL, 600.0, 1], [$part->status, $returns->owed($return), $part->lines()->count()]);
        $this->assertRefused(fn () => $returns->withdraw($return, $this->manager, 'x'));

        // The rest as the bank's statement has it, with the bank's charge in it.
        $line = ['date' => Carbon::parse('2027-03-08'), 'description' => 'FTA', 'reference' => 'GIBAN-1', 'amount' => -603.15];
        $statement = $this->reconciliation->bringIn($this->company, $bank, collect([$line]), Carbon::parse('2027-03-01'), Carbon::parse('2027-03-10'), 1000, 396.85, $this->keeper);
        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])
            ->callAction(TestAction::make('enter')->table($statement->lines()->sole()), ['vat_return_id' => $return->id])->assertHasNoFormErrors();
        $rest = MoneyEntry::query()->latest('id')->first();
        $this->assertSame([603.15, [600.0, 3.15], 0.0], [(float) $rest->amount, $rest->lines->map(fn ($line): float => (float) $line->net)->all(), $returns->owed($return)]);

        foreach ([$part, $rest] as $entry) {
            $money = app(MoneyEntries::class);
            $money->post($money->approve($entry->refresh(), $this->manager), $this->keeper);
        }
        $this->assertSame([0.0, 3.15, -1003.15], [$this->balance('vat_due'), $this->balance('bank_charges'), $this->balance($bank->id)]);
        $this->assertCount(1, $this->reconciliation->suggestions($statement));
        $this->assertRefused(fn () => $returns->pay($return, $bank, 5, now(), null, $this->keeper));
        $page->set('filters.period', '2027-02-28')->assertActionHidden('pay')->assertSee(__('Paid, or its payment is prepared.'));
    }
}
