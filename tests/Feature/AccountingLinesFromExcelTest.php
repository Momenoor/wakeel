<?php

namespace Tests\Feature;

use App\Enums\VatCode;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateTaxInvoice;
use App\Models\LedgerAccount;
use App\Models\TradeItem;
use App\Services\Accounting\TradeLinesFile;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** The lines of an invoice or a bill brought in from an Excel or CSV file. */
class AccountingLinesFromExcelTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
    }

    /** @param list<list<mixed>> $rows */
    private function excel(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lines').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRows(array_map(Row::fromValues(...), $rows));
        $writer->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    /** @param list<list<mixed>> $rows @return array{lines: list<array<string, mixed>>, notes: list<string>} */
    private function read(array $rows, bool $sale = false, ?int $account = null, VatCode $vat = VatCode::STANDARD): array
    {
        return app(TradeLinesFile::class)->read($this->excel($rows), false, $sale, ['account' => $account, 'vat' => $vat]);
    }

    private function action(): TestAction
    {
        return TestAction::make('importLines')->schemaComponent('lines-section');
    }

    public function test_the_lines_of_a_bill_are_read_by_their_headings(): void
    {
        $charges = LedgerAccount::query()->findOrFail($this->key('bank_charges'));
        $rent = TradeItem::create(['is_sale' => false, 'name' => 'Office rent', 'description' => 'Rent of the office', 'ledger_account_id' => $charges->id, 'vat_code' => VatCode::EXEMPT, 'unit_price' => 900, 'vat_recoverable' => false]);

        ['lines' => $lines, 'notes' => $notes] = $this->read([
            ['Supplier LLC'],
            ['Qty', 'Item', 'Description', 'Unit price (before VAT)', 'VAT', 'VAT amount', 'Account', 'Total incl. VAT'],
            [2, 'office  RENT', '', '', '', '', '', 1800],
            [3, '', 'Paper', '1,250.50', 0.05, 187.58, (int) $charges->code, 3939.08],
            [1, 'Toner', 'Black', 100, 'Zero-rated', '', $charges->name, 100],
            [],
            ['', '', 'Total', '', '', 187.58, '', 5839.08],
        ]);

        $this->assertCount(3, $lines);
        $this->assertEquals(['trade_item_id' => $rent->id, 'description' => 'Rent of the office', 'ledger_account_id' => $charges->id, 'quantity' => 2, 'unit_price' => 900, 'vat_code' => 'exempt', 'vat' => 0, 'vat_recoverable' => false], $lines[0]);
        $this->assertEquals(['trade_item_id' => null, 'description' => 'Paper', 'ledger_account_id' => $charges->id, 'quantity' => 3, 'unit_price' => 1250.5, 'vat_code' => 'standard', 'vat' => 187.58, 'vat_recoverable' => true], $lines[1]);
        $this->assertSame(['Toner — Black', 'zero'], [$lines[2]['description'], $lines[2]['vat_code']]);
        $this->assertCount(2, $notes);
        $this->assertStringContainsString('5', $notes[0]);
    }

    public function test_arabic_headings_and_amounts_without_a_price(): void
    {
        $account = $this->key('bank_charges');
        ['lines' => $lines, 'notes' => $notes] = $this->read([
            ['الوصف', 'الكمية', 'المبلغ', 'ضريبة القيمة المضافة'],
            ['قرطاسية', 4, 100, '5%'],
            ['خدمات', 3, 100, 'معفاة'],
        ], account: $account);

        $this->assertSame([], $notes);
        $this->assertEquals([4, 25, 5, 'standard'], [$lines[0]['quantity'], $lines[0]['unit_price'], $lines[0]['vat'], $lines[0]['vat_code']]);
        // A third of 100 is not a price to the fils: one of 100, so that the line is what the supplier asks.
        $this->assertEquals([1, 100, 'exempt'], [$lines[1]['quantity'], $lines[1]['unit_price'], $lines[1]['vat_code']]);
        $this->assertSame($account, $lines[1]['ledger_account_id']);
    }

    public function test_what_cannot_be_told_is_left_empty_and_said(): void
    {
        $rows = [
            ['Description', 'Quantity', 'Unit price', 'Amount', 'VAT %', 'Account'],
            ['A', 1, 10, 10, 0, 'No such account'],
            ['B', 2, 10, 15, 5, ''],
            ['C', 1, 'ask', '', 12, ''],
        ];
        ['lines' => $lines, 'notes' => $notes] = $this->read($rows, account: $this->key('bank_charges'));

        $this->assertSame([null, null], [$lines[0]['vat_code'], $lines[0]['ledger_account_id']]);
        $this->assertSame('standard', $lines[1]['vat_code']);
        $this->assertSame([null, null], [$lines[2]['unit_price'], $lines[2]['vat_code']]);
        $this->assertCount(4, $notes);
        // A bare 0 is what the other lines are, when those have no VAT.
        $this->assertSame('exempt', $this->read($rows, vat: VatCode::EXEMPT)['lines'][0]['vat_code']);
        // A sale is not reversed.
        $this->assertNull($this->read([['Description', 'Price', 'VAT'], ['A', 1, 'Reverse charge']], sale: true)['lines'][0]['vat_code']);
    }

    public function test_a_file_of_something_else_is_refused(): void
    {
        foreach ([[['Date', 'Balance'], ['2027-01-01', 5]], [['Description', 'Unit price']], [['Description', 'Unit price'], ...array_fill(0, TradeLinesFile::MOST + 1, ['A', 1])]] as $rows) {
            try {
                $this->read($rows);
                $this->fail('Read.');
            } catch (RuntimeException $refusal) {
                $this->assertNotSame('', $refusal->getMessage());
            }
        }
    }

    public function test_they_go_onto_the_bill_and_are_saved_with_it(): void
    {
        // By the test's clock a file just written is older than a day, and Livewire clears it.
        Carbon::setTestNow();
        $file = UploadedFile::fake()->createWithContent('lines.csv', "Description;Quantity;Unit price\nPaper;2;50\nInk;1;30\n");
        $page = Livewire::test(CreateSupplierBill::class)
            ->fillForm(['company_id' => $this->company->id, 'party_id' => $this->supplier->id, 'number' => 'S-77'])
            ->callAction($this->action(), ['file' => $file, 'ledger_account_id' => $this->key('bank_charges')])
            ->assertHasNoFormErrors()->assertNotified();

        $this->assertCount(2, $page->get('data.lines'));
        $page->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('trade_document_lines', ['description' => 'Paper', 'quantity' => 2, 'unit_price' => 50, 'net' => 100, 'vat' => 5]);
        $this->assertDatabaseHas('trade_document_lines', ['description' => 'Ink', 'net' => 30, 'vat' => 1.5]);
    }

    public function test_an_invoice_keeps_the_lines_typed_before_unless_they_are_replaced(): void
    {
        // By the test's clock a file just written is older than a day, and Livewire clears it.
        Carbon::setTestNow();
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('lines.csv', "Description,Price\nFees,1000\n");
        $page = Livewire::test(CreateTaxInvoice::class);
        $page->set('data.lines.'.array_key_first($page->get('data.lines')).'.description', 'Typed')
            ->callAction($this->action(), ['file' => $file()]);
        $this->assertSame(['Typed', 'Fees'], array_column($page->get('data.lines'), 'description'));
        $this->assertSame($this->key('fee_income'), array_values($page->get('data.lines'))[1]['ledger_account_id']);

        $page->callAction($this->action(), ['file' => $file(), 'replace' => true]);
        $this->assertSame(['Fees'], array_column($page->get('data.lines'), 'description'));

        $page->callAction($this->action(), ['file' => UploadedFile::fake()->create('lines.pdf')])->assertHasFormErrors(['file']);
    }

    public function test_the_file_to_fill_is_read_back(): void
    {
        TradeItem::create(['is_sale' => true, 'name' => 'Expert fees', 'ledger_account_id' => $this->key('fee_income'), 'vat_code' => VatCode::STANDARD]);

        foreach (['en', 'ar'] as $language) {
            app()->setLocale($language);
            $path = app(TradeLinesFile::class)->sample(true);

            try {
                app(TradeLinesFile::class)->read($path, false, true, ['account' => null, 'vat' => VatCode::STANDARD]);
                $this->fail('An empty file was read.');
            } catch (RuntimeException $refusal) {
                // Its headings are known; only the lines are missing.
                $this->assertSame(__('No lines were found in this file.'), $refusal->getMessage());
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_the_file_to_fill_is_downloaded_from_the_window_which_stays_open(): void
    {
        Livewire::test(CreateSupplierBill::class)
            ->callAction([$this->action(), TestAction::make('sampleLines')])
            ->assertFileDownloaded('bill-lines.xlsx')
            ->assertActionMounted($this->action());
    }
}
