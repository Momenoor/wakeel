<?php

namespace Tests\Feature;

use App\Enums\JournalVoucherKind;
use App\Enums\LedgerAccountType;
use App\Enums\VatCode;
use App\Filament\Mms\Pages\Accounting\QuickBooksImport as ImportPage;
use App\Filament\Mms\Pages\Accounting\VatReturns as VatReturnsPage;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\User;
use App\Models\VatEntry;
use App\Services\Accounting\Books;
use App\Services\Accounting\BooksReset;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\QuickBooksFolder;
use App\Services\Accounting\QuickBooksImport;
use App\Services\Accounting\QuickBooksVat;
use App\Services\Accounting\VatReturns;
use App\Support\ScreenPermissions;
use Database\Seeders\AccountingBooksSeeder;
use DateTimeImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** QuickBooks' own exports — names and figures here made up — into the chart, the parties and the opening balances. */
class QuickBooksImportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $keeper;

    private QuickBooksImport $import;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-05 10:00:00');
        Filament::setCurrentPanel('mms');
        $this->company = Company::create(['name' => 'Office One', 'partner_id' => Party::create(['name' => 'Partner One'])->id]);
        app(Books::class)->start($this->company, Carbon::parse('2027-01-01'));
        $this->keeper = User::factory()->create();
        $this->actingAs($this->keeper);
        $this->import = app(QuickBooksImport::class);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    /** @param list<list<string|float|null>> $rows */
    private function sheet(array $rows): string
    {
        $path = $this->files[] = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('qb', true).'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        // Its exports open with a sheet of tips.
        $writer->addRow(Row::fromValues(['QuickBooks Desktop Export Tips']));
        $writer->addNewSheetAndMakeItCurrent();
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(fn ($cell) => $cell ?? '', $row)));
        }
        $writer->close();

        return $path;
    }

    private function accountsFile(array ...$more): string
    {
        return $this->sheet([
            ['Office One'], ['Account Listing'], [],
            [null, 'Account', null, 'Type', null, 'Balance Total', 'Accnt. #'],
            [null, "1100 \u{FFFD} Banks", null, 'Bank', null, 150, '1100'],
            [null, "1100 \u{FFFD} Banks:1101 \u{FFFD} Main bank", null, 'Bank', null, 100, '1101'],
            [null, '1300 · Cash Box', null, 'Bank', null, 50, '1300'],
            [null, "1200 \u{FFFD} Accounts Receivable", null, 'Accounts Receivable', null, 30, '1200'],
            [null, "1210 \u{FFFD} Accounts Receivable - USD", null, 'Accounts Receivable', null, 3, '1210'],
            [null, "2000 \u{FFFD} Accounts Payable", null, 'Accounts Payable', null, 40, '2000'],
            [null, 'Tax Account', null, 'Other Current Liability', null, 5, ''],
            [null, "3000 \u{FFFD} Share Holders Current Account", null, 'Equity', null, 5, '3000'],
            [null, "4000 \u{FFFD} Court Services Income", null, 'Income', null, null, '4000'],
            [null, "6000 \u{FFFD} Office costs", null, 'Expense', null, null, '6000'],
            [null, "5004 \u{FFFD} Discount on Sales", null, 'Cost of Goods Sold', null, null, '5004'],
            [null, "9000 \u{FFFD} Estimates", null, 'Non-Posting', null, null, '9000'],
            ...$more,
        ]);
    }

    private function customersFile(float $second = -10): string
    {
        return $this->sheet([
            [null, 'Customer', null, 'Bill to', null, 'Main Phone', null, 'Balance Total'],
            [null, 'Client One', null, 'Dubai', null, '04 000 0000', null, 40],
            [null, 'Client Two', null, 'Client Two', null, null, null, $second],
            [null, 'Client Three', null, null, null, null, null, 0],
        ]);
    }

    private function suppliersFile(): string
    {
        return $this->sheet([[null, 'Supplier', null, 'Bill from', null, 'Main Phone', null, 'Balance Total'], [null, 'Supplier One', null, null, null, null, null, 40]]);
    }

    private function trialFile(string $asOf = 'As of December 31, 2026', float $bank = 100): string
    {
        return $this->sheet([
            [null, 'Office One'], [null, 'Trial Balance'], [null, $asOf], [],
            [null, null, 'Debit', null, 'Credit'],
            [null, "1100 \u{FFFD} Banks", 50, null, null],
            [null, "1100 \u{FFFD} Banks:1101 \u{FFFD} Main bank", $bank, null, null],
            [null, "1200 \u{FFFD} Accounts Receivable", 30, null, null],
            [null, "1210 \u{FFFD} Accounts Receivable - USD", 3, null, null],
            [null, "2000 \u{FFFD} Accounts Payable", null, null, 40],
            [null, 'Tax Account', null, null, 5],
            [null, "3000 \u{FFFD} Share Holders Current Account", null, null, 138],
            ['TOTAL', null, 183, null, 183],
        ]);
    }

    private function bringInChart(): void
    {
        $accounts = $this->import->accounts($this->accountsFile());
        $this->import->importChart($accounts, $this->import->suggest($accounts));
    }

    private function assertRefused(callable $step, string $why): void
    {
        try {
            $step();
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString($why, $refusal->getMessage());

            return;
        }
        $this->fail('Not refused.');
    }

    public function test_the_chart_takes_their_numbers_and_wakeels_accounts_become_theirs(): void
    {
        $keys = LedgerAccount::query()->whereNotNull('system_key')->pluck('id', 'system_key')->all();
        $this->bringInChart();

        // Every account Wakeel posts to is still there, the same one.
        $this->assertEquals($keys, LedgerAccount::query()->whereNotNull('system_key')->pluck('id', 'system_key')->all());
        $this->assertSame(['1200', '2000', '4000', '3000', '1300'], array_map(fn (string $key): string => LedgerAccount::system($key)->code, ['receivables', 'payables', 'fee_income', LedgerAccount::PARTNER_CURRENT, 'cash']));

        // Less income in Wakeel's chart, an expense in theirs: theirs is kept.
        $this->assertSame(['5004', LedgerAccountType::EXPENSE], [LedgerAccount::system('discounts')->code, LedgerAccount::system('discounts')->type]);

        $bank = LedgerAccount::query()->where('code', '1101')->sole();
        $this->assertSame(['Main bank', true, '1100', LedgerAccountType::ASSET], [$bank->name, $bank->holds_money, $bank->parent->code, $bank->type]);
        $this->assertTrue($bank->parent->is_group);
        $this->assertSame(0, LedgerAccount::query()->where('code', '9000')->count());
        $this->assertSame(0, LedgerAccount::query()->where('code', 'like', '~%')->count());
        // Every account under one of its own type, up to the five headings.
        foreach (LedgerAccount::query()->with('parent')->get() as $account) {
            $this->assertSame($account->type, ($account->parent ?? $account)->type, $account->code);
        }
        $this->assertSame(5, LedgerAccount::query()->whereNull('parent_id')->count());

        // Once the books are in use, no more.
        $voucher = JournalVoucher::create(['company_id' => $this->company->id, 'date' => '2027-01-02', 'description' => 'x']);
        $voucher->lines()->create(['ledger_account_id' => $bank->id, 'debit' => 1, 'credit' => 0]);
        $this->assertRefused($this->bringInChart(...), __('The chart is in use already: accounts are added to it by hand.'));
    }

    public function test_a_wrong_match_or_file_is_refused_and_changes_nothing(): void
    {
        $before = LedgerAccount::query()->orderBy('id')->pluck('code', 'id')->all();
        $accounts = $this->import->accounts($this->accountsFile());

        $this->assertRefused(fn () => $this->import->importChart($accounts, ['cash' => '4000']), '4000');
        $this->assertRefused(fn () => $this->import->importChart($accounts, ['cash' => '1300', 'cheques_in_hand' => '1300']), __('Two of Wakeel\'s accounts are matched to the same account.'));
        $this->assertRefused(fn () => $this->import->accounts($this->customersFile()), __('This is not the report expected here: its columns were not found.'));
        $this->assertSame($before, LedgerAccount::query()->orderBy('id')->pluck('code', 'id')->all());
    }

    public function test_contacts_use_the_parties_already_here(): void
    {
        $here = Party::create(['name' => 'CLIENT  one', 'address' => 'Sharjah', 'role' => [['role' => 'expert']]]);
        $done = $this->import->importContacts($this->import->contacts($this->customersFile(), true), true);

        $this->assertSame([2, $here->id], [$done['added'], $done['ids']['Client One']]);
        $this->assertSame('Sharjah', $here->refresh()->address);
        $roles = json_decode((string) $here->getRawOriginal('role'), true);
        $this->assertContains('customer', array_column($roles, 'role'));
        // In Arabic here, with its name in English.
        $arabic = Party::create(['name' => 'العميل الرابع', 'name_en' => 'Client Four LLC']);
        $this->assertSame(['Client Four' => $arabic->id], $this->import->importContacts(collect([['name' => 'Client Four', 'address' => null, 'phone' => null, 'balance' => 0.0]]), true)['ids']);
        // Again: nobody twice.
        $this->assertSame(0, $this->import->importContacts($this->import->contacts($this->customersFile(), true), true)['added']);
    }

    public function test_the_list_with_all_columns_gives_the_tax_number_address_email_and_currency(): void
    {
        $path = $this->sheet([
            ['Active Status', 'Customer', 'Currency', 'Balance', 'Balance Total', 'Balance (AED)', 'Balance Total (AED)', 'Company', 'Main Phone', 'Fax', 'Alt. Phone', 'Main Email', 'Bill to 1', 'Bill to 2', 'Bill to 3', 'VAT Registration Number', 'Terms'],
            ['Active', 'Client One', 'AED', 5, 5, 5, 5, 'Client One LLC', '04 000 0000', '04 111 1111', '050 000 0000', 'one@example.com', 'Client One LLC', 'Office 1,', 'Dubai', '100000000000003', 'Net 30'],
            ['Active', 'Client Two', 'USD', -10, -10, -36.72, -36.72, '', '', '', '', 'not an email', '', '', '', 'TRN 1002', ''],
            ['Active', 'Client Three', 'AED', 0, 0, 0, 0, '', '05', '', '', 'three@example.com', 'Ajman', '', '', '100000000000011', ''],
        ]);
        $here = Party::create(['name' => 'Client Three', 'address' => 'Sharjah', 'phone' => ['06']]);
        $contacts = $this->import->contacts($path, true);
        $done = $this->import->importContacts($contacts, true);

        $one = Party::query()->where('name', 'Client One')->sole();
        $this->assertSame(['100000000000003', 'Office 1, Dubai', ['04 000 0000', '050 000 0000'], ['one@example.com'], '04 111 1111'], [$one->trn, $one->address, $one->phone, $one->email, $one->fax]);
        // What a party has stays; what it lacks is taken.
        $here->refresh();
        $this->assertSame(['100000000000011', 'Sharjah', ['06'], ['three@example.com']], [$here->trn, $here->address, $here->phone, $here->email]);
        // A number that is none is left out, and said.
        $this->assertNull(Party::query()->where('name', 'Client Two')->sole()->trn);
        $this->assertCount(1, $done['notes']);
        $this->assertStringContainsString('Client Two (TRN 1002)', $done['notes'][0]);

        // Its currency from the list: the dirhams of the trial balance, else the list's, and what is given before both.
        $trial = fn (array ...$rows): array => ['rows' => collect($rows)];
        $usd = ['code' => '1210', 'name' => 'Accounts Receivable - USD', 'amount' => -37.0];
        $this->assertSame(['Client Two' => ['currency' => 'USD', 'dirhams' => 37.0]], $this->import->inOthers($trial($usd), collect(), $contacts));
        $this->assertSame(36.72, $this->import->inOthers($trial(), collect(), $contacts)['Client Two']['dirhams']);
        $this->assertSame(40.0, $this->import->inOthers($trial($usd), collect(['Client Two' => ['currency' => 'USD', 'dirhams' => '40']]), $contacts)['Client Two']['dirhams']);
    }

    /** @param  list<list<string|float|null>>  $rows */
    private function vatFile(array ...$rows): string
    {
        return $this->sheet([
            ['Office One'], ['VAT Detail Report'], ['As of December 31, 2026'],
            [null, 'Trans no', 'Type', 'Date', 'Num', 'Name', 'Source Name', 'Memo', 'Amount Difference', 'VAT Return Line', 'Net Amount', 'Debit', 'Credit'],
            ['Unassigned VAT amounts'],
            ...$rows,
        ]);
    }

    public function test_the_vat_report_fills_the_days_before_the_books_of_the_first_return(): void
    {
        $this->company->update(['vat_first_month' => 3]);
        $this->company->refresh();
        $day = fn (string $date): DateTimeImmutable => new DateTimeImmutable($date);
        $path = $this->vatFile(
            [null, '1', 'Deposit', $day('2026-12-01'), null, 'Tax Authority', null, 'AD Court Case#1/2026', 142.86, 'Unassigned VAT Amt.', null, null, 142.86],
            [null, '2', 'Cheque', $day('2026-12-21'), 'T1', 'Tax Authority', 'Tax Authority', 'Payment', -500, 'Unassigned VAT Amt.', null, 500, null],
            [null, '3', 'Bill', $day('2026-12-28'), null, 'Supplier One', 'Supplier One', null, 200, 'Purchases', null, 200, null],
            [null, '4', 'Invoice', $day('2026-12-14'), 'A-1', 'Tax Authority', 'Client One', 'VAT collected', 50, 'VAT On Sales', 1000, null, 50],
            [null, '5', 'Credit Note', $day('2026-12-15'), 'C-1', 'Tax Authority', 'Client One', 'VAT collected', -5, 'VAT On Sales', 100, 5, null],
            [null, '3', 'Bill', $day('2026-12-28'), null, 'Tax Authority', 'Supplier One', 'VAT paid', 10, 'VAT On Purchases', 200, 10, null],
            [null, '6', 'Invoice', $day('2026-11-30'), 'A-0', 'Tax Authority', 'Client One', 'VAT collected', 7, 'VAT On Sales', 140, null, 7],
        );
        $vat = app(QuickBooksVat::class);
        $read = $vat->read($path);
        $this->assertSame(500.0, $read['payments']);
        // It has debits and credits, and is no trial balance.
        $this->assertRefused(fn () => $this->import->trialBalance($path), __('This is not the report expected here: its columns were not found.'));

        $returns = app(VatReturns::class);
        $returns->addFromBefore($this->company, VatEntry::OUTPUT, VatCode::STANDARD, 1, 1, Carbon::parse('2026-12-31'), 'By hand');
        $this->assertSame(['added' => 5 - 1, 'outside' => 1], $vat->bringIn($this->company, $read['entries']));
        // Again: in its place, not twice.
        $vat->bringIn($this->company, $read['entries']);
        $boxes = $returns->boxes($this->company, Carbon::parse('2027-02-28'));
        // 142.86 of 3,000 received; 1,000 less 100 to clients.
        $this->assertSame([['net' => 2857.14, 'vat' => 142.86], ['net' => 900.0, 'vat' => 45.0], ['net' => 200.0, 'vat' => 10.0]], [$boxes['1a'], $boxes['1b'], $boxes['9']]);

        // Other periods: none of its days are of the first return.
        $this->company->update(['vat_first_month' => 1]);
        $this->assertRefused(fn () => $vat->bringIn($this->company->refresh(), $read['entries']), 'Change the periods');
        $this->assertSame(4, VatEntry::query()->count());
    }

    public function test_the_opening_balances_are_a_draft_with_what_each_party_owes(): void
    {
        $this->bringInChart();
        $bring = fn (string $trial, float $second = -10): array => $this->import->importOpening($this->company, $this->import->trialBalance($trial), $this->import->contacts($this->customersFile($second), true), $this->import->contacts($this->suppliersFile(), false), $this->keeper);

        $this->assertRefused(fn () => $bring($this->trialFile('As of November 30, 2026')), __('The trial balance is to be as of :date, the day before the books start.', ['date' => '']) === '' ? '' : '2026');
        $this->assertRefused(fn () => $bring($this->trialFile(bank: 99)), __('Debits and credits are not equal.'));

        $bring($this->trialFile());
        $done = $bring($this->trialFile());
        $voucher = JournalVoucher::query()->where('kind', JournalVoucherKind::OPENING->value)->sole();
        $this->assertTrue($voucher->isDraft());
        $this->assertSame([183.0 + 10, 183.0 + 10], [round((float) $voucher->lines()->sum('debit'), 2), round((float) $voucher->lines()->sum('credit'), 2)]);
        // 33 in the trial balance; 40 owed less 10 paid ahead: 3 of another currency.
        $this->assertCount(1, $done['notes']);
        $this->assertStringContainsString('3.00', $done['notes'][0]);

        $lines = JournalLine::query()->with('account')->get();
        $this->assertSame(10.0, (float) $lines->firstWhere('account.system_key', 'customer_advances')->credit);
        $this->assertSame('1100-00', $lines->first(fn (JournalLine $line): bool => (float) $line->debit === 50.0)->account->code);
        $this->assertSame($this->company->partner_id, $lines->firstWhere('account.system_key', LedgerAccount::PARTNER_CURRENT)->party_id);

        $documents = TradeDocument::query()->with('party')->orderBy('id')->get();
        $this->assertSame([['Client One', 40.0], ['Supplier One', 40.0]], $documents->map(fn (TradeDocument $document): array => [$document->party->name, $document->openAmount()])->all());
        $this->assertTrue($documents->every(fn (TradeDocument $document): bool => $document->is_opening && $document->isPosted()));

        // Approved and posted as any opening voucher; then it is not brought in again.
        $vouchers = app(JournalVouchers::class);
        $vouchers->submit($voucher->fresh());
        $this->assertRefused(fn () => $bring($this->trialFile()), __('The opening balances are waiting for approval. Return them to draft first.'));
        $vouchers->approve($voucher->fresh(), User::factory()->create());
        $vouchers->post($voucher->fresh(), $this->keeper);
        $this->assertRefused(fn () => $bring($this->trialFile()), __('The opening balances of this company are already posted. Reverse them first.'));
    }

    public function test_the_seeder_brings_the_books_up_to_date_from_the_private_folder(): void
    {
        Storage::fake('local');
        $put = function (string $name, string $path): void {
            Storage::disk('local')->put('quickbooks/'.$name, (string) file_get_contents($path));
            touch(QuickBooksFolder::path($name), time() + count(Storage::disk('local')->files('quickbooks')));
        };
        $seed = fn () => $this->seed(AccountingBooksSeeder::class);
        $this->company->update(['books_start_on' => null]);

        // A file missing: nothing at all is brought in.
        $put('one.xlsx', $this->accountsFile());
        $put('two.xlsx', $this->customersFile());
        $this->assertRefused($seed, 'Supplier Contact List');
        $this->assertSame([0, 0], [LedgerAccount::query()->where('code', '1101')->count(), Party::query()->where('name', 'Client One')->count()]);

        $put('three.xlsx', $this->suppliersFile());
        $put('four.xlsx', $this->trialFile());
        // Paid ahead in dollars: 10 of them, 3 dirhams in the trial balance.
        Storage::disk('local')->put('quickbooks/other-currencies.csv', "Name,Currency,Dirhams\nClient Two,USD,7\n");
        $seed();
        $this->assertSame('2027-01-01', $this->company->refresh()->books_start_on->toDateString());
        $voucher = JournalVoucher::query()->sole();
        $this->assertTrue($voucher->isDraft());
        $this->assertSame(['USD', 7.0, 10.0], (fn (JournalLine $line): array => [$line->currency, (float) $line->credit, abs((float) $line->currency_amount)])($voucher->lines()->whereNotNull('currency')->sole()));
        // 33 in the trial balance, 40 owed less 7: nothing over.
        $this->assertSame(0, $voucher->lines()->where('description', __('Difference between the list and the trial balance'))->count());

        // Newer files: the account opened since is added, the draft replaced, nobody twice.
        $parties = Party::query()->count();
        $accounts = LedgerAccount::query()->count();
        $put('newer.xlsx', $this->accountsFile([null, "1100 \u{FFFD} Banks:1102 \u{FFFD} Second bank", null, 'Bank', null, 0, '1102'], [null, '1300 · Cash Box:1301 · Till', null, 'Bank', null, 0, '1301']));
        $seed();
        $this->assertSame([$parties, $accounts + 2, 1], [Party::query()->count(), LedgerAccount::query()->count(), JournalVoucher::query()->count()]);
        $this->assertSame('1100', LedgerAccount::query()->where('code', '1102')->sole()->parent->code);
        $this->assertFalse(LedgerAccount::system('cash')->is_group);

        // Posted: left as it is.
        $vouchers = app(JournalVouchers::class);
        $vouchers->submit(JournalVoucher::query()->sole());
        $vouchers->approve(JournalVoucher::query()->sole(), User::factory()->create());
        $vouchers->post(JournalVoucher::query()->sole(), $this->keeper);
        $seed();
        $this->assertTrue(JournalVoucher::query()->sole()->isPosted());
    }

    private function putExports(): void
    {
        Storage::fake('local');

        foreach ([$this->accountsFile(), $this->customersFile(), $this->suppliersFile(), $this->trialFile()] as $number => $path) {
            Storage::disk('local')->put("quickbooks/{$number}.xlsx", (string) file_get_contents($path));
        }
    }

    public function test_the_update_fills_empty_books_from_the_folder(): void
    {
        $update = fn () => (require database_path('migrations/2020_01_01_000281_accounting_books_from_quickbooks.php'))->up();
        Exceptions::fake();

        Storage::fake('local');
        $update();
        $this->assertSame(0, JournalVoucher::query()->count());

        // A file missing: the update goes on, nothing is brought in, and it is reported.
        $this->putExports();
        Storage::disk('local')->delete('quickbooks/3.xlsx');
        $update();
        $this->assertSame([0, 0], [JournalVoucher::query()->count(), LedgerAccount::query()->where('code', '1101')->count()]);
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'Trial Balance'));

        $this->putExports();
        $update();
        $voucher = JournalVoucher::query()->sole();
        $this->assertTrue($voucher->isDraft());
        $this->assertSame([1, 2], [LedgerAccount::query()->where('code', '1101')->count(), TradeDocument::query()->count()]);

        // In use: left as they are, the draft not made again.
        $update();
        $this->assertSame($voucher->id, JournalVoucher::query()->sole()->id);
        Exceptions::assertReportedCount(1);
    }

    public function test_the_reset_empties_the_books_and_keeps_the_chart(): void
    {
        $this->putExports();
        $this->seed(AccountingBooksSeeder::class);
        $vouchers = app(JournalVouchers::class);
        $vouchers->submit(JournalVoucher::query()->sole());
        $vouchers->approve(JournalVoucher::query()->sole(), User::factory()->create());
        $opening = $vouchers->post(JournalVoucher::query()->sole(), $this->keeper);
        $vouchers->reverse($opening, $this->keeper, Carbon::parse('2026-12-31'), 'Wrong');
        $invoice = TradeDocument::query()->orderBy('id')->first();
        $invoice->replicate()->forceFill(['credits_id' => $invoice->id, 'number' => 'CN-1'])->save();
        $chart = LedgerAccount::query()->orderBy('id')->pluck('code', 'id')->all();
        $parties = Party::query()->count();

        $this->artisan('accounting:reset')->expectsConfirmation('Delete all of this, for every company?', 'no')->assertFailed();
        $this->assertSame([2, []], [JournalVoucher::query()->count(), Storage::disk('local')->files('backups')]);

        $this->artisan('accounting:reset')->expectsConfirmation('Delete all of this, for every company?', 'yes')->assertSuccessful();
        $this->assertSame([0, 0, 0], [JournalVoucher::query()->count(), JournalLine::query()->count(), TradeDocument::query()->count()]);
        $this->assertSame([$chart, $parties, null], [LedgerAccount::query()->orderBy('id')->pluck('code', 'id')->all(), Party::query()->count(), $this->company->refresh()->books_start_on]);
        $this->assertCount(1, array_filter(Storage::disk('local')->files('backups'), fn (string $file): bool => str_ends_with($file, '.sql.gz')));

        // And filled again at once: the same chart, nobody twice.
        $this->artisan('accounting:reset --seed --force --no-backup')->assertSuccessful();
        $this->assertTrue(JournalVoucher::query()->sole()->isDraft());
        $this->assertSame([$chart, $parties], [LedgerAccount::query()->orderBy('id')->pluck('code', 'id')->all(), Party::query()->count()]);

        // Filling them fails: nothing was deleted.
        Storage::disk('local')->delete('quickbooks/3.xlsx');
        $this->artisan('accounting:reset --seed --force --no-backup')->assertFailed();
        $this->assertSame(1, JournalVoucher::query()->count());
    }

    public function test_the_reset_deletes_each_table_of_the_books(): void
    {
        $tables = BooksReset::TABLES;
        // Each table that refers to the books goes with them, or lets go of them by itself.
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                if (in_array($key['foreign_table'], $tables, true) && ! in_array($table, $tables, true)) {
                    $this->assertSame('set null', $key['on_delete'], $table);
                }
                if (in_array($table, $tables, true) && in_array($key['foreign_table'], $tables, true) && $key['foreign_table'] !== $table && $key['on_delete'] === 'restrict') {
                    $this->assertLessThan(array_search($key['foreign_table'], $tables, true), array_search($table, $tables, true), "{$table} before {$key['foreign_table']}");
                }
            }
        }
    }

    public function test_balances_in_another_currency_share_the_dirhams_of_its_account(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('quickbooks/other-currencies.csv', "A,USD\nB,USD,\nC,USD\n");
        $list = collect([['name' => 'A', 'balance' => 100.0], ['name' => 'B', 'balance' => -20.0], ['name' => 'C', 'balance' => 0.01], ['name' => 'D', 'balance' => 5.0]]);
        $trial = ['rows' => collect([['code' => '1101', 'name' => 'Accounts Receivable - USD', 'amount' => 293.85]])];

        $others = app(QuickBooksFolder::class)->inOthers($trial, $list, collect());
        $this->assertEqualsCanonicalizing(['A', 'B', 'C'], array_keys($others));
        $this->assertSame(293.85, round($others['A']['dirhams'] - $others['B']['dirhams'] + $others['C']['dirhams'], 2));
        $this->assertSame(73.45, $others['B']['dirhams']);

        $this->assertRefused(fn () => app(QuickBooksFolder::class)->inOthers(['rows' => collect()], $list), 'other-currencies.csv');
    }

    public function test_the_page_fills_the_books_from_all_files_at_once(): void
    {
        Carbon::setTestNow();
        Storage::fake('local');
        $this->keeper->givePermissionTo(Permission::findOrCreate('View:QuickBooksImport', 'web'), Permission::findOrCreate('ViewAny:JournalVoucher', 'web'));
        Livewire::test(ImportPage::class)->assertActionHidden('fillBooks');
        $this->keeper->assignRole(Role::findOrCreate('super-admin', 'web'));

        $upload = fn (string $path, string $name): UploadedFile => UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
        $files = fn (): array => [
            $upload($this->accountsFile(), 'Account Listing.xlsx'), $upload($this->customersFile(), 'Customer Contact List.xlsx'),
            $upload($this->suppliersFile(), 'Supplier Contact List.xlsx'), $upload($this->trialFile(), 'Trial Balance.xlsx'),
            UploadedFile::fake()->createWithContent('others.csv', "Client Two,USD,7\n"),
        ];
        // In use, on the starting chart: a payment entered to try it.
        $voucher = JournalVoucher::create(['company_id' => $this->company->id, 'date' => '2027-01-02', 'description' => 'Trial']);
        $voucher->lines()->create(['ledger_account_id' => LedgerAccount::system('cash')->id, 'debit' => 1, 'credit' => 0]);

        // Not emptied, or with no backup of the last hour: nothing is changed.
        Livewire::test(ImportPage::class)->callAction('fillBooks', ['files' => $files()])->assertNotified(__('Could not continue'));
        Livewire::test(ImportPage::class)->callAction('fillBooks', ['files' => $files(), 'reset' => true])->assertNotified(__('Could not continue'));
        $this->assertSame('Trial', JournalVoucher::query()->sole()->description);
        Livewire::test(ImportPage::class)->callAction('fillBooks', ['files' => [UploadedFile::fake()->create('x.pdf')], 'reset' => true])->assertHasFormErrors(['files']);

        Storage::disk('local')->put('backups/wakeel-20270105-100000.sql.gz', 'x');
        // A file missing after the books are emptied: all of it is undone.
        Storage::disk('local')->deleteDirectory('quickbooks');
        Livewire::test(ImportPage::class)->callAction('fillBooks', ['files' => array_slice($files(), 0, 2), 'reset' => true])->assertNotified(__('Could not continue'));
        $this->assertSame('Trial', JournalVoucher::query()->sole()->description);

        Livewire::test(ImportPage::class)->callAction('fillBooks', ['files' => $files(), 'reset' => true])->assertHasNoFormErrors()->assertRedirect();
        $opening = JournalVoucher::query()->sole();
        $this->assertSame([JournalVoucherKind::OPENING, true], [$opening->kind, $opening->isDraft()]);
        $this->assertSame(1, $opening->lines()->where('currency', 'USD')->count());
        $this->assertSame('1200', LedgerAccount::system('receivables')->code);
    }

    public function test_the_vat_page_takes_the_report(): void
    {
        Carbon::setTestNow();
        $this->company->update(['books_start_on' => now()->startOfMonth(), 'vat_period_months' => 3, 'vat_first_month' => now()->subMonthNoOverflow()->month % 3 ?: 3]);
        $this->keeper->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), ['View:VatReturns', ScreenPermissions::FILE_VAT_RETURN]));
        $before = new DateTimeImmutable(now()->startOfMonth()->subDay()->toDateString());
        $file = $this->vatFile([null, '4', 'Invoice', $before, 'A-1', 'Tax Authority', 'Client One', 'VAT collected', 50, 'VAT On Sales', 1000, null, 50]);

        Livewire::test(VatReturnsPage::class)
            ->callAction('from_quickbooks', ['file' => UploadedFile::fake()->createWithContent('VAT.xlsx', (string) file_get_contents($file))])
            ->assertHasNoFormErrors()->assertNotified()->assertSee('A-1');
        $this->assertSame([1000.0, 50.0], [(float) VatEntry::query()->sole()->net, (float) VatEntry::query()->sole()->vat]);
    }

    public function test_the_page_brings_in_each_file(): void
    {
        // Livewire clears uploads older than a day: by the test's clock, a file just written is.
        Carbon::setTestNow();
        $this->assertFalse(ImportPage::canAccess());
        $this->keeper->givePermissionTo(Permission::findOrCreate('View:QuickBooksImport', 'web'), Permission::findOrCreate('View:JournalVoucher', 'web'));
        $upload = fn (string $path): UploadedFile => UploadedFile::fake()->createWithContent('export.xlsx', (string) file_get_contents($path));

        Livewire::test(ImportPage::class)->assertOk()
            ->mountAction('importChart')
            // As the browser does: chosen, and the matches are suggested.
            ->set('mountedActions.0.data.accounts', $upload($this->accountsFile()))
            ->assertSet('mountedActions.0.data.matches.receivables', '1200')
            ->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame('1200', LedgerAccount::system('receivables')->code);

        Livewire::test(ImportPage::class)
            ->callAction('importContacts', ['customers' => $upload($this->customersFile())])->assertHasNoFormErrors();
        $this->assertSame(1, Party::query()->where('name', 'Client Three')->count());

        Livewire::test(ImportPage::class)
            ->callAction('importOpening', ['company_id' => $this->company->id, 'trial' => $upload($this->trialFile()), 'customers' => $upload($this->customersFile()), 'suppliers' => $upload($this->suppliersFile())])
            ->assertHasNoFormErrors()->assertRedirect();
        $this->assertSame(1, JournalVoucher::query()->count());
    }
}
