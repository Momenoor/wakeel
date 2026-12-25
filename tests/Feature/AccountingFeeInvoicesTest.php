<?php

namespace Tests\Feature;

use App\Enums\FeeStatus;
use App\Enums\FeeType;
use App\Enums\MoneyMethod;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Resources\BankStatements\Pages\ViewBankStatement;
use App\Filament\Mms\Resources\Matters\Pages\EditMatter;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListReceipts;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListTaxInvoices;
use App\Models\Allocation;
use App\Models\BankStatement;
use App\Models\Company;
use App\Models\Court;
use App\Models\Fee;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\MoneyEntry;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\User;
use App\Services\Accounting\BankReconciliation;
use App\Services\Accounting\FeeInvoices;
use App\Services\Accounting\MatterCollections;
use App\Services\Accounting\TradeDocuments;
use App\Services\MMS\FeeCreditNotes;
use App\Support\ScreenPermissions;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** A fee's tax invoice made with it, following it, and issued and paid by the money received on the matter. */
class AccountingFeeInvoicesTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    private LedgerAccount $bank;

    private Matter $matter;

    private Party $plaintiff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
        $this->bank = $this->bank('1190');
        $this->may('ViewAny:Matter', 'View:Matter', 'Update:Matter', 'CreateFee:Matter', 'UpdateFee:Matter', 'DeleteFee:Matter', 'CollectFee:Matter', ScreenPermissions::MATTER_FEES_TAB);

        // Of a court that is not invoiced: to its plaintiff.
        $this->matter = Matter::factory()->create(['next_session_date' => '2027-04-01', 'level' => 'first_instance', 'court_id' => Court::factory()->create(['is_invoiced' => false])]);
        $this->party(Party::create(['name' => 'Defendant One']), 'defendant');
        $this->plaintiff = Party::create(['name' => 'Plaintiff One']);
        $this->party($this->plaintiff, 'plaintiff');
    }

    private function may(string ...$permissions): void
    {
        $this->keeper->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
    }

    private function party(Party $party, string $type): void
    {
        MatterParty::create(['matter_id' => $this->matter->id, 'party_id' => $party->id, 'role' => 'party', 'type' => $type]);
    }

    private function fee(float $amount, string $date = '2027-02-01', FeeType $type = FeeType::EXPERT_FEE): Fee
    {
        return Fee::create(['matter_id' => $this->matter->id, 'type' => $type, 'date' => $date, 'amount' => $amount, 'vat' => $type->carriesVat() ? round($amount * 0.05, 2) : 0]);
    }

    private function draft(Fee ...$fees): TradeDocument
    {
        return app(FeeInvoices::class)->draftFor($this->matter, collect($fees));
    }

    /** @param list<float> $amounts */
    private function statement(array $amounts): BankStatement
    {
        $lines = collect($amounts)->map(fn (float $amount): array => ['date' => Carbon::parse('2027-02-20'), 'description' => 'Transfer', 'reference' => 'T-1', 'amount' => $amount]);

        return app(BankReconciliation::class)->bringIn($this->company, $this->bank, $lines, Carbon::parse('2027-02-01'), Carbon::parse('2027-02-28'), 0, array_sum($amounts), $this->keeper);
    }

    private function addFee(array $data)
    {
        return Livewire::test(ViewMatter::class, ['record' => $this->matter->id])
            ->callAction(TestAction::make('create_fee')->schemaComponent('feesSection', schema: 'infolist'), $data);
    }

    public function test_adding_a_fee_makes_a_draft_invoice_to_the_plaintiff(): void
    {
        $this->addFee(['type' => FeeType::EXPERT_FEE->value, 'amount' => 1050, 'is_vat_included' => true, 'date' => '2027-03-10'])
            ->assertHasNoFormErrors()->assertNotified(__('A draft tax invoice was made to :name.', ['name' => 'Plaintiff One']));

        $invoice = TradeDocument::sole();
        $this->assertSame([true, $this->plaintiff->id, $this->matter->id, '2027-03-10', 1050.0, Fee::sole()->id], [$invoice->isDraft(), $invoice->party_id, $invoice->matter_id, $invoice->date->toDateString(), (float) $invoice->total, $invoice->lines->sole()->fee_id]);
        Livewire::test(ViewMatter::class, ['record' => $this->matter->id])->assertSee($invoice->displayNumber());

        // Told not to; and one no invoice is made of.
        $this->addFee(['type' => FeeType::EXPERT_FEE->value, 'amount' => 500, 'date' => '2027-03-10', 'make_invoice' => false])->assertHasNoFormErrors();
        $this->addFee(['type' => FeeType::OFFICE_SHARE->value, 'amount' => 100, 'date' => '2027-03-10'])->assertHasNoFormErrors();
        // Dated before the books started.
        $this->addFee(['type' => FeeType::EXPERT_FEE->value, 'amount' => 500, 'date' => '2026-12-10'])->assertHasNoFormErrors();
        $this->assertSame([4, 1], [Fee::count(), TradeDocument::count()]);

        // To whoever is chosen, and to them again the next time.
        $this->addFee(['type' => FeeType::EXPERT_FEE->value, 'amount' => 700, 'date' => '2027-03-11', 'party_id' => $this->client->id])->assertHasNoFormErrors();
        $this->assertSame($this->client->id, app(FeeInvoices::class)->customerOf($this->matter)->id);
    }

    public function test_a_matters_fees_are_invoiced_to_its_court_or_to_its_only_party(): void
    {
        $court = $this->matter->court;
        $court->update(['name' => 'محكمة الاختبار', 'is_invoiced' => true, 'emirate' => 'sharjah']);
        $invoices = app(FeeInvoices::class);

        $this->addFee(['type' => FeeType::EXPERT_FEE->value, 'amount' => 1000, 'date' => '2027-03-10'])->assertHasNoFormErrors();
        $invoice = TradeDocument::sole();
        $this->assertSame(['محكمة الاختبار', ['customer'], $court->refresh()->party_id], [$invoice->party->name, $invoice->party->role['role'], $invoice->party_id]);
        $this->assertSame('sharjah', app(TradeDocuments::class)->post($invoice, $this->keeper)->emirate);

        // Its customer again on another matter, not made twice; and offered there to choose.
        $other = Matter::factory()->create(['court_id' => $court->id]);
        $this->assertSame($invoice->party_id, $invoices->customerOf($other)->id);
        $this->assertArrayHasKey($invoice->party_id, $invoices->partiesOf([$other->id]));

        // Of one party, with who represents them or without: to them, the court being what it is.
        MatterParty::create(['matter_id' => $other->id, 'party_id' => $this->client->id, 'role' => 'party', 'type' => 'defendant']);
        $this->assertSame($this->client->id, $invoices->customerOf($other)->id);

        // And to whom the matter says, before all.
        Livewire::test(EditMatter::class, ['record' => $this->matter->id])->assertFormFieldVisible('invoice_party_id')
            ->fillForm(['invoice_party_id' => $this->plaintiff->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($this->plaintiff->id, $invoices->customerOf($this->matter->refresh())->id);
        $this->assertNull($invoices->customerOfAll(collect([$this->matter, $other])));
    }

    public function test_an_invoice_made_by_hand_takes_the_matters_customer_and_an_emirate_can_be_chosen(): void
    {
        $this->may('Create:TradeDocument', 'ViewAny:TradeDocument', 'View:TradeDocument');
        $this->matter->court->update(['is_invoiced' => true, 'emirate' => 'ajman']);

        $page = Livewire::test(CreateTaxInvoice::class)->fillForm(['matter_id' => $this->matter->id]);
        $page->assertSee(__('By the customer and the court: :emirate', ['emirate' => __('Ajman')]))
            ->assertSet('data.party_id', $this->matter->court->refresh()->party_id);
        // One chosen before stays.
        $page->fillForm(['party_id' => $this->client->id])->fillForm(['matter_id' => null])->fillForm(['matter_id' => $this->matter->id])->assertSet('data.party_id', $this->client->id);
        $page->set('data.lines', ['a' => ['description' => 'Work', 'ledger_account_id' => LedgerAccount::system('fee_income')->id, 'quantity' => 1, 'unit_price' => 100, 'vat_code' => 'standard', 'vat' => 5]])
            ->fillForm(['date' => '2027-03-10', 'emirate' => 'fujairah'])->call('create')->assertHasNoFormErrors();
        $this->assertSame('fujairah', app(TradeDocuments::class)->post(TradeDocument::sole(), $this->keeper)->emirate);
    }

    public function test_the_courts_there_get_their_emirate_and_customer_by_name(): void
    {
        $migration = require database_path('migrations/2020_01_01_000282_accounting_invoices_to_courts_and_emirates.php');
        $migration->down();
        $customer = fn (string $name): int => Party::create(['name' => $name, 'role' => ['role' => ['customer']]])->id;
        [$dubai, $sharjah, $centre, $rents] = [$customer('Dubai Court'), $customer('Sharjah Court'), $customer('Dubai Arbitration Center.'), $customer('Rental Disputes Center')];
        $ids = collect(['محاكم دبي', 'محكمة الشارقة', 'محكمة ابوظبي', 'محكمة ام القوين', 'محكمة كلباء', 'مركز دبي للتحكيم الدولي', 'منازعات ايجارية دبي', 'منازعات ايجارية رأس الخيمة', 'محكمة النقض', 'استشاري'])
            ->mapWithKeys(fn (string $name): array => [$name => DB::table('courts')->insertGetId(['name' => $name])]);
        $migration->up();

        $this->assertSame([
            ['dubai', $dubai, true], ['sharjah', $sharjah, true], ['abu_dhabi', null, true], ['umm_al_quwain', null, true], ['sharjah', null, true],
            ['dubai', $centre, true], ['dubai', $rents, true], ['ras_al_khaimah', null, true], [null, null, true], [null, null, false],
        ], $ids->map(fn (int $id): array => array_values(Court::find($id)->only(['emirate', 'party_id', 'is_invoiced'])))->values()->all());
    }

    public function test_the_fees_added_on_the_matters_form_are_invoiced_together(): void
    {
        $old = $this->fee(300);
        Livewire::test(EditMatter::class, ['record' => $this->matter->id])
            ->set('data.fees.new-1', ['type' => FeeType::EXPERT_FEE->value, 'amount' => 1000, 'is_vat_included' => false, 'is_vat_exempt' => false])
            ->set('data.fees.new-2', ['type' => FeeType::OTHER->value, 'amount' => 200, 'is_vat_included' => false, 'is_vat_exempt' => false])
            ->call('save')->assertHasNoFormErrors();

        $lines = TradeDocument::sole()->lines;
        $this->assertSame([2, 1260.0], [$lines->count(), (float) TradeDocument::sole()->total]);
        $this->assertNotContains($old->id, $lines->pluck('fee_id'));
    }

    public function test_without_books_a_company_or_a_party_the_fee_is_added_all_the_same(): void
    {
        MatterParty::query()->delete();
        $this->assertNull(app(FeeInvoices::class)->draftFor($this->matter, collect([$this->fee(100)])));

        config(['modules.mms_accounting' => false]);
        $this->addFee(['type' => FeeType::EXPERT_FEE->value, 'amount' => 500, 'date' => '2027-03-10'])->assertHasNoFormErrors();
        config(['modules.mms_accounting' => true]);
        Company::query()->update(['books_start_on' => null]);
        $this->addFee(['type' => FeeType::EXPERT_FEE->value, 'amount' => 500, 'date' => '2027-03-10'])->assertHasNoFormErrors();
        $this->assertSame([3, 0], [Fee::count(), TradeDocument::count()]);
    }

    public function test_a_draft_follows_its_fee_and_an_issued_invoice_does_not(): void
    {
        [$one, $two] = [$this->fee(1000), $this->fee(400)];
        $alone = $this->draft($one);
        $one->update(['amount' => 1200, 'vat' => 60, 'date' => '2027-02-05', 'description' => 'Second report']);
        $line = $alone->refresh()->lines->sole();
        $this->assertSame([1260.0, '2027-02-05'], [(float) $alone->total, $alone->date->toDateString()]);
        $this->assertStringContainsString('Second report', $line->description);

        // Written over by the accountant: left as they wrote it.
        $line->update(['unit_price' => 1100, 'vat' => 55]);
        $one->update(['amount' => 1300, 'vat' => 65]);
        $this->assertSame(1155.0, (float) $alone->refresh()->total);

        // A credit note on the matter, then the fee gone.
        $both = $this->draft($two);
        app(FeeCreditNotes::class)->add($two, ['amount' => 105, 'is_vat_included' => true, 'date' => '2027-02-10']);
        $this->assertSame(315.0, (float) $both->refresh()->total);
        $two->refresh()->delete();
        $this->assertNull(TradeDocument::find($both->id));

        $three = $this->fee(100);
        $issued = app(TradeDocuments::class)->post($this->draft($three), $this->keeper);
        $three->update(['amount' => 200, 'vat' => 10]);
        $this->assertSame(105.0, (float) $issued->refresh()->total);
    }

    public function test_money_in_the_bank_collects_the_fees_ticked_and_pays_their_invoices(): void
    {
        [$one, $two, $later] = [$this->fee(1000), $this->fee(200, '2027-02-02'), $this->fee(500, '2027-02-03')];
        $draft = $this->draft($one);
        $statement = $this->statement([1260]);
        $line = $statement->lines()->sole();

        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])
            ->mountAction(TestAction::make('collections')->table($line))
            ->set('mountedActions.0.data.matter_id', $this->matter->id)
            ->assertSet('mountedActions.0.data.party_id', $this->plaintiff->id)
            ->fillForm(['fees' => [$one->id]])->assertFormFieldHidden('party_id')
            ->fillForm(['fees' => [$one->id, $two->id]])->assertFormFieldVisible('party_id')
            ->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('Collected, posted and matched.'));

        // The draft issued on the day of the money, the other's made and issued: both paid by one receipt.
        $this->assertSame([1050.0, 210.0, 0], [(float) $one->allocations()->sum('amount'), (float) $two->allocations()->sum('amount'), $later->allocations()->count()]);
        $this->assertSame([FeeStatus::PAID, '2027-02-20'], [$draft->refresh()->payment(), $draft->date->toDateString()]);
        $this->assertSame([2, 1], [TradeDocument::query()->posted()->count(), MoneyEntry::count()]);
        $this->assertSame(FeeStatus::PAID, app(FeeInvoices::class)->invoiceOf($two)->payment());
        $this->assertSame([-1200.0, -60.0, 1260.0, 0.0], [$this->balance('fee_income'), $this->balance('vat_payable'), $this->balance($this->bank->id), $this->balance('receivables')]);
        $this->assertFalse($line->refresh()->isOpen());
        $this->assertSame($this->matter->id, $line->matter_id);
        $this->assertSame(FeeStatus::PAID, $one->refresh()->status);
        $this->assertCount(0, app(MatterCollections::class)->differences($this->company));

        Livewire::test(ListTaxInvoices::class)->assertSee(__('Paid'));
        Livewire::test(ViewMatter::class, ['record' => $this->matter->id])->assertSee($draft->number.' · '.__('Paid'));
    }

    public function test_a_transaction_added_with_its_fees_is_all_or_nothing(): void
    {
        $fee = $this->fee(1000);
        $statement = $this->statement([]);
        $row = ['date' => '2027-02-20', 'way' => 'in', 'amount' => 2000, 'description' => 'Transfer', 'matter_id' => $this->matter->id, 'fees' => [$fee->id], 'party_id' => $this->plaintiff->id];

        // More than the fee.
        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])->callAction('add_line', $row)->assertNotified(__('Could not continue'));
        $this->assertSame([0, 0, 0], [$statement->lines()->count(), Allocation::count(), TradeDocument::count()]);

        // A part of it: the invoice of the whole, partly paid.
        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])->callAction('add_line', [...$row, 'amount' => 400])->assertHasNoFormErrors();
        $this->assertSame([FeeStatus::PARTIAL, 650.0], [TradeDocument::sole()->payment(), TradeDocument::sole()->openAmount()]);
        $this->assertFalse($statement->lines()->sole()->isOpen());

        // Money out, or none ticked: only the transaction.
        Livewire::test(ViewBankStatement::class, ['record' => $statement->id])->callAction('add_line', ['date' => '2027-02-21', 'way' => 'out', 'amount' => 5, 'description' => 'Charge'])->assertHasNoFormErrors();
        $this->assertSame([2, 1], [$statement->lines()->count(), MoneyEntry::count()]);
    }

    public function test_a_receipt_collects_the_fees_without_an_invoice_when_no_customer_is_chosen(): void
    {
        $fee = $this->fee(1000);
        $data = ['company_id' => $this->company->id, 'ledger_account_id' => $this->bank->id, 'amount' => 1050, 'date' => '2027-03-01', 'method' => 'cheque', 'reference' => 'CHQ 9', 'matter_id' => $this->matter->id, 'fees' => [$fee->id]];

        Livewire::test(ListReceipts::class)->callAction('collect', [...$data, 'party_id' => null])->assertHasNoFormErrors()->assertRedirect();
        $this->assertSame([0, 'CHQ 9'], [TradeDocument::count(), MoneyEntry::sole()->reference]);
        $this->assertSame([-1000.0, -50.0], [$this->balance('fee_income'), $this->balance('vat_payable')]);

        $this->actingAs(User::factory()->create()->givePermissionTo(Permission::findOrCreate('ViewAny:MoneyEntry', 'web')));
        Livewire::test(ListReceipts::class)->assertActionHidden('collect');
    }

    public function test_collected_on_the_matter_the_invoice_is_issued_and_paid(): void
    {
        $fee = $this->fee(1000);
        $draft = $this->draft($fee);
        $page = Livewire::test(ViewMatter::class, ['record' => $this->matter->id]);
        $action = TestAction::make('collect_fee')->schemaComponent('fees.0', 'infolist');

        $page->callAction($action, ['amount' => 1050, 'date' => '2027-03-01', 'ledger_account_id' => $this->bank->id, 'method' => 'transfer'])->assertHasNoFormErrors();
        $this->assertSame([FeeStatus::PAID, '2027-03-01', 1050.0], [$draft->refresh()->payment(), $draft->date->toDateString(), $this->balance($this->bank->id)]);
    }

    public function test_a_collection_left_for_the_accountant_waits_and_then_issues_the_draft(): void
    {
        $fee = $this->fee(1000);
        $draft = $this->draft($fee);
        $collection = Allocation::create(['fee_id' => $fee->id, 'matter_id' => $this->matter->id, 'date' => '2027-02-15', 'amount' => 1050]);
        $this->assertTrue($draft->refresh()->isDraft());

        // Whoever records money and may not issue invoices is told so.
        $cashier = $this->userWith('Post:MoneyEntry');
        $record = fn (User $by) => app(MatterCollections::class)->record($this->company, Allocation::query()->whereKey($collection->id)->get(), $this->bank, MoneyMethod::TRANSFER, null, null, $by);
        $this->assertRefused(fn () => $record($cashier), 'draft');
        $record($this->keeper);
        $this->assertSame([FeeStatus::PAID, '2027-02-15'], [$draft->refresh()->payment(), $draft->date->toDateString()]);
    }

    public function test_what_the_client_pays_for_the_office_share_goes_with_the_fee(): void
    {
        $fee = $this->fee(1000);
        $this->fee(300, type: FeeType::OFFICE_SHARE);
        $collect = fn (float $amount) => app(MatterCollections::class)->collect($this->company, $this->matter, [$fee->id], [], $amount, $this->bank, MoneyMethod::TRANSFER, null, Carbon::parse('2027-03-01'), $this->keeper, $this->plaintiff);

        $this->assertRefused(fn () => $collect(1351));
        $collect(1350);
        $this->assertSame([1350.0, -300.0, 0.0], [(float) $fee->allocations()->sum('amount'), $this->balance('customer_advances'), TradeDocument::sole()->openAmount()]);
        $this->assertRefused(fn () => $collect(100));
    }

    public function test_a_credited_invoice_is_not_called_paid(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);
        $this->assertSame(FeeStatus::UNPAID, $invoice->payment());
        $documents = app(TradeDocuments::class);
        $note = $documents->draftCredit($invoice);
        $note->update(['description' => 'Withdrawn', 'date' => '2027-03-01']);
        $documents->post($note, $this->keeper);
        $this->assertNull($invoice->refresh()->payment());
    }
}
