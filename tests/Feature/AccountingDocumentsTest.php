<?php

namespace Tests\Feature;

use App\Enums\BookEntryStatus;
use App\Enums\CreditReason;
use App\Enums\FeeType;
use App\Enums\MoneyEntryKind;
use App\Enums\MoneyMethod;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Mms\Pages\Accounting\Customers;
use App\Filament\Mms\Pages\Accounting\MatterMoney;
use App\Filament\Mms\Pages\Accounting\Payables;
use App\Filament\Mms\Pages\Accounting\Receivables;
use App\Filament\Mms\Pages\Accounting\Suppliers;
use App\Filament\Mms\Pages\Accounting\VatReturns as VatReturnsPage;
use App\Filament\Mms\Resources\Companies\Pages\EditCompany;
use App\Filament\Mms\Resources\MoneyEntries\Pages\CreateSupplierPayment;
use App\Filament\Mms\Resources\MoneyEntries\Pages\EditSupplierPayment;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListReceipts;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListSupplierPayments;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ViewReceipt;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ViewSupplierPayment;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\EditTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListSupplierBills;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListTaxInvoices;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewTaxInvoice;
use App\Models\Allocation;
use App\Models\Company;
use App\Models\Court;
use App\Models\Fee;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\MoneyEntry;
use App\Models\Party;
use App\Models\SignatureStamp;
use App\Models\TradeDocument;
use App\Models\User;
use App\Models\VatEntry;
use App\Models\VatReturn;
use App\Services\Accounting\Ageing;
use App\Services\Accounting\Books;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\MatterCollections;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\TradeDocuments;
use App\Services\Accounting\VatReturns;
use App\Services\MMS\FeeCreditNotes;
use App\Support\ScreenPermissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\Support\PrintsBooks;
use Tests\TestCase;

/** Invoices, receipts, bills, payments and the VAT return: into the books, out of them, and on their screens. */
class AccountingDocumentsTest extends TestCase
{
    use PrintsBooks;
    use RefreshDatabase;

    private const KEEPER = ['ViewAny:TradeDocument', 'View:TradeDocument', 'Create:TradeDocument', 'Update:TradeDocument', 'Delete:TradeDocument', 'Post:TradeDocument',
        'ViewAny:MoneyEntry', 'View:MoneyEntry', 'Create:MoneyEntry', 'Update:MoneyEntry', 'Delete:MoneyEntry', 'Post:MoneyEntry',
        'ViewAny:JournalVoucher', 'View:JournalVoucher', 'View:GeneralLedger', 'View:MatterMoney', 'View:Receivables', 'View:Payables', 'View:VatReturns', 'File:VatReturn'];

    private const MANAGER = ['ViewAny:TradeDocument', 'View:TradeDocument', 'Cancel:TradeDocument', 'ViewAny:MoneyEntry', 'View:MoneyEntry', 'Approve:MoneyEntry', 'Cancel:MoneyEntry', 'View:VatReturns', 'Withdraw:VatReturn'];

    private Company $company;

    private Party $client;

    private Party $supplier;

    private Party $partner;

    private User $keeper;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-03-15 10:00:00');
        Filament::setCurrentPanel('mms');

        $this->partner = Party::create(['name' => 'Partner One']);
        $this->client = Party::create(['name' => 'Client One']);
        $this->supplier = Party::create(['name' => 'Supplier One']);
        $this->company = Company::create(['name' => 'Office One', 'trn' => '100000000000003', 'invoice_prefix' => 'OO', 'partner_id' => $this->partner->id]);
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

    private function key(string $system): int
    {
        return (int) LedgerAccount::system($system)->getKey();
    }

    /** An account's balance in the books: a debit above zero. */
    private function balance(string $system, ?int $partyId = null): float
    {
        return round((float) JournalLine::query()->where('ledger_account_id', $this->key($system))
            ->when($partyId, fn ($query) => $query->where('party_id', $partyId))->get()
            ->sum(fn (JournalLine $line): float => (float) $line->debit - (float) $line->credit), 2);
    }

    private function document(TradeDocumentKind $kind, float $net, VatCode $code = VatCode::STANDARD, array $more = [], bool $post = true, array $line = []): TradeDocument
    {
        $sale = $kind->isSale();
        $document = TradeDocument::create(['company_id' => $this->company->id, 'kind' => $kind, 'party_id' => ($sale ? $this->client : $this->supplier)->id, 'date' => '2027-02-10', 'number' => $sale ? null : 'S-1', ...$more]);
        $document->lines()->create(['ledger_account_id' => $this->key($sale ? 'fee_income' : 'bank_charges'), 'description' => 'Work', 'unit_price' => $net, 'vat_code' => $code, 'vat' => $code->vatOn($net), ...$line]);
        app(TradeDocuments::class)->total($document);

        return $post ? app(TradeDocuments::class)->post($document, $this->keeper) : $document;
    }

    private function money(MoneyEntryKind $kind, array $line, array $more = []): MoneyEntry
    {
        $entry = MoneyEntry::create(['company_id' => $this->company->id, 'kind' => $kind, 'party_id' => ($kind === MoneyEntryKind::RECEIPT ? $this->client : $this->supplier)->id, 'ledger_account_id' => $this->key('cash'), 'method' => MoneyMethod::CASH, 'date' => '2027-02-20', ...$more]);
        $entry->lines()->create($line);

        return app(MoneyEntries::class)->total($entry);
    }

    private function fee(Matter $matter, FeeType $type, float $amount, float $vat = 0, string $date = '2027-02-01'): Fee
    {
        return Fee::create(['matter_id' => $matter->id, 'type' => $type, 'amount' => $amount, 'vat' => $vat, 'date' => $date]);
    }

    private function collect(Fee $fee, float $amount, string $date = '2027-02-05'): Allocation
    {
        return Allocation::create(['fee_id' => $fee->id, 'matter_id' => $fee->matter_id, 'amount' => $amount, 'date' => $date]);
    }

    private function recordCollections(Allocation ...$allocations): MoneyEntry
    {
        return app(MatterCollections::class)->record($this->company, Allocation::query()->whereKey(collect($allocations)->pluck('id'))->get(), LedgerAccount::system('cash'), MoneyMethod::TRANSFER, 'T-1', null, $this->keeper);
    }

    private function assertRefused(callable $step, string $why = ''): void
    {
        try {
            $step();
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString($why, $refusal->getMessage());

            return;
        }
        $this->fail('Not refused.');
    }

    public function test_an_invoice_is_numbered_and_is_income_when_issued(): void
    {
        $first = $this->document(TradeDocumentKind::INVOICE, 1000);
        $second = $this->document(TradeDocumentKind::INVOICE, 200, VatCode::ZERO);

        $this->assertSame(['OO27-001', 'OO27-002'], [$first->number, $second->number]);
        $this->assertSame(1050.0, (float) $first->total);
        $this->assertSame([1250.0, -1200.0, -50.0], [$this->balance('receivables', $this->client->id), $this->balance('fee_income'), $this->balance('vat_payable')]);
        $this->assertSame('100000000000003', $first->snapshot['company']['trn']);
        $this->assertSame(1050.0, $first->openAmount());

        // Issued: never changed, cancelled, nor its voucher reversed behind it.
        $this->assertRefused(fn () => $first->update(['description' => 'Other']));
        $this->assertRefused(fn () => app(TradeDocuments::class)->cancel($first, $this->manager, now(), 'x'), __('An issued tax invoice is not cancelled. Issue a credit note for it.'));
        $this->assertRefused(fn () => app(JournalVouchers::class)->reverse($first->voucher, $this->manager, now(), 'x'));
        $this->assertRefused(fn () => app(TradeDocuments::class)->post($first, $this->keeper));
    }

    public function test_an_invoice_that_is_wrong_is_refused(): void
    {
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 0), __('Its total must be above zero.'));
        // Its VAT is not 5% of it.
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 1000, line: ['vat' => 90]));
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 1000, more: ['date' => '2026-12-20']));

        $this->company->update(['trn' => null]);
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 1000), $this->company->displayName());
        // No VAT on it: no number needed.
        $this->assertTrue($this->document(TradeDocumentKind::INVOICE, 1000, VatCode::OUT_OF_SCOPE)->isPosted());
        $this->assertSame(0.0, $this->balance('vat_payable'));
    }

    public function test_a_receipt_settles_an_invoice_and_cancelled_it_is_owed_again(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);
        $money = app(MoneyEntries::class);

        $this->assertRefused(fn () => $money->post($this->money(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 2000]), $this->keeper), $invoice->number);
        $receipt = $money->post($this->money(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 400]), $this->keeper);

        $this->assertSame([650.0, 400.0, 650.0], [$invoice->openAmount(), $this->balance('cash'), $this->balance('receivables')]);

        $money->cancel($receipt, $this->manager, now(), 'Bounced');
        $this->assertSame(BookEntryStatus::CANCELLED, $receipt->status);
        $this->assertSame([1050.0, 0.0, 1050.0], [$invoice->openAmount(), $this->balance('cash'), $this->balance('receivables')]);
    }

    public function test_a_credit_note_and_a_write_off_reduce_an_invoice(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);
        $documents = app(TradeDocuments::class);

        $note = $documents->draftCredit($invoice);
        $this->assertRefused(fn () => $documents->post($note, $this->keeper), __('Enter why it is credited: it is printed on the note.'));
        $note->update(['description' => 'Agreed']);
        $note->lines->first()->update(['unit_price' => 100, 'vat' => 5]);
        $documents->post($note, $this->keeper);
        $this->assertSame('OO27-CN001', $note->number);
        $this->assertSame([945.0, -900.0, -45.0], [$invoice->openAmount(), $this->balance('fee_income'), $this->balance('vat_payable')]);
        // More than is left to credit.
        $this->assertRefused(fn () => $documents->post($documents->draftCredit($invoice), $this->keeper), $invoice->number);

        app(MoneyEntries::class)->writeOff($invoice, 945, now(), 'Closed down', $this->manager);
        $this->assertSame([0.0, 945.0, 0.0, -45.0], [$invoice->openAmount(), $this->balance('bad_debts'), $this->balance('receivables'), $this->balance('vat_payable')]);
    }

    public function test_what_was_paid_ahead_settles_a_later_invoice(): void
    {
        $money = app(MoneyEntries::class);
        $money->post($this->money(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('customer_advances'), 'net' => 500]), $this->keeper);
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);

        $this->assertSame(500.0, $money->advanceOf($this->company->id, $this->client->id));
        $this->assertRefused(fn () => $money->useAdvance($invoice, 600, now(), $this->keeper));
        $money->useAdvance($invoice, 500, now(), $this->keeper);

        $this->assertSame([550.0, 0.0, 500.0], [$invoice->openAmount(), $money->advanceOf($this->company->id, $this->client->id), $this->balance('cash')]);
    }

    public function test_a_payment_is_approved_by_another_before_it_is_posted(): void
    {
        $bill = $this->document(TradeDocumentKind::BILL, 1000);
        $this->assertSame([-1050.0, 1000.0, 50.0], [$this->balance('payables', $this->supplier->id), $this->balance('bank_charges'), $this->balance('vat_recoverable')]);
        // The same number of the same supplier, twice.
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::BILL, 1000), 'S-1');

        $money = app(MoneyEntries::class);
        $payment = $this->money(MoneyEntryKind::PAYMENT, ['trade_document_id' => $bill->id, 'net' => 1050]);
        $this->assertRefused(fn () => $money->post($payment, $this->keeper));
        $money->submit($payment);
        $this->assertRefused(fn () => $money->approve($payment, $this->keeper));
        $money->approve($payment, $this->manager);
        $this->assertSame(0.0, $this->balance('cash'));
        $money->post($payment, $this->keeper);

        $this->assertSame([0.0, 0.0, -1050.0], [$bill->openAmount(), $this->balance('payables'), $this->balance('cash')]);
        $this->assertRefused(fn () => app(TradeDocuments::class)->cancel($bill, $this->manager, now(), 'x'));
        $money->cancel($payment, $this->manager, now(), 'x');
        app(TradeDocuments::class)->cancel($bill, $this->manager, now(), 'x');
        $this->assertSame([0.0, 0.0, 0.0], [$this->balance('payables'), $this->balance('bank_charges'), $this->balance('vat_recoverable')]);
    }

    public function test_reverse_charge_and_vat_not_recoverable(): void
    {
        $abroad = $this->document(TradeDocumentKind::BILL, 1000, VatCode::REVERSE_CHARGE);
        // The supplier is owed no VAT; it is due and recovered at once.
        $this->assertSame([1000.0, -50.0, 50.0], [(float) $abroad->total, $this->balance('vat_payable'), $this->balance('vat_recoverable')]);

        $this->document(TradeDocumentKind::BILL, 100, more: ['number' => 'S-2'], line: ['vat_recoverable' => false]);
        $this->assertSame([1105.0, 50.0], [$this->balance('bank_charges'), $this->balance('vat_recoverable')]);
    }

    public function test_a_courts_deposit_is_income_and_vat_the_day_it_is_collected(): void
    {
        $matter = Matter::factory()->create();
        $fee = $this->fee($matter, FeeType::EXPERT_FEE, 1000, 50);
        $first = $this->collect($fee, 333.33);
        $rest = $this->collect($fee, 716.67, '2027-02-08');

        $this->recordCollections($first);
        $this->assertRefused(fn () => $this->recordCollections($first));
        $this->recordCollections($rest);

        // To the fils, however it was split.
        $this->assertSame([1050.0, -1000.0, -50.0], [$this->balance('cash'), $this->balance('fee_income'), $this->balance('vat_payable')]);
        $this->assertSame(0, app(MatterCollections::class)->pending($this->company)->count());
        $this->assertSame(0, app(TradeDocuments::class)->feesToInvoice($this->company)->count());
    }

    public function test_an_office_share_goes_to_the_partners_current_account(): void
    {
        $matter = Matter::factory()->create();
        $fee = $this->fee($matter, FeeType::EXPERT_FEE, 1000, 50);
        $share = $this->fee($matter, FeeType::OFFICE_SHARE, 300);

        $entry = $this->recordCollections($this->collect($fee, 1050), $this->collect($share, 300));

        // Taken off the fee's income, for the partner; the VAT stays the fee's.
        $this->assertSame([-300.0, -700.0, -50.0], [$this->balance(LedgerAccount::PARTNER_CURRENT, $this->partner->id), $this->balance('fee_income'), $this->balance('vat_payable')]);
        $this->assertSame((float) $entry->amount, $this->balance('cash'));
        $this->assertSame(0.0, round($entry->voucher->lines->sum(fn (JournalLine $line): float => (float) $line->debit - (float) $line->credit), 2));

        $this->company->update(['partner_id' => null]);
        $this->assertRefused(fn () => $this->recordCollections($this->collect($share, 10)));
    }

    public function test_an_invoiced_fee_is_settled_by_its_collection_and_a_change_after_is_told(): void
    {
        $matter = Matter::factory()->create();
        $fee = $this->fee($matter, FeeType::EXPERT_FEE, 1000, 50);
        $documents = app(TradeDocuments::class);
        $invoice = $documents->draftFromFees($this->company, collect([$fee]), $this->client, now());
        $this->assertRefused(fn () => $documents->draftFromFees($this->company, collect([$fee]), $this->client, now()));
        $documents->post($invoice, $this->keeper);

        $collection = $this->collect($fee, 1050);
        $this->recordCollections($collection);
        $this->assertSame([0.0, -1000.0, -50.0, 1050.0], [$invoice->openAmount(), $this->balance('fee_income'), $this->balance('vat_payable'), $this->balance('cash')]);
        $this->assertCount(0, app(MatterCollections::class)->differences($this->company));

        Allocation::query()->whereKey($collection->id)->update(['amount' => 900]);
        Fee::query()->whereKey($fee->id)->update(['amount' => 2000]);
        $this->assertSame([[1050.0, 900.0], [1050.0, 2050.0]], app(MatterCollections::class)->differences($this->company)->map(fn (array $row): array => [$row['books'], $row['matter']])->values()->all());
    }

    public function test_a_fees_credit_note_and_its_invoices_are_one(): void
    {
        $matter = Matter::factory()->create();
        $fee = $this->fee($matter, FeeType::EXPERT_FEE, 1000, 50);
        $documents = app(TradeDocuments::class);
        $invoice = $documents->post($documents->draftFromFees($this->company, collect([$fee]), $this->client, now()), $this->keeper);

        // Added on the matter: drafted here.
        $note = app(FeeCreditNotes::class)->add($fee, ['amount' => 105, 'is_vat_included' => true, 'date' => '2027-03-15', 'reason' => 'Agreed']);
        $draft = $documents->documentOf($note);
        $this->assertTrue($draft->isDraft());
        $this->assertSame(105.0, (float) $draft->total);
        $documents->post($draft, $this->keeper);
        $this->assertSame($draft->number, $note->refresh()->number);
        $this->assertFalse(FeeCreditNotes::canRemove($note));
        $this->assertSame(945.0, $fee->refresh()->total);

        // Issued here: added on the matter, once.
        $second = $documents->draftCredit($invoice);
        $second->update(['description' => 'Agreed']);
        $second->lines->first()->update(['unit_price' => 200, 'vat' => 10]);
        $documents->post($second, $this->keeper);
        $this->assertSame([735.0, 2], [$fee->refresh()->total, $fee->creditNotes()->count()]);
        $this->assertSame(735.0, $invoice->openAmount());
        $this->assertCount(0, app(MatterCollections::class)->differences($this->company));
    }

    public function test_a_collection_of_a_balance_from_before_is_not_income_again(): void
    {
        $opening = (new TradeDocument)->forceFill(['company_id' => $this->company->id, 'kind' => TradeDocumentKind::INVOICE, 'status' => BookEntryStatus::POSTED, 'is_opening' => true, 'party_id' => $this->client->id, 'number' => 'OB-001', 'date' => '2026-12-31', 'net' => 1050, 'total' => 1050]);
        $opening->save();
        $collection = $this->collect($this->fee(Matter::factory()->create(), FeeType::EXPERT_FEE, 1000, 50, '2026-11-01'), 1050);

        app(MatterCollections::class)->record($this->company, Allocation::query()->whereKey($collection->id)->get(), LedgerAccount::system('cash'), MoneyMethod::TRANSFER, null, null, $this->keeper, $opening);

        $this->assertSame([0.0, 0.0, 0.0], [$opening->openAmount(), $this->balance('fee_income'), $this->balance('vat_payable')]);
    }

    public function test_a_vat_return_takes_its_period_and_moves_what_is_due(): void
    {
        $returns = app(VatReturns::class);
        $this->company->update(['vat_first_month' => 3]);
        $end = Carbon::parse('2027-02-28');
        $this->assertSame(['2026-12-01', '2027-02-28'], array_map(fn (Carbon $day): string => $day->toDateString(), $returns->periodOf($this->company, Carbon::parse('2027-01-10'))));

        $this->document(TradeDocumentKind::INVOICE, 1000);
        $this->document(TradeDocumentKind::BILL, 400);
        $this->document(TradeDocumentKind::BILL, 100, VatCode::REVERSE_CHARGE, ['number' => 'S-2']);
        $this->document(TradeDocumentKind::INVOICE, 9000, more: ['date' => '2027-03-05']);
        $returns->addFromBefore($this->company, VatEntry::OUTPUT, VatCode::STANDARD, 200, 10, Carbon::parse('2026-12-31'), 'December');

        $boxes = $returns->boxes($this->company, $end);
        $this->assertSame([1200.0, 60.0], array_values($boxes['1b']));
        $this->assertSame([5.0, 65.0, 25.0, 40.0], [$boxes['3']['vat'], $boxes['12']['vat'], $boxes['13']['vat'], $boxes['14']['vat']]);

        // A draft of the period waits: not yet.
        $draft = $this->document(TradeDocumentKind::INVOICE, 1, post: false);
        $this->assertRefused(fn () => $returns->file($this->company, $end, now(), null, $this->keeper));
        $draft->delete();
        $return = $returns->file($this->company, $end, now(), 'FTA-1', $this->keeper);

        $this->assertSame(-40.0, $this->balance('vat_due'));
        $this->assertSame([-440.0, 0.0], [$this->balance('vat_payable'), $this->balance('vat_recoverable')]);
        $this->assertRefused(fn () => $returns->file($this->company, $end, now(), null, $this->keeper));
        // Posted late: on the next one.
        $this->document(TradeDocumentKind::INVOICE, 100);
        $this->assertSame(40.0, $returns->boxes($this->company, $end)['14']['vat']);
        $this->assertSame(9100.0, $returns->boxes($this->company, Carbon::parse('2027-05-31'))['1b']['net']);

        $returns->withdraw($return, $this->manager, 'Wrong');
        $this->assertSame([0.0, 0], [$this->balance('vat_due'), VatReturn::query()->count()]);
        $this->assertSame(1300.0, $returns->boxes($this->company, $end)['1b']['net']);
    }

    public function test_a_sale_is_on_the_return_under_its_emirate(): void
    {
        $returns = app(VatReturns::class);
        $end = Carbon::parse('2027-03-31');
        $boxes = fn (): array => collect($returns->rows($this->company, $end))->filter(fn (array $row): bool => str_starts_with($row['box'], '1') && strlen($row['box']) === 2 && ! is_numeric($row['box']))->pluck('net', 'box')->filter()->all();
        $court = Court::factory()->create(['emirate' => 'sharjah', 'party_id' => Party::create(['name' => 'Court One'])->id]);
        $matter = Matter::factory()->create(['court_id' => $court->id]);

        // Nothing known: Dubai. The court invoiced; the matter's court, for a client of no emirate; the client's own; one chosen.
        $this->document(TradeDocumentKind::INVOICE, 1000);
        $this->document(TradeDocumentKind::INVOICE, 200, more: ['party_id' => $court->party_id]);
        $this->document(TradeDocumentKind::INVOICE, 30, more: ['matter_id' => $matter->id]);
        $this->client->update(['e_invoice' => ['region' => 'AJM']]);
        $invoice = $this->document(TradeDocumentKind::INVOICE, 4, more: ['matter_id' => $matter->id]);
        $this->document(TradeDocumentKind::INVOICE, 5, more: ['emirate' => 'fujairah']);
        $this->assertSame(['1b' => 1000.0, '1c' => 230.0, '1d' => 4.0, '1g' => 5.0], $boxes());

        // A credit note is where its invoice is, whatever the client's is since.
        $this->client->update(['e_invoice' => ['region' => 'AUH']]);
        $note = app(TradeDocuments::class)->draftCredit($invoice);
        $note->update(['credit_reason' => CreditReason::cases()[0], 'description' => 'Agreed']);
        app(TradeDocuments::class)->post($note, $this->keeper);
        $this->assertSame(['1b' => 1000.0, '1c' => 230.0, '1g' => 5.0], $boxes());

        // Collected with no invoice: by the matter's court.
        $this->recordCollections($this->collect($this->fee($matter, FeeType::EXPERT_FEE, 60, 3), 63));
        $this->assertSame(290.0, $boxes()['1c']);

        // Put under another on the return, until it is filed; and all seven are on it, in order, as it was filed.
        $entry = VatEntry::query()->where('net', 5)->sole();
        $page = Livewire::test(VatReturnsPage::class)->callAction(TestAction::make('emirate')->table($entry), ['emirate' => 'abu_dhabi'])->assertHasNoFormErrors();
        $this->assertSame(['1a' => 5.0, '1b' => 1000.0, '1c' => 290.0], $boxes());
        Carbon::setTestNow('2027-04-10 10:00:00');
        $returns->file($this->company, $end, now(), null, $this->keeper);
        $this->assertSame(['1a', '1b', '1c', '1d', '1e', '1f', '1g', '3', '4', '5', '8', '9', '10', '11', '12', '13', '14'], array_column($returns->rows($this->company, $end), 'box'));
        $this->assertSame(['1a' => 5.0, '1b' => 1000.0, '1c' => 290.0], $boxes());
        Livewire::test(VatReturnsPage::class)->set('filters.period', '2027-03-31')->assertActionHidden(TestAction::make('emirate')->table($entry->refresh()));

        // One filed before they were told apart.
        VatReturn::query()->sole()->update(['boxes' => ['1' => ['net' => 9, 'vat' => 0.45]]]);
        $this->assertSame(['1b' => 9.0], $boxes());
    }

    public function test_a_cancelled_documents_vat_is_taken_back(): void
    {
        $bill = $this->document(TradeDocumentKind::BILL, 400);
        app(TradeDocuments::class)->cancel($bill, $this->manager, Carbon::parse('2027-03-15'), 'x');

        $this->assertSame(0.0, round((float) VatEntry::query()->sum('vat'), 2));
        $this->assertSame(2, VatEntry::query()->count());
    }

    public function test_what_is_owed_by_how_long(): void
    {
        $this->document(TradeDocumentKind::INVOICE, 100, VatCode::ZERO, ['due_date' => '2027-04-01']);
        $this->document(TradeDocumentKind::INVOICE, 200, VatCode::ZERO, ['date' => '2027-01-05']);
        $late = $this->document(TradeDocumentKind::INVOICE, 300, VatCode::ZERO, ['date' => '2027-03-01']);
        app(MoneyEntries::class)->post($this->money(MoneyEntryKind::RECEIPT, ['trade_document_id' => $late->id, 'net' => 100], ['date' => '2027-03-10']), $this->keeper);

        $row = app(Ageing::class)->byParty($this->company->id, true, '2027-03-15')->sole();
        $this->assertSame([100.0, 200.0, 0.0, 200.0, 0.0, 500.0], array_map(fn (string $band): float => (float) $row->{$band}, ['not_due', 'd30', 'd60', 'd90', 'older', 'total']));
        // As it was then.
        $this->assertSame(600.0, (float) app(Ageing::class)->byParty($this->company->id, true, '2027-03-05')->sole()->total);
        $this->assertSame(0, app(Ageing::class)->byParty($this->company->id, false, '2027-03-15')->get()->count());
    }

    public function test_a_month_does_not_close_over_a_draft_invoice(): void
    {
        $draft = $this->document(TradeDocumentKind::INVOICE, 100, more: ['date' => '2027-01-10'], post: false);
        $books = app(Books::class);
        $this->assertRefused(fn () => $books->closeNext($this->company, $this->keeper));
        app(TradeDocuments::class)->post($draft, $this->keeper);
        $books->closeNext($this->company, $this->keeper);
        $this->assertRefused(fn () => $this->document(TradeDocumentKind::INVOICE, 100, more: ['date' => '2027-01-20']));
    }

    public function test_an_invoice_goes_from_the_form_to_its_print(): void
    {
        $fake = Repeater::fake();
        Livewire::test(CreateTaxInvoice::class)
            ->fillForm([
                'company_id' => $this->company->id, 'party_id' => $this->client->id, 'date' => '2027-03-01',
                'lines' => [['description' => 'Audit', 'ledger_account_id' => $this->key('fee_income'), 'quantity' => 2, 'unit_price' => 500, 'vat_code' => 'standard', 'vat' => 50]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();
        $fake();
        $invoice = TradeDocument::sole();
        $this->assertSame([1000.0, 1050.0], [(float) $invoice->net, (float) $invoice->total]);

        Livewire::test(EditTaxInvoice::class, ['record' => $invoice->id])->assertOk()->assertSee(__('Unit price'));
        $page = Livewire::test(ViewTaxInvoice::class, ['record' => $invoice->id])->callAction('post')->assertSee('OO27-001')->assertActionHidden('edit')->assertActionVisible('settle')->assertActionHidden('write_off');
        Livewire::test(ListTaxInvoices::class)->assertCanSeeTableRecords([$invoice])->filterTable('owed')->assertCanSeeTableRecords([$invoice]);
        Livewire::test(ListSupplierBills::class)->assertCanNotSeeTableRecords([$invoice]);

        $this->printed($invoice)->assertOk()
            ->assertSee('TAX INVOICE')->assertSee('OO27-001')->assertSee('100000000000003')->assertSee('2 × 500.00')->assertSee('VAT@5.0%')
            ->assertSeeInOrder(['Subtotal', 'AED 1,000.00', 'Total', 'AED 1,050.00', 'Payments', 'AED 0.00', 'Balance Due', 'AED 1,050.00'])->assertDontSee('DRAFT');
        $this->actingAs(User::factory()->create())->get(route('accounting.tax-invoice.print', $invoice))->assertForbidden();

        $this->actingAs($this->keeper);
        $page->callAction('settle', ['amount' => 1050, 'date' => '2027-03-02', 'ledger_account_id' => $this->key('cash'), 'method' => 'transfer'])->assertHasNoActionErrors();
        $receipt = MoneyEntry::sole();
        $this->assertSame([0.0, true], [$invoice->openAmount(), $receipt->isPosted()]);
        $this->printed($invoice)->assertSeeInOrder(['Payments', 'AED 1,050.00', 'Balance Due', 'AED 0.00']);
        Livewire::test(ViewReceipt::class, ['record' => $receipt->id])->assertOk()->assertSee('OO27-001')->assertActionHidden('cancel_entry');
        Livewire::test(ListReceipts::class)->assertCanSeeTableRecords([$receipt]);
        Livewire::test(ListSupplierPayments::class)->assertCanNotSeeTableRecords([$receipt]);
    }

    public function test_a_receipt_is_printed_as_the_offices_voucher(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 3000, line: ['description' => 'Tax services']);
        $receipt = $this->money(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 3150.5], ['method' => MoneyMethod::CHEQUE, 'reference' => '000922', 'description' => '1st payment']);
        $print = route('accounting.receipt.print', $receipt);

        $this->get($print)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->printed($receipt)->assertSee('DRAFT')
            ->assertSeeInOrder(['Receivable Voucher', 'Office One', 'Client One', 'Cheque No. 000922', 'Tax services', 'Invoice OO27-001', '3,150', '50', '1st payment', 'Dirhams: Three thousand one hundred fifty and 50 fils.', 'Prepared By:']);
        Livewire::test(ViewReceipt::class, ['record' => $receipt->id])->assertActionHasUrl('print', $print);

        $payment = $this->money(MoneyEntryKind::PAYMENT, ['ledger_account_id' => $this->key('bank_charges'), 'net' => 10]);
        $this->get(route('accounting.receipt.print', $payment))->assertNotFound();
        $this->actingAs(User::factory()->create())->get($print)->assertForbidden();
    }

    public function test_the_companys_logo_and_stamp_are_on_what_is_posted(): void
    {
        Storage::fake(Company::LOGO_DISK);
        Storage::fake(SignatureStamp::disk());
        Storage::disk(Company::LOGO_DISK)->put('company-logos/a.png', $this->picture(1));
        $stamp = SignatureStamp::create(['name' => 'Seal', 'kind' => 'stamp', 'user_id' => $this->manager->id, 'is_shared' => true, 'path' => SignatureStamp::storeImage($this->picture(2)), 'width_mm' => 35, 'disk' => SignatureStamp::disk()]);
        $this->company->update(['invoice_logo' => 'company-logos/a.png', 'invoice_stamp_id' => $stamp->id, 'invoice_email' => 'office@example.com', 'invoice_phone' => 'T 04']);
        [$logo, $seal] = [base64_encode($this->picture(1)), base64_encode($this->picture(2))];

        $invoice = $this->document(TradeDocumentKind::INVOICE, 100, post: false);
        $this->printed($invoice)->assertSee($logo)->assertSee('office@example.com')->assertDontSee($seal);
        app(TradeDocuments::class)->post($invoice, $this->keeper);
        $this->printed($invoice)->assertSee($seal);

        $receipt = $this->money(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 105]);
        $this->printed($receipt)->assertSee($logo)->assertSee('T 04 - E office@example.com')->assertDontSee($seal);
        app(MoneyEntries::class)->post($receipt, $this->keeper);
        $this->printed($receipt)->assertSee($seal);

        // No longer the office's: it is on nothing printed from then on.
        $stamp->update(['is_shared' => false]);
        $this->printed($receipt)->assertDontSee($seal);
    }

    public function test_the_stamp_is_chosen_by_whoever_may_use_the_offices(): void
    {
        $stamp = SignatureStamp::create(['name' => 'Seal', 'kind' => 'stamp', 'user_id' => $this->manager->id, 'is_shared' => true, 'path' => 'x.png', 'width_mm' => 35, 'disk' => SignatureStamp::disk()]);
        $own = SignatureStamp::create(['name' => 'Private seal', 'kind' => 'stamp', 'user_id' => $this->manager->id, 'is_shared' => false, 'path' => 'y.png', 'width_mm' => 35, 'disk' => SignatureStamp::disk()]);
        $edit = ['ViewAny:Company', 'View:Company', 'Update:Company'];

        $this->actingAs($this->userWith($edit));
        Livewire::test(EditCompany::class, ['record' => $this->company->id])->assertFormFieldDisabled('invoice_stamp_id');

        $this->actingAs($this->userWith([...$edit, ScreenPermissions::SHARED_SIGNATURES]));
        Livewire::test(EditCompany::class, ['record' => $this->company->id])
            ->fillForm(['invoice_stamp_id' => $own->id])->call('save')->assertHasFormErrors(['invoice_stamp_id'])
            ->fillForm(['invoice_stamp_id' => $stamp->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($stamp->id, (int) $this->company->refresh()->invoice_stamp_id);
    }

    public function test_a_credit_note_is_made_from_the_invoice_page(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);
        Livewire::test(ViewTaxInvoice::class, ['record' => $invoice->id])->callAction('credit')->assertRedirect();
        $note = TradeDocument::query()->where('kind', 'credit_note')->sole();
        Livewire::test(EditTaxInvoice::class, ['record' => $note->id])->assertOk()->fillForm(['description' => null])->call('save')->assertHasFormErrors(['description' => 'required'])
            ->fillForm(['description' => 'Agreed', 'credit_reason' => 'DL8.61.1.C'])->call('save')->assertHasNoFormErrors();
        app(TradeDocuments::class)->post($note->refresh(), $this->keeper);
        $this->printed($note)->assertOk()->assertSee('TAX CREDIT NOTE')->assertSee('OO27-001')->assertSee('Agreed');
        Livewire::test(ViewTaxInvoice::class, ['record' => $note->id])->assertOk()->assertActionHidden('credit');
    }

    public function test_a_bill_and_its_payment_go_through_their_pages(): void
    {
        $fake = Repeater::fake();
        Livewire::test(CreateSupplierBill::class)
            ->fillForm([
                'company_id' => $this->company->id, 'party_id' => $this->supplier->id, 'number' => 'B-9', 'date' => '2027-03-01',
                'lines' => [['description' => 'Rent of a car', 'ledger_account_id' => $this->key('car_allowance'), 'quantity' => 1, 'unit_price' => 100, 'vat_code' => 'standard', 'vat' => 5, 'vat_recoverable' => true]],
            ])
            ->call('create')->assertHasNoFormErrors();
        $bill = TradeDocument::sole();
        Livewire::test(ViewSupplierBill::class, ['record' => $bill->id])->callAction('post')
            ->callAction('settle', ['amount' => 60, 'date' => '2027-03-02', 'ledger_account_id' => $this->key('cash'), 'method' => 'cash'])->assertHasNoActionErrors();
        $payment = MoneyEntry::sole();
        $this->assertSame(BookEntryStatus::AWAITING_APPROVAL, $payment->status);

        Livewire::test(CreateSupplierPayment::class)
            ->fillForm([
                'company_id' => $this->company->id, 'date' => '2027-03-02', 'ledger_account_id' => $this->key('cash'), 'method' => 'cash',
                'lines' => [['ledger_account_id' => $this->key('bank_charges'), 'description' => 'Fees', 'net' => 20, 'vat_code' => 'standard', 'vat' => 1, 'vat_recoverable' => true]],
            ])
            ->call('create')->assertHasNoFormErrors();
        $fake();
        $expense = MoneyEntry::query()->latest('id')->first();
        $this->assertSame(21.0, (float) $expense->amount);
        Livewire::test(EditSupplierPayment::class, ['record' => $expense->id])->assertOk();

        Livewire::test(ViewSupplierPayment::class, ['record' => $payment->id])->assertActionHidden('approve')->assertActionHidden('post');
        $this->actingAs($this->manager);
        Livewire::test(ViewSupplierPayment::class, ['record' => $payment->id])->callAction('approve')->assertActionHidden('post');
        $this->actingAs($this->keeper);
        Livewire::test(ViewSupplierPayment::class, ['record' => $payment->id])->callAction('post')->assertSee($payment->refresh()->displayNumber());
        $this->assertSame(45.0, $bill->refresh()->openAmount());
    }

    public function test_collections_are_recorded_and_fees_invoiced_from_the_matters_page(): void
    {
        $matter = Matter::factory()->create();
        $collected = $this->collect($this->fee($matter, FeeType::EXPERT_FEE, 1000, 50), 1050);
        $waiting = $this->fee(Matter::factory()->create(), FeeType::EXPERT_FEE, 2000, 100);

        $page = Livewire::test(MatterMoney::class)->assertOk()->assertCanSeeTableRecords([$collected])
            ->selectTableRecords([$collected->id])
            ->callAction(TestAction::make('record')->table()->bulk(), ['ledger_account_id' => $this->key('cash'), 'method' => 'transfer'])
            ->assertHasNoActionErrors();
        $this->assertSame(1050.0, $this->balance('cash'));

        $page->set('filters.view', 'fees')->assertCanSeeTableRecords([$waiting])
            ->selectTableRecords([$waiting->id])
            ->callAction(TestAction::make('invoice')->table()->bulk(), ['party_id' => $this->client->id, 'date' => '2027-03-15'])
            ->assertHasNoActionErrors()->assertRedirect();
        $this->assertSame(2100.0, (float) TradeDocument::sole()->total);

        Allocation::query()->whereKey($collected->id)->update(['amount' => 900]);
        Livewire::test(MatterMoney::class)->set('filters.view', 'differences')->assertSee('900.00')->assertSee(__('Collection changed'));
    }

    public function test_the_ageing_and_vat_pages_show_the_books(): void
    {
        $this->document(TradeDocumentKind::INVOICE, 1000);
        $this->document(TradeDocumentKind::BILL, 400);

        Livewire::test(Receivables::class)->assertOk()->assertSee('Client One')->assertSee('1,050.00')->assertDontSee('Supplier One');
        Livewire::test(Payables::class)->assertOk()->assertSee('Supplier One')->assertSee('420.00');

        $this->company->update(['vat_first_month' => 3]);
        $page = Livewire::test(VatReturnsPage::class)->set('filters.period', '2027-02-28')->assertOk()->assertSee('30.00')
            ->callAction('add_from_before', ['side' => VatEntry::OUTPUT, 'code' => 'standard', 'net' => 100, 'vat' => 5, 'date' => '2026-12-31', 'description' => 'December'])->assertHasNoActionErrors()
            ->assertSee('35.00')
            ->callAction('file', ['filed_on' => '2027-03-15', 'reference' => 'R-1'])->assertHasNoActionErrors()
            ->assertSee('R-1')->assertActionHidden('withdraw');
        $this->assertSame(-35.0, $this->balance('vat_due'));

        $this->actingAs($this->manager);
        Livewire::test(VatReturnsPage::class)->set('filters.period', '2027-02-28')->callAction('withdraw', ['reason' => 'Wrong'])->assertHasNoActionErrors();
        $this->assertSame(0, VatReturn::query()->count());
    }

    public function test_without_the_permission_or_the_module_nothing_opens(): void
    {
        $this->actingAs(User::factory()->create());
        foreach ([MatterMoney::class, Receivables::class, Payables::class, VatReturnsPage::class] as $page) {
            $this->assertFalse($page::canAccess());
        }
        Livewire::test(ListTaxInvoices::class)->assertForbidden();

        $this->actingAs($this->keeper);
        config(['modules.mms_accounting' => false]);
        $this->assertFalse(MatterMoney::canAccess());
        $this->assertFalse(VatReturnsPage::canAccess());
    }

    public function test_the_vat_return_and_a_voucher_print_as_sheets_that_open_the_print_window(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);
        $url = route('accounting.vat-return.print', ['company' => $this->company->id, 'until' => '2027-03-31']);

        Livewire::test(VatReturnsPage::class)->assertActionHasUrl('print', $url)->assertActionShouldOpenUrlInNewTab('print');
        $this->get($url)->assertOk()->assertSee('100000000000003')->assertSee('1,000.00')->assertSee('50.00')->assertSee($invoice->fresh()->voucher->number())->assertSee('window.print(), 300', false);
        $this->get(route('accounting.journal-voucher.print', $invoice->fresh()->voucher))->assertOk()->assertSee('window.print(), 300', false);

        // Not a period of its.
        $this->get(route('accounting.vat-return.print', ['company' => $this->company->id, 'until' => '2027-02-28']))->assertNotFound();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    }

    public function test_the_vat_periods_are_changed_on_the_return_until_one_is_filed(): void
    {
        Livewire::test(VatReturnsPage::class)
            ->assertSet('filters.period', '2027-03-31')
            ->callAction('periods', ['vat_period_months' => 3, 'vat_first_month' => 2])
            ->assertHasNoFormErrors()
            ->assertSet('filters.period', '2027-04-30');
        $this->assertSame([3, 2], [$this->company->refresh()->vat_period_months, $this->company->vat_first_month]);

        Livewire::test(VatReturnsPage::class)->callAction('periods', ['vat_period_months' => 1])->assertSet('filters.period', '2027-03-31');
        $this->assertSame(1, $this->company->refresh()->vat_period_months);

        app(VatReturns::class)->file($this->company, Carbon::parse('2027-01-31'), Carbon::parse('2027-02-10'), null, $this->keeper);
        Livewire::test(VatReturnsPage::class)->assertActionHidden('periods');
        $this->assertRefused(fn () => app(VatReturns::class)->changePeriods($this->company, 3, 1));

        $this->actingAs($this->manager);
        Livewire::test(VatReturnsPage::class)->assertActionHidden('periods');
    }

    public function test_customers_and_suppliers_are_listed_and_added(): void
    {
        $marked = Party::create(['name' => 'Marked Customer', 'role' => ['role' => ['customer']]]);
        $this->assertFalse(Customers::canAccess());
        $this->actingAs($this->userWith([...self::KEEPER, 'View:Customers', 'View:Suppliers', 'Create:Party']));
        $this->document(TradeDocumentKind::INVOICE, 1000);
        $this->document(TradeDocumentKind::BILL, 200, more: ['number' => 'S-1']);

        // Marked so, or invoiced; and what each owes.
        Livewire::test(Customers::class)
            ->assertCanSeeTableRecords([$marked, $this->client])
            ->assertCanNotSeeTableRecords([$this->supplier, $this->partner])
            ->assertTableColumnStateSet('owed', 1050.0, $this->client)
            ->filterTable('owing')
            ->assertCanSeeTableRecords([$this->client])
            ->assertCanNotSeeTableRecords([$marked]);

        Livewire::test(Suppliers::class)
            ->assertCanSeeTableRecords([$this->supplier])
            ->assertCanNotSeeTableRecords([$this->client, $marked])
            ->assertTableColumnStateSet('owed', 210.0, $this->supplier)
            ->callAction('add', ['name' => 'New Supplier', 'trn' => '100000000000055', 'email' => ['a@example.com']])
            ->assertHasNoFormErrors();
        $new = Party::query()->where('name', 'New Supplier')->sole();
        $this->assertSame(['100000000000055', ['supplier']], [$new->trn, $new->role['role']]);

        // One there already becomes a customer too.
        Livewire::test(Customers::class)->callAction('add', ['name' => 'Partner One', 'trn' => '100000000000077'])->assertHasNoFormErrors();
        $this->assertSame(1, Party::query()->where('name', 'Partner One')->count());
        $this->assertContains('customer', $this->partner->refresh()->role['role']);
        $this->assertSame('100000000000077', $this->partner->trn);

        $this->actingAs($this->userWith([...self::KEEPER, 'View:Customers']));
        Livewire::test(Customers::class)->assertActionHidden('add');
    }
}
