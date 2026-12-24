<?php

namespace Tests\Feature;

use App\Enums\JournalVoucherKind;
use App\Enums\LedgerAccountType;
use App\Filament\Mms\Pages\Accounting\QuickBooksImport as ImportPage;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\User;
use App\Services\Accounting\Books;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\QuickBooksImport;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Spatie\Permission\Models\Permission;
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

    private function accountsFile(): string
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
        // Again: nobody twice.
        $this->assertSame(0, $this->import->importContacts($this->import->contacts($this->customersFile(), true), true)['added']);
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
