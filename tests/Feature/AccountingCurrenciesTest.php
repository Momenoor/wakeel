<?php

namespace Tests\Feature;

use App\Enums\JournalVoucherKind;
use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Mms\Pages\Accounting\GeneralLedger;
use App\Filament\Mms\Pages\Accounting\Receivables;
use App\Filament\Mms\Resources\ExchangeRates\Pages\ManageExchangeRates;
use App\Filament\Mms\Resources\JournalVouchers\Pages\CreateJournalVoucher;
use App\Filament\Mms\Resources\JournalVouchers\Pages\ListJournalVouchers;
use App\Filament\Mms\Resources\JournalVouchers\Pages\ViewJournalVoucher;
use App\Filament\Mms\Resources\MoneyEntries\Pages\CreateReceipt;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListReceipts;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ViewReceipt;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListTaxInvoices;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewTaxInvoice;
use App\Models\ExchangeRate;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\MoneyEntry;
use App\Models\TradeDocument;
use App\Models\VatEntry;
use App\Services\Accounting\Ageing;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\Revaluation;
use App\Services\Accounting\TradeDocuments;
use App\Services\Accounting\Transfers;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Invoices, bills, money and bank accounts in other currencies: each in its own, and the books in dirhams. */
class AccountingCurrenciesTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    private const EURO = ['currency' => 'EUR', 'rate' => 4];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
    }

    protected function tearDown(): void
    {
        // Whatever happened, every voucher balances, and its lines add up to it.
        foreach (JournalVoucher::query()->with('lines')->get() as $voucher) {
            $this->assertSame(0, JournalVoucher::fils($voucher->lines->sum('debit') - $voucher->lines->sum('credit')), $voucher->description);
        }
        parent::tearDown();
    }

    public function test_the_last_rate_entered_until_a_day_is_its_rate(): void
    {
        $rates = app(ExchangeRates::class);
        ExchangeRate::create(['currency' => 'EUR', 'date' => '2027-01-01', 'rate' => 3.9]);
        ExchangeRate::create(['currency' => 'EUR', 'date' => '2027-02-10', 'rate' => 4.05]);

        $this->assertSame([3.9, 4.05, 4.05, null], array_map(fn (string $day): ?float => $rates->on('EUR', Carbon::parse($day)), ['2027-02-09', '2027-02-10', '2027-03-01', '2026-12-31']));
        // The dollar is held at one rate; the dirham is itself.
        $this->assertSame([3.6725, 1.0, null], [$rates->on('USD', now()), $rates->on('AED', now()), $rates->on('GBP', now())]);
        $this->assertSame(367.25, $rates->convert(100, 'USD', 'AED', now()));
        $this->assertNull($rates->convert(100, 'GBP', 'AED', now()));
    }

    public function test_an_invoice_in_another_currency_is_in_the_books_in_dirhams(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, more: ['currency' => 'USD', 'rate' => 3.6725]);

        $this->assertSame([1050.0, 3672.5, 183.63, 3856.13], array_map(floatval(...), [$invoice->total, $invoice->base_net, $invoice->base_vat, $invoice->base_total]));
        $this->assertSame([3856.13, -3672.5, -183.63], [$this->balance('receivables', $this->client->id), $this->balance('fee_income'), $this->balance('vat_payable')]);
        $this->assertSame([1050.0, -1000.0], [$this->balance('receivables', inCurrency: true), $this->balance('fee_income', inCurrency: true)]);
        $this->assertSame([1050.0, 3856.13], [$invoice->openAmount(), $invoice->openInDirhams()]);
        // The VAT return is in dirhams.
        $this->assertSame([3672.5, 183.63], [(float) VatEntry::query()->sum('net'), (float) VatEntry::query()->sum('vat')]);
        // What customers owe too.
        $this->assertSame(3856.13, (float) DB::query()->fromSub(app(Ageing::class)->byParty($this->company->id, true, '2027-03-15'), 'owed')->value('total'));

        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 100, more: ['currency' => 'EUR', 'rate' => 0]), 'EUR');
        // A dirham one has no rate but one.
        $this->assertSame(1.0, (float) $this->document(TradeDocumentKind::INVOICE, 100, more: ['rate' => 5])->rate);
    }

    public function test_a_receipt_at_another_rate_leaves_an_exchange_gain_or_loss(): void
    {
        $euros = $this->bank('1190', 'EUR');
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, VatCode::ZERO, self::EURO);

        // Part of it at 4.10, into the euro account; the rest in dirhams.
        $receipt = $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 400], ['ledger_account_id' => $euros->id, 'rate' => 4.1]);
        $this->assertSame(['EUR', 400.0, 1640.0], [$receipt->currency, (float) $receipt->amount, (float) $receipt->base_amount]);
        $this->assertSame([1640.0, 400.0], [$this->balance($euros->id), $this->balance($euros->id, inCurrency: true)]);
        $this->assertSame([2400.0, -40.0], [$this->balance('receivables'), $this->balance('exchange_differences')]);
        $this->assertSame([600.0, 2400.0], [$invoice->openAmount(), $invoice->openInDirhams()]);

        $this->assertRefused(fn () => $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 2300]), 'EUR');
        $second = $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 2300, 'counter_amount' => 600]);
        $this->assertSame([0.0, 0.0, 0.0, 60.0], [$invoice->openAmount(), $invoice->openInDirhams(), $this->balance('receivables'), $this->balance('exchange_differences')]);
        $this->assertSame(0.0, $this->balance('receivables', inCurrency: true));
        $this->assertSame(2300.0, $this->balance('cash'));

        // Cancelled, it is owed again as it was.
        app(MoneyEntries::class)->cancel($second, $this->manager, now(), 'Returned');
        $this->assertSame([600.0, 2400.0, 2400.0, -40.0], [$invoice->openAmount(), $invoice->openInDirhams(), $this->balance('receivables'), $this->balance('exchange_differences')]);
        $this->assertSame(600.0, $this->balance('receivables', inCurrency: true));
        $this->assertRefused(fn () => $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 2700, 'counter_amount' => 601]));
    }

    public function test_the_last_of_an_invoice_takes_the_last_of_its_dirhams(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 100, VatCode::ZERO, ['currency' => 'USD', 'rate' => 3.6725]);

        foreach ([33.33, 33.33] as $part) {
            $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => round($part * 3.6725, 2), 'counter_amount' => $part]);
        }
        $note = app(TradeDocuments::class)->draftCredit($invoice, now(), 'Less');
        $this->assertSame(['USD', 3.6725], [$note->currency, (float) $note->rate]);
        $note->update(['description' => 'Less']);
        $note->lines()->delete();
        $note->lines()->create(['ledger_account_id' => $this->key('fee_income'), 'description' => 'Less', 'unit_price' => 33.34, 'vat_code' => VatCode::ZERO, 'vat' => 0]);
        app(TradeDocuments::class)->total($note);
        app(TradeDocuments::class)->post($note->refresh(), $this->keeper);

        $this->assertSame([0.0, 0.0, 0.0], [$invoice->openAmount(), $invoice->openInDirhams(), $this->balance('receivables')]);
    }

    public function test_what_was_paid_ahead_is_used_at_its_own_rate(): void
    {
        $euros = $this->bank('1190', 'EUR');
        $ahead = ['ledger_account_id' => $this->key('customer_advances'), 'net' => 500, 'vat_code' => VatCode::OUT_OF_SCOPE];
        $this->moved(MoneyEntryKind::RECEIPT, $ahead, ['ledger_account_id' => $euros->id, 'rate' => 4.2, 'date' => '2027-02-01']);
        $this->moved(MoneyEntryKind::RECEIPT, [...$ahead, 'net' => 70], ['date' => '2027-02-01']);
        $money = app(MoneyEntries::class);
        $this->assertSame([500.0, 70.0], [$money->advanceOf($this->company->id, $this->client->id, 'EUR'), $money->advanceOf($this->company->id, $this->client->id)]);

        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, VatCode::ZERO, self::EURO);
        $money->useAdvance($invoice, 500, now(), $this->keeper);
        $this->assertSame([0.0, 500.0, 2000.0, -100.0], [$money->advanceOf($this->company->id, $this->client->id, 'EUR'), $invoice->openAmount(), $invoice->openInDirhams(), $this->balance('exchange_differences')]);
        $this->assertSame(-70.0, $this->balance('customer_advances'));

        $money->writeOff($invoice, 500, now(), 'Gone', $this->keeper);
        $this->assertSame([0.0, 2000.0, 0.0], [$invoice->openAmount(), $this->balance('bad_debts'), $this->balance('receivables')]);
    }

    public function test_a_bill_in_another_currency_is_paid_from_a_dirham_account(): void
    {
        $bill = $this->document(TradeDocumentKind::BILL, 200, VatCode::REVERSE_CHARGE, self::EURO);
        $this->assertSame([-800.0, 40.0, -40.0], [$this->balance('payables'), $this->balance('vat_recoverable'), $this->balance('vat_payable')]);

        $this->moved(MoneyEntryKind::PAYMENT, ['trade_document_id' => $bill->id, 'net' => 830, 'counter_amount' => 200]);
        $this->assertSame([0.0, 30.0, -830.0, 0.0], [$this->balance('payables'), $this->balance('exchange_differences'), $this->balance('cash'), $bill->openAmount()]);
    }

    public function test_money_goes_between_accounts_of_different_currencies(): void
    {
        $dollars = $this->bank('1190', 'USD');
        $euros = $this->bank('1191', 'EUR');
        $cash = LedgerAccount::system('cash');
        $transfers = app(Transfers::class);
        $by = $this->keeper;

        $voucher = $transfers->record($this->company, $dollars, $cash, 1000, 3660, now(), 'X-1', null, $by);
        $this->assertSame([JournalVoucherKind::TRANSFER, true], [$voucher->kind, $voucher->isPosted()]);
        $this->assertSame([-3660.0, -1000.0, 3660.0], [$this->balance($dollars->id), $this->balance($dollars->id, inCurrency: true), $this->balance('cash')]);

        $transfers->record($this->company, $dollars, $euros, 100, 90, now(), null, null, $by);
        $this->assertSame([367.25, 90.0], [$this->balance($euros->id), $this->balance($euros->id, inCurrency: true)]);

        $this->assertRefused(fn () => $transfers->record($this->company, $euros, $dollars, 10, 11, now(), null, null, $by), 'EUR');
        $this->assertRefused(fn () => $transfers->record($this->company, $dollars, $cash, 10, null, now(), null, null, $by));
        $this->assertRefused(fn () => $transfers->record($this->company, $cash, $cash, 10, null, now(), null, null, $by));
        $this->assertRefused(fn () => $transfers->record($this->company, $cash, LedgerAccount::system('receivables'), 10, null, now(), null, null, $by));
    }

    public function test_a_months_end_is_counted_at_its_rate_and_taken_back(): void
    {
        $euros = $this->bank('1190', 'EUR');
        $this->document(TradeDocumentKind::INVOICE, 1000, VatCode::ZERO, self::EURO);
        $this->moved(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('fee_income'), 'net' => 100, 'vat_code' => VatCode::OUT_OF_SCOPE], ['ledger_account_id' => $euros->id, 'rate' => 4]);
        $this->assertRefused(fn () => app(Revaluation::class)->run($this->company, '2027-02', $this->keeper), 'EUR');
        ExchangeRate::create(['currency' => 'EUR', 'date' => '2027-02-28', 'rate' => 4.5]);

        $voucher = app(Revaluation::class)->run($this->company, '2027-02', $this->keeper);
        $until = fn (string $account, string $day): float => (float) JournalLine::query()->where('ledger_account_id', $this->key($account))->whereRelation('voucher', 'date', '<=', $day.' 23:59:59')->sum(DB::raw('debit - credit'));
        $this->assertSame('2027-02-28', $voucher->date->toDateString());
        $this->assertSame([4500.0, -550.0], [$until('receivables', '2027-02-28'), $until('exchange_differences', '2027-02-28')]);
        $this->assertSame([4000.0, 0.0, 400.0], [$this->balance('receivables'), $this->balance('exchange_differences'), $this->balance($euros->id)]);
        $this->assertSame(100.0, $this->balance($euros->id, inCurrency: true));
        // Nothing changed since: nothing to do.
        $this->assertNull(app(Revaluation::class)->run($this->company, '2027-02', $this->keeper));
    }

    public function test_an_account_in_another_currency_wants_its_amount(): void
    {
        $euros = $this->bank('1190', 'EUR');
        $draft = function (?float $amount) use ($euros): JournalVoucher {
            $voucher = JournalVoucher::create(['company_id' => $this->company->id, 'date' => '2027-02-01', 'description' => 'By hand']);
            $voucher->lines()->create(['ledger_account_id' => $this->key('cash'), 'debit' => 400]);
            $voucher->lines()->create(['ledger_account_id' => $euros->id, 'credit' => 400, 'currency_amount' => $amount]);

            return $voucher;
        };
        $this->assertRefused(fn () => app(JournalVouchers::class)->submit($draft(null)), 'EUR');
        $voucher = $draft(100);
        // On the side of its dirhams.
        $this->assertSame(['EUR', -100.0], [$voucher->lines[1]->currency, (float) $voucher->lines[1]->currency_amount]);
        app(JournalVouchers::class)->submit($voucher);

        $this->assertRefused(fn () => $euros->update(['currency' => 'USD']));
        $income = LedgerAccount::system('fee_income');
        $income->update(['currency' => 'EUR']);
        $this->assertNull($income->currency);
        $this->assertNull($this->bank('1192', 'AED')->currency);
    }

    public function test_the_screens_show_both_amounts(): void
    {
        $euros = $this->bank('1190', 'EUR');
        ExchangeRate::create(['currency' => 'EUR', 'date' => '2027-01-01', 'rate' => 4]);
        $undo = Repeater::fake();

        Livewire::test(CreateTaxInvoice::class)
            ->fillForm(['company_id' => $this->company->id, 'party_id' => $this->client->id, 'date' => '2027-02-10', 'currency' => 'EUR'])
            ->assertSchemaStateSet(['rate' => '4.0000'])
            ->fillForm(['lines' => [['ledger_account_id' => $this->key('fee_income'), 'description' => 'Report', 'quantity' => 1, 'unit_price' => 1000, 'vat_code' => VatCode::STANDARD, 'vat' => 50]]])
            ->call('create')->assertHasNoFormErrors();
        $invoice = TradeDocument::query()->latest('id')->first();
        $this->assertSame(['EUR', 4200.0], [$invoice->currency, (float) $invoice->base_total]);

        Livewire::test(ViewTaxInvoice::class, ['record' => $invoice->id])->callAction('post')->assertHasNoErrors()
            ->assertSee('EUR 1,050.00')->assertSee('4,200.00')
            ->callAction('settle', ['amount' => 525, 'date' => '2027-02-20', 'ledger_account_id' => $this->key('cash'), 'method' => 'transfer', 'moved' => 2150])->assertHasNoFormErrors();
        $this->assertSame([525.0, 2100.0, -50.0], [$invoice->refresh()->openAmount(), $invoice->openInDirhams(), $this->balance('exchange_differences')]);

        Livewire::test(CreateReceipt::class)
            ->fillForm(['company_id' => $this->company->id, 'party_id' => $this->client->id, 'date' => '2027-02-21', 'ledger_account_id' => $euros->id, 'method' => 'transfer'])
            ->assertSchemaStateSet(['rate' => '4.0000'])
            ->fillForm(['lines' => [['trade_document_id' => $invoice->id, 'net' => 25]]])
            ->call('create')->assertHasNoFormErrors();
        $receipt = MoneyEntry::query()->latest('id')->first();
        $this->assertSame(['EUR', 100.0], [$receipt->currency, (float) $receipt->base_amount]);
        Livewire::test(ViewReceipt::class, ['record' => $receipt->id])->callAction('post')->assertSee('EUR 25.00');
        Livewire::test(ListReceipts::class)->assertCanSeeTableRecords([$receipt])->assertSee('EUR 25.00');
        Livewire::test(ListTaxInvoices::class)->assertCanSeeTableRecords([$invoice])->assertSee('EUR 500.00')->assertSee('2,000.00');

        $this->keeper->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), ['View:GeneralLedger', 'View:Receivables']));
        Livewire::withQueryParams(['account' => $euros->id])->test(GeneralLedger::class)->assertSee('EUR 25.00');
        Livewire::test(Receivables::class)->assertSee('2,000.00');
        Livewire::test(ViewJournalVoucher::class, ['record' => $receipt->refresh()->journal_voucher_id])->assertSee('EUR 25.00');

        $this->get(route('accounting.tax-invoice.print', $invoice))->assertOk()->assertSee('EUR 1,050.00')->assertSee('VAT in AED')->assertSee('AED 200.00')->assertSee('AED 4,200.00');
        $this->get(route('accounting.receipt.print', $receipt))->assertOk()->assertSee('EUR: Twenty-five.')->assertSee('1 EUR = AED 4.0000');

        Livewire::test(ListJournalVouchers::class)
            ->callAction('transfer', ['company_id' => $this->company->id, 'from_id' => $euros->id, 'to_id' => $this->key('cash'), 'date' => '2027-02-25', 'sent' => 25, 'got' => 99])->assertHasNoFormErrors();
        $this->assertSame(0.0, $this->balance($euros->id, inCurrency: true));

        Livewire::test(CreateJournalVoucher::class)
            ->fillForm(['company_id' => $this->company->id, 'date' => '2027-02-26', 'description' => 'By hand', 'lines' => [
                ['ledger_account_id' => $euros->id, 'debit' => 40, 'credit' => 0, 'currency_amount' => 10],
                ['ledger_account_id' => $this->key('cash'), 'debit' => 0, 'credit' => 40],
            ]])->call('create')->assertHasNoFormErrors();
        $this->assertSame(10.0, $this->balance($euros->id, inCurrency: true));

        Livewire::test(ManageExchangeRates::class)
            ->callAction('create', ['currency' => 'EUR', 'date' => '2027-01-01', 'rate' => 4])->assertHasFormErrors(['date']);
        Livewire::test(ManageExchangeRates::class)
            ->callAction('create', ['currency' => 'EUR', 'date' => '2027-02-28', 'rate' => 4.4])->assertHasNoFormErrors()
            ->callAction('revalue', ['company_id' => $this->company->id, 'month' => '2027-02'])->assertHasNoFormErrors();
        $this->assertTrue(JournalVoucher::query()->where('kind', 'revaluation')->exists());
        $undo();
    }
}
