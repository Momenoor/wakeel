<?php

namespace Tests\Feature;

use App\Enums\CashFlowClass;
use App\Enums\JournalVoucherKind;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Pages\Accounting\FinancialStatements as StatementsPage;
use App\Filament\Mms\Pages\Accounting\MatterProfit;
use App\Models\ExchangeRate;
use App\Models\FixedAsset;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\FixedAssets;
use App\Services\Accounting\JournalVouchers;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** The statements agree with the ledger and with each other. */
class AccountingStatementsTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
    }

    /** @param array<int|string, float> $lines by account, a debit above zero */
    private function voucher(string $date, array $lines, JournalVoucherKind $kind = JournalVoucherKind::MANUAL, ?int $matter = null, array $more = []): void
    {
        app(JournalVouchers::class)->record(null, $kind, $this->company, Carbon::parse($date), 'Test', null, collect($lines)
            ->map(fn (float $amount, int|string $account): array => ['account' => is_int($account) && $account < 1000 ? $account : $this->account((string) $account), 'amount' => $amount, 'matter' => $matter, ...($more[$account] ?? [])])->values()->all(), $this->keeper);
    }

    private function account(string $code): int
    {
        return (int) (LedgerAccount::query()->where('code', $code)->value('id') ?? $this->key($code));
    }

    /** @return array<string, list<float|null>> amounts by label, the last of each */
    private function amounts(array $rows): array
    {
        return collect($rows)->reject(fn (array $row): bool => $row['heading'])->mapWithKeys(fn (array $row): array => [$row['label'] => $row['amounts']])->all();
    }

    private function yearOfWork(): void
    {
        $partner = ['party' => $this->client->id];
        $this->voucher('2026-12-31', ['1110' => 10000, '3100' => -10000], JournalVoucherKind::OPENING);
        $this->voucher('2027-01-05', ['1210' => 8000, '4100' => -8000], more: ['1210' => $partner]);
        $this->voucher('2027-01-20', ['1110' => 5000, '1210' => -5000], more: ['1210' => $partner]);
        $this->voucher('2027-01-25', ['5310' => 1500, '1110' => -1500]);
        $this->voucher('2027-02-02', ['3200' => 1000, '1110' => -1000], more: ['3200' => $partner]);
        $this->voucher('2027-01-10', ['1520' => 3600, '1110' => -3600]);
        FixedAsset::create(['company_id' => $this->company->id, 'ledger_account_id' => $this->account('1520'), 'name' => 'Laptop', 'bought_on' => '2027-01-10', 'in_service_on' => '2027-01-10', 'cost' => 3600, 'life_months' => 36]);
        app(FixedAssets::class)->depreciate($this->company, '2027-01', $this->keeper);
    }

    public function test_the_income_statement_and_the_balance_sheet(): void
    {
        $this->yearOfWork();
        $statements = app(FinancialStatements::class);
        $income = $this->amounts($statements->income($this->company, [['2027-01-01', '2027-03-15'], ['2026-01-01', '2026-03-15']]));

        $this->assertSame([8000.0, null], $income['Total Income']);
        $this->assertSame([1600.0, null], $income['Total Expenses']);
        $this->assertSame([6400.0, null], $income['Profit (loss) of the period']);
        $this->assertArrayNotHasKey('Hospitality', $income);

        $sheet = $this->amounts($statements->position($this->company, [['2027-01-01', '2027-03-15'], ['2026-01-01', '2026-12-31'], ['2026-01-01', '2026-12-30']]));
        $this->assertSame([15400.0, 10000.0, null], $sheet['Total assets']);
        $this->assertSame($sheet['Total assets'], $sheet['Total liabilities and equity']);
        $this->assertSame([3500.0, 0.0, null], $sheet['Total Fixed assets']);
        $this->assertSame([6400.0, 0.0, null], $sheet['Profit (loss) of the year so far']);

        // A year later, that profit is in the retained earnings.
        $next = $this->amounts($statements->position($this->company, [['2028-01-01', '2028-01-31']]));
        $this->assertSame([[6400.0], [0.0], [15400.0]], [$next['Retained earnings'], $next['Profit (loss) of the year so far'], $next['Total assets']]);
    }

    public function test_the_cash_flow_explains_the_cash(): void
    {
        $this->yearOfWork();
        $dollars = $this->bank('1191', 'USD');
        ExchangeRate::create(['currency' => 'EUR', 'date' => '2027-01-01', 'rate' => 4]);
        // Paid in 100 dollars, and the rate alone added 5 dirhams to them.
        $this->voucher('2027-02-03', [$dollars->id => 367.25, '3100' => -367.25], more: [$dollars->id => ['currency' => 'USD', 'currency_amount' => 100]]);
        $this->voucher('2027-02-28', [$dollars->id => 5, $this->key('exchange_differences') => -5], JournalVoucherKind::REVALUATION, more: [$dollars->id => ['currency' => 'USD', 'currency_amount' => 0]]);
        app(FixedAssets::class)->dispose(FixedAsset::query()->sole(), Carbon::parse('2027-02-10'), 'Sold', $this->manager);
        $this->document(TradeDocumentKind::INVOICE, 3000, more: ['date' => '2027-02-10'], line: ['ledger_account_id' => $this->key('asset_disposal')]);

        $flow = $this->amounts(app(FinancialStatements::class)->cashFlow($this->company, [['2026-06-01', '2027-03-15']]));
        $expected = [
            'Depreciation, which takes no money' => 100.0,
            'Loss (gain) on assets sold' => 500.0,
            'Received for assets sold' => 3000.0,
            'Computers and software' => -3600.0,
            'Net cash from investing activities' => -600.0,
            'Capital' => 367.25,
            'Partner current account' => -1000.0,
            'Net cash from financing activities' => -632.75,
            'Exchange differences on the money held' => 5.0,
            'Increase (decrease) in cash' => -727.75,
            'Cash at the start' => 10000.0,
            'Cash at the end' => 9272.25,
        ];
        foreach ($expected as $label => $amount) {
            $this->assertSame([$amount], $flow[$label], $label);
        }
        $this->assertSame(-727.75, round($flow['Net cash from operating activities'][0] - 600 - 632.75 + 5, 2));

        // An account chosen to be elsewhere is there.
        LedgerAccount::query()->where('code', '3200')->sole()->update(['cash_flow' => CashFlowClass::OPERATING]);
        $this->app->forgetInstance(FinancialStatements::class);
        $moved = $this->amounts(app(FinancialStatements::class)->cashFlow($this->company, [['2027-01-01', '2027-03-15']]));
        $this->assertSame([[367.25], [-727.75]], [$moved['Net cash from financing activities'], $moved['Increase (decrease) in cash']]);
    }

    public function test_the_changes_in_equity_end_at_the_balance_sheet(): void
    {
        $this->yearOfWork();
        $rows = collect(app(FinancialStatements::class)->equity($this->company, ['2027-02-01', '2027-03-15']));

        $this->assertSame(['label' => 'Total equity', 'opening' => 16400.0, 'profit' => 0.0, 'moved' => -1000.0, 'closing' => 15400.0, 'total' => true], $rows->last());
        $this->assertSame(6400.0, $rows->firstWhere('label', 'Retained earnings, with the profit of the period')['opening']);
        $this->assertSame([], app(FinancialStatements::class)->equity($this->company, ['2026-01-01', '2026-12-31']));
    }

    public function test_the_profit_of_each_matter(): void
    {
        $matter = Matter::factory()->create(['year' => 2027, 'number' => 77]);
        $this->yearOfWork();
        $this->voucher('2027-02-05', ['1110' => 2000, '4100' => -2000], matter: $matter->id);
        $this->voucher('2027-02-06', ['5210' => 300, '1110' => -300], matter: $matter->id);
        $statements = app(FinancialStatements::class);

        $row = $statements->matters($this->company->id, '2027-01-01', '2027-12-31')->sole();
        $this->assertSame([$matter->id, 2000.0, 300.0, 1700.0], [$row->id, (float) $row->income, (float) $row->costs, (float) $row->profit]);
        $this->assertSame(['income' => 8000.0, 'costs' => 1600.0], $statements->ofNoMatter($this->company->id, '2027-01-01', '2027-12-31'));

        $this->actingAs($this->userWith('View:MatterProfit'));
        Livewire::test(MatterProfit::class)->assertSee('1,700.00')->assertSee('8,000.00')->sortTable('income')->assertCanSeeTableRecords([$row]);
    }

    public function test_the_page_shows_each_statement_and_exports_it(): void
    {
        $this->yearOfWork();
        $this->actingAs($this->userWith('View:FinancialStatements'));
        $page = Livewire::test(StatementsPage::class)->assertOk()->assertSee('6,400.00')->assertSee(__('Income statement'));

        foreach (['position' => '15,400.00', 'cash_flow' => __('Cash at the end'), 'equity' => __('Paid in (taken out)')] as $statement => $see) {
            $page->set('filters.statement', $statement)->assertSee($see);
        }
        $page->set('filters.statement', 'cash_flow')->set('filters.compare', 'period')->set('filters.from', '2027-02-01')->set('filters.until', '2027-02-28')
            // January is what February is compared with.
            ->assertSee('(1,000.00)')->assertSee('01/01/2027')
            ->callAction(TestAction::make('exportExcel')->table())->assertFileDownloaded();
        $page->set('filters.compare', 'none')->assertDontSee('01/01/2027');

        $this->actingAs($this->userWith())->get(StatementsPage::getUrl())->assertForbidden();
    }
}
