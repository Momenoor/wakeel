<?php

namespace Tests\Feature;

use App\Enums\LetterTemplateCategories;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Mms\Resources\LetterTemplates\Pages\EditLetterTemplate;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewTaxInvoice;
use App\Filament\Mms\Resources\TradeItems\Pages\ManagePurchaseItems;
use App\Filament\Mms\Resources\TradeItems\Pages\ManageSalesItems;
use App\Filament\Mms\Resources\TradeItems\PurchaseItemResource;
use App\Filament\Mms\Resources\TradeItems\SalesItemResource;
use App\Models\Company;
use App\Models\LetterTemplate;
use App\Models\TradeDocument;
use App\Models\TradeItem;
use App\Services\Accounting\BookPrint;
use App\Services\Accounting\TradeDocuments;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Items that fill a line of an invoice or a bill, and the template an invoice is printed in. */
class AccountingItemsAndTemplatesTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
        $this->company->update(['invoice_payment_details' => 'Main bank']);
    }

    private function item(bool $sale, array $more = []): TradeItem
    {
        return TradeItem::create(['is_sale' => $sale, 'name' => 'Item '.TradeItem::query()->count(), 'ledger_account_id' => $this->key($sale ? 'other_fee_income' : 'bank_charges'), 'vat_code' => VatCode::STANDARD, ...$more]);
    }

    private function template(string $name, array $more = []): LetterTemplate
    {
        $usual = LetterTemplate::query()->where('category', LetterTemplateCategories::TAX_INVOICE->value)->oldest('id')->firstOrFail();

        return LetterTemplate::create([...$usual->only(['subject', 'placeholders', 'locale', 'category']), 'name' => $name, 'slug' => str($name)->slug(), 'body' => '<p>'.$name.' pays to {{company.bank_details}}</p>', ...$more]);
    }

    private function line(Testable $page): string
    {
        return 'data.lines.'.array_key_first($page->get('data.lines'));
    }

    public function test_items_are_kept_in_two_lists(): void
    {
        $sold = $this->item(true);
        $bought = $this->item(false, ['name' => 'Rent']);

        Livewire::test(ManageSalesItems::class)->assertCanSeeTableRecords([$sold])->assertCanNotSeeTableRecords([$bought])
            ->callAction('create', ['name' => 'Rent', 'description' => 'Rent of a room', 'ledger_account_id' => $this->key('fee_income'), 'vat_code' => 'exempt', 'unit_price' => 250])
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('trade_items', ['name' => 'Rent', 'is_sale' => true, 'unit_price' => 250, 'vat_code' => 'exempt']);
        Livewire::test(ManageSalesItems::class)->callAction('create', ['name' => 'Rent', 'ledger_account_id' => null])->assertHasFormErrors(['name', 'ledger_account_id']);
        Livewire::test(ManagePurchaseItems::class)->assertCanSeeTableRecords([$bought])->assertCanNotSeeTableRecords([$sold])
            ->callAction(TestAction::make('edit')->table($bought), ['name' => 'Office rent', 'vat_recoverable' => false])->assertHasNoFormErrors();
        $this->assertFalse($bought->refresh()->vat_recoverable);
        $this->get(SalesItemResource::getUrl())->assertOk();
        $this->get(PurchaseItemResource::getUrl())->assertOk();

        $this->actingAs($this->userWith('ViewAny:TradeDocument'));
        $this->assertFalse(SalesItemResource::canAccess());
    }

    public function test_an_item_fills_the_line_and_leaves_what_was_typed(): void
    {
        $one = $this->item(true, ['description' => 'Report of an expert', 'unit_price' => 1000]);
        $two = $this->item(true, ['name' => 'Copying', 'vat_code' => VatCode::ZERO, 'ledger_account_id' => $this->key('fee_income')]);
        $off = $this->item(true, ['is_active' => false]);
        $bought = $this->item(false);

        $page = Livewire::test(CreateTaxInvoice::class)->fillForm(['company_id' => $this->company->id, 'party_id' => $this->client->id, 'date' => '2027-02-01']);
        $line = $this->line($page);
        $options = TradeItem::options(true);
        $this->assertArrayHasKey($one->id, $options);
        $this->assertArrayNotHasKey($off->id, $options);
        $this->assertArrayNotHasKey($bought->id, $options);

        $page->set($line.'.trade_item_id', $one->id)
            ->assertSet($line.'.ledger_account_id', $this->key('other_fee_income'))->assertSet($line.'.description', 'Report of an expert')->assertSet($line.'.vat_code', 'standard');
        $this->assertSame([1000.0, 50.0], [(float) $page->get($line.'.unit_price'), (float) $page->get($line.'.vat')]);

        // Another item: its own words in place of the first one's, and the price stays when it has none.
        $page->set($line.'.trade_item_id', $two->id)
            ->assertSet($line.'.description', 'Copying')->assertSet($line.'.ledger_account_id', $this->key('fee_income'))->assertSet($line.'.vat_code', 'zero');
        $this->assertSame([1000.0, 0.0], [(float) $page->get($line.'.unit_price'), (float) $page->get($line.'.vat')]);

        // Typed by hand: kept.
        $page->set($line.'.description', 'My own words')->set($line.'.unit_price', 700)->set($line.'.trade_item_id', $one->id)
            ->assertSet($line.'.description', 'My own words');
        $this->assertSame([700.0, 35.0], [(float) $page->get($line.'.unit_price'), (float) $page->get($line.'.vat')]);

        $page->call('create')->assertHasNoFormErrors();
        $invoice = TradeDocument::query()->latest('id')->firstOrFail();
        $this->assertTrue($invoice->lines->sole()->item->is($one));
        $this->assertSame('735.00', $invoice->total);
        app(TradeDocuments::class)->post($invoice, $this->keeper);
        $this->assertSame($one->id, app(TradeDocuments::class)->draftCredit($invoice->refresh())->lines->sole()->trade_item_id);

        // An item deleted leaves its lines as they are.
        $one->delete();
        $this->assertSame('My own words', $invoice->lines()->sole()->description);
    }

    public function test_an_item_bought_fills_a_bill(): void
    {
        $item = $this->item(false, ['name' => 'Client lunch', 'vat_recoverable' => false, 'unit_price' => 200]);
        $page = Livewire::test(CreateSupplierBill::class)->fillForm(['company_id' => $this->company->id, 'party_id' => $this->supplier->id, 'number' => 'S-9', 'date' => '2027-02-01']);
        $line = $this->line($page);
        $page->set($line.'.trade_item_id', $item->id)
            ->assertSet($line.'.ledger_account_id', $this->key('bank_charges'))->assertSet($line.'.description', 'Client lunch')->assertSet($line.'.vat_recoverable', false)
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame('210.00', TradeDocument::query()->sole()->total);

        // In another currency the dirham price is not taken.
        $page = Livewire::test(CreateSupplierBill::class)->fillForm(['company_id' => $this->company->id, 'currency' => 'USD']);
        $line = $this->line($page);
        $this->assertEmpty($page->set($line.'.trade_item_id', $item->id)->get($line.'.unit_price'));
    }

    public function test_an_invoice_is_printed_in_the_template_chosen_with_its_bank_details(): void
    {
        $second = $this->template('Second bank', ['bank_details' => "Second bank\nIBAN TWO"]);
        $plain = $this->template('Plain one');
        $foreign = $this->template('Of another company', ['company_id' => Company::create(['name' => 'Office Two'])->id]);
        $this->assertEqualsCanonicalizing(['Tax invoice', 'Second bank', 'Plain one'], array_values(BookPrint::options(LetterTemplateCategories::TAX_INVOICE, $this->company->id)));

        $page = Livewire::test(CreateTaxInvoice::class)->fillForm(['company_id' => $this->company->id, 'party_id' => $this->client->id, 'date' => '2027-02-01', 'letter_template_id' => $foreign->id]);
        $line = $this->line($page);
        $page->set($line.'.description', 'Work')->set($line.'.unit_price', 100)->call('create')->assertHasFormErrors(['letter_template_id'])
            ->fillForm(['letter_template_id' => $second->id])->call('create')->assertHasNoFormErrors();
        $invoice = TradeDocument::query()->sole();
        $this->printed($invoice)->assertSee('Second bank pays to Second bank<br>IBAN TWO', false)->assertDontSee('Main bank');

        // Issued, it keeps the bank details it was issued with.
        app(TradeDocuments::class)->post($invoice, $this->keeper);
        $second->update(['bank_details' => 'Third bank']);
        $this->printed($invoice->refresh())->assertSee('IBAN TWO')->assertDontSee('Third bank');

        // Another template after it was issued: only the design and the bank details change.
        $before = $invoice->only(['number', 'total', 'journal_voucher_id', 'status']);
        Livewire::test(ViewTaxInvoice::class, ['record' => $invoice->id])->callAction('template', ['letter_template_id' => $plain->id])->assertHasNoFormErrors();
        $this->printed($invoice->refresh())->assertSee('Plain one pays to Main bank');
        $this->assertEquals($before, $invoice->only(array_keys($before)));
        $this->assertDatabaseHas('activity_log', ['subject_id' => $invoice->id, 'subject_type' => $invoice->getMorphClass(), 'properties' => json_encode(['attributes' => ['template' => 'Plain one'], 'old' => ['template' => 'Second bank']])]);

        $this->assertRefused(fn () => app(TradeDocuments::class)->useTemplate($invoice, $foreign));
        $this->assertRefused(fn () => app(TradeDocuments::class)->useTemplate($invoice, LetterTemplate::query()->where('category', 'receipt')->sole()));
        $this->actingAs($this->userWith('ViewAny:TradeDocument', 'View:TradeDocument'));
        Livewire::test(ViewTaxInvoice::class, ['record' => $invoice->id])->assertActionHidden('template');
        $bill = $this->document(TradeDocumentKind::BILL, 10);
        $this->actingAs($this->keeper);
        Livewire::test(ViewSupplierBill::class, ['record' => $bill->id])->assertActionHidden('template');
    }

    public function test_one_template_is_the_usual_and_an_issued_invoice_stays_in_its_own(): void
    {
        $first = BookPrint::usual(LetterTemplateCategories::TAX_INVOICE, $this->company->id);
        $second = $this->template('Second bank', ['bank_details' => 'Second bank']);
        // A template more changes nothing by itself.
        $this->assertTrue(BookPrint::usual(LetterTemplateCategories::TAX_INVOICE, $this->company->id)->is($first));
        $issued = $this->document(TradeDocumentKind::INVOICE, 100);

        $this->actingAs($this->userWith('ViewAny:LetterTemplate', 'View:LetterTemplate', 'Update:LetterTemplate'));
        $first->update(['is_default' => true]);
        Livewire::test(EditLetterTemplate::class, ['record' => $second->id])->assertFormFieldVisible('bank_details')
            ->fillForm(['is_default' => true])->call('save')->assertHasNoFormErrors();
        $this->assertFalse($first->refresh()->is_default);

        $this->actingAs($this->keeper);
        $this->printed($this->document(TradeDocumentKind::INVOICE, 100))->assertSee('Second bank pays to Second bank');
        $this->printed($issued->refresh())->assertSee('TAX INVOICE')->assertSee('Main bank')->assertDontSee('Second bank');
    }

    public function test_the_template_in_use_before_is_the_usual_one_after_the_update(): void
    {
        $newest = $this->template('The newest');
        $migration = require database_path('migrations/2020_01_01_000286_accounting_items_and_invoice_templates.php');
        (fn () => $this->markTheUsual())->call($migration);

        $this->assertTrue(BookPrint::usual(LetterTemplateCategories::TAX_INVOICE, $this->company->id)->is($newest));
        $this->assertSame(1, LetterTemplate::query()->where('is_default', true)->count());
    }
}
