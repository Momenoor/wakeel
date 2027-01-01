<?php

namespace Tests\Feature;

use App\Enums\LetterTemplateCategories;
use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Resources\LetterTemplates\LetterTemplateResource;
use App\Filament\Mms\Resources\LetterTemplates\Pages\EditLetterTemplate;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListReceipts;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListTaxInvoices;
use App\Models\Company;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\MoneyEntry;
use App\Services\Accounting\BookPlaceholders;
use App\Services\Accounting\BookPrint;
use App\Services\MMS\Letters\LetterComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Invoices, credit notes and receipts in designs edited where the letters' are. */
class AccountingDesignsTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
    }

    private function design(LetterTemplateCategories $category): LetterTemplate
    {
        return LetterTemplate::query()->where('category', $category->value)->sole();
    }

    private function mayEdit(): void
    {
        $this->actingAs($this->userWith('ViewAny:LetterTemplate', 'View:LetterTemplate', 'Update:LetterTemplate', 'ViewAny:TradeDocument', 'View:TradeDocument', 'ViewAny:MoneyEntry', 'View:MoneyEntry', 'Create:TradeDocument', 'Create:MoneyEntry'));
    }

    public function test_an_invoice_is_printed_in_the_design_as_it_was_edited(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, line: ['description' => "Report <one>\nsecond line"]);
        $this->printed($invoice)->assertSee('TAX INVOICE')->assertSee('Report &lt;one&gt;<br>second line', false)->assertDontSee('{{', false)->assertDontSee('Due date')->assertDontSee('VAT in AED');

        $this->mayEdit();
        $design = $this->design(LetterTemplateCategories::TAX_INVOICE);
        Livewire::test(EditLetterTemplate::class, ['record' => $design->id])
            ->assertFormFieldVisible('company_id')->assertFormFieldHidden('email_template_id')->assertFormFieldHidden('courts')->assertFormFieldHidden('inputs')
            ->fillForm(['body' => '<p>Our invoice {{invoice.number}} of {{invoice.total}}, TRN {{company.trn}}</p><table><tbody><tr><td>{{each invoice.lines}}{{item.number}}. {{item.name}}</td><td>{{item.net}}{{/each}}</td></tr><tr><td>{{each invoice.due_date}}Due</td><td>{{item.name}}{{/each}}</td></tr></tbody></table>'])
            ->call('save')->assertHasNoFormErrors();

        $this->printed($invoice)->assertSee('Our invoice '.$invoice->displayNumber().' of 1,050.00, TRN '.$this->company->trn)->assertSee('1. Report')->assertDontSee('Due')->assertDontSee('TAX INVOICE');
        $this->actingAs($this->keeper)->get(route('accounting.tax-invoice.print', $invoice))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Without a design in use, as it came with the system; one issued stays in the design it was issued in.
        $design->update(['is_active' => false]);
        $this->actingAs($this->keeper);
        $this->printed($this->document(TradeDocumentKind::INVOICE, 1000))->assertSee('TAX INVOICE');
        $this->printed($invoice)->assertSee('Our invoice');
    }

    public function test_a_companys_own_design_and_details_come_first(): void
    {
        $other = Company::create(['name' => 'Office Two', 'trn' => '100000000000077']);
        $design = $this->design(LetterTemplateCategories::RECEIPT);
        LetterTemplate::create([...$design->only(['subject', 'placeholders', 'locale', 'category']), 'name' => 'Of two', 'slug' => 'of-two', 'company_id' => $other->id, 'body' => '<p>Two only</p>']);
        $this->assertTrue(BookPrint::template(LetterTemplateCategories::RECEIPT, $this->company->id)->is($design));
        $this->assertSame('Of two', BookPrint::template(LetterTemplateCategories::RECEIPT, $other->id)->name);
        LetterTemplate::create([...$design->only(['subject', 'placeholders', 'locale', 'category']), 'name' => 'Of one', 'slug' => 'of-one', 'company_id' => $this->company->id, 'body' => '<p>One only, {{company.name}} {{company.trn}}</p>']);

        $receipt = $this->moved(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('fee_income'), 'net' => 10]);
        $this->printed($receipt)->assertSee('One only, Office One '.$this->company->trn);

        // The TRN is the company's; one entered after an invoice was issued is on it too.
        $invoice = $this->document(TradeDocumentKind::INVOICE, 100);
        $invoice->forceFill(['snapshot' => [...$invoice->snapshot, 'company' => [...$invoice->snapshot['company'], 'trn' => null]]])->saveQuietly();
        $this->company->update(['trn' => '100000000000055']);
        $this->printed($invoice)->assertSee('100000000000055');
    }

    public function test_the_designs_are_no_letters_and_need_no_letterhead(): void
    {
        $this->assertSame(0, LetterTemplate::query()->letters()->whereIn('category', ['tax_invoice', 'credit_note', 'receipt'])->count());
        $letterhead = Letterhead::create(['name' => 'Office', 'is_default' => true, 'elements' => Letterhead::defaultElements()]);
        $design = $this->design(LetterTemplateCategories::TAX_INVOICE);
        $this->assertSame('Plain', BookPrint::sample($design)->letterhead->name);
        $design->update(['letterhead_id' => $letterhead->id]);
        $this->assertSame('Office', BookPrint::sample($design->refresh())->letterhead->name);

        // Every placeholder of the menu is filled, and none of a starting design is left out.
        foreach (LetterTemplateCategories::ofTheBooks() as $category) {
            $catalog = LetterComposer::catalog(null, [], $category->value);
            $sample = BookPlaceholders::sample($category);
            $this->assertSame([], array_diff_key($catalog, $sample));
            $this->assertStringNotContainsString('{{', BookPrint::sample($this->design($category))->bodyHtml());
        }
        $this->assertSame([], array_diff_key(LetterComposer::catalog(null, [], 'tax_invoice'), BookPlaceholders::ofInvoice($this->document(TradeDocumentKind::INVOICE, 1))));
        $this->assertSame([], array_diff_key(LetterComposer::catalog(null, [], 'receipt'), BookPlaceholders::ofReceipt($this->moved(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('fee_income'), 'net' => 10]))));
    }

    public function test_a_design_is_opened_from_its_list_and_previewed(): void
    {
        Livewire::test(ListReceipts::class)->assertActionHidden('edit_design');
        $receipt = $this->moved(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('fee_income'), 'net' => 10]);
        $this->mayEdit();
        $design = $this->design(LetterTemplateCategories::RECEIPT);
        Livewire::test(ListReceipts::class)->assertActionHasUrl('edit_design', LetterTemplateResource::getUrl('edit', ['record' => $design]));
        Livewire::test(ListTaxInvoices::class)->assertActionVisible('edit_design');

        Livewire::test(EditLetterTemplate::class, ['record' => $design->id])->callAction('previewPdf', [])->assertHasNoFormErrors()->assertFileDownloaded('preview.pdf');
        Livewire::test(EditLetterTemplate::class, ['record' => $design->id])->callAction('previewPdf', ['record_id' => $receipt->id])->assertHasNoFormErrors()->assertFileDownloaded('preview.pdf');
        $this->assertSame(1, MoneyEntry::count());
        $this->assertSame([], glob(storage_path('app/mpdf-tmp/book-*')));
    }
}
