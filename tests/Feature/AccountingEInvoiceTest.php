<?php

namespace Tests\Feature;

use App\Enums\CreditReason;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Mms\Resources\Parties\Pages\EditParty;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListTaxInvoices;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewTaxInvoice;
use App\Models\TradeDocument;
use App\Services\Accounting\EInvoice;
use App\Services\Accounting\TradeDocuments;
use App\Support\EInvoiceParty;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/**
 * The electronic invoice's file, against the rules of PINT AE Billing 1.0.4 that a tax invoice of the office meets —
 * written here from the published ones (docs.peppol.eu/poac/ae/pint-ae), by the names they have there.
 */
class AccountingEInvoiceTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    private const RULES = [
        'aligned-ibrp-001-ae' => 'starts-with(/*/cbc:CustomizationID, "urn:peppol:pint:billing-1@ae-1")',
        'aligned-ibrp-002-ae' => '/*/cbc:ProfileID = "urn:peppol:bis:billing"',
        'ibr-154-ae' => 'string-length(/*/cbc:ProfileExecutionID) = 8 and translate(/*/cbc:ProfileExecutionID, "01", "") = ""',
        'ibr-193-ae' => 'string-length(/*/cbc:UUID) = 36',
        'ibr-143-ae' => '//cac:AccountingSupplierParty//cbc:StreetName and //cac:AccountingSupplierParty//cbc:CityName and //cac:AccountingSupplierParty//cbc:CountrySubentity',
        'ibr-144-ae' => '//cac:AccountingCustomerParty//cbc:StreetName and //cac:AccountingCustomerParty//cbc:CityName and //cac:AccountingCustomerParty//cbc:CountrySubentity',
        'ibr-128-ae' => 'not(//*[cac:Country/cbc:IdentificationCode = "AE"][not(contains(" AUH DXB SHJ UAQ FUJ AJM RAK ", concat(" ", cbc:CountrySubentity, " ")))])',
        'ibr-132-ae' => 'not(//cac:PartyTaxScheme/cbc:CompanyID[string-length(.) != 15 or not(starts-with(., "1")) or substring(., 14) != "03"])',
        'ibr-134-ae' => '/*/cac:AccountingSupplierParty/cac:Party/cac:PartyTaxScheme[cac:TaxScheme/cbc:ID = "VAT"]/cbc:CompanyID',
        'ibr-135-ae' => '//cac:AccountingCustomerParty/cac:Party[cac:PartyIdentification/cbc:ID or cac:PartyTaxScheme/cbc:CompanyID or starts-with(cbc:EndpointID, "1")] or substring(/*/cbc:ProfileExecutionID, 8) = "1"',
        'ibr-136-ae' => 'not(//cbc:InvoiceTypeCode = "480" or //cbc:CreditNoteTypeCode = "81") or //cac:AccountingCustomerParty//cac:PartyLegalEntity/cbc:CompanyID',
        'ibr-150-ae' => '//cac:AccountingSupplierParty//cac:PartyLegalEntity/cbc:CompanyID',
        'ibr-101/172-ae' => 'not(//cbc:CompanyID[@schemeAgencyID = "TL"][not(@schemeAgencyName)])',
        'ibr-055-ae' => '/ubl:Invoice or //cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID',
        'ibr-158-ae' => '/ubl:Invoice or //cbc:CreditNoteTypeCode = "81" or //cac:DiscrepancyResponse/cbc:ResponseCode',
        'ibr-127-ae' => '/cn:CreditNote or /*/cbc:DueDate',
        'ibr-191-ae' => '/cn:CreditNote or //cac:PaymentMeans/cbc:PaymentMeansCode',
        'ibr-151-ae' => 'not(//cbc:InvoiceTypeCode = "380" or //cbc:CreditNoteTypeCode = "381") or //cac:ClassifiedTaxCategory[cbc:ID != "E" and cbc:ID != "O"]',
        'ibr-007-ae' => 'not(starts-with(/*/cbc:ProfileExecutionID, "1")) or /*/cac:BuyerCustomerParty/cac:Party/cac:PartyIdentification/cbc:ID',
        'ibr-152-ae' => 'substring(/*/cbc:ProfileExecutionID, 8) != "1" or //cac:DeliveryLocation/cac:Address[cbc:StreetName and cbc:CityName and cbc:CountrySubentity]',
        'ibr-125-ae' => 'not(//cac:Item[not(cbc:Description)])',
        'ibr-126-ae' => 'not(//cac:Price[not(cbc:BaseQuantity) or not(cac:AllowanceCharge/cbc:BaseAmount)])',
        'ibr-190-ae' => 'not(//*[cbc:ID = "S"][cbc:Percent != 5])',
        'aligned-ibrp-o-05' => 'not(//*[cbc:ID = "O"][cbc:Percent])',
        'ibr-104/194-ae' => 'not(//*[self::cac:InvoiceLine or self::cac:CreditNoteLine][not(cac:ItemPriceExtension/cbc:Amount) or not(cac:ItemPriceExtension/cac:TaxTotal/cbc:TaxAmount)])',
        'ibr-153/159-ae' => '/*/cbc:DocumentCurrencyCode = "AED" or //cac:TaxExchangeRate[cbc:SourceCurrencyCode = /*/cbc:DocumentCurrencyCode][cbc:TargetCurrencyCode = "AED"]/cbc:CalculationRate',
        'ibr-175-ae' => '/*/cbc:DocumentCurrencyCode = "AED" or (/*/cbc:TaxCurrencyCode = "AED" and /*/cac:TaxTotal/cbc:TaxAmount[@currencyID = "AED"] and //cac:AdditionalDocumentReference[cbc:DocumentTypeCode = "aedtotal-incl-vat"]/cbc:DocumentDescription)',
        'ibr-126' => 'not(//*[@currencyID != /*/cbc:DocumentCurrencyCode][not(ancestor::cac:ItemPriceExtension)][not(../self::cac:TaxTotal)])',
        'ibr-co-10' => 'round(sum(//*[self::cac:InvoiceLine or self::cac:CreditNoteLine]/cbc:LineExtensionAmount) * 100) = round(//cac:LegalMonetaryTotal/cbc:LineExtensionAmount * 100)',
        'ibr-co-14' => 'round(sum(//cac:TaxSubtotal/cbc:TaxAmount) * 100) = round(/*/cac:TaxTotal[1]/cbc:TaxAmount * 100)',
        'ibr-co-15' => 'round((//cbc:TaxExclusiveAmount + /*/cac:TaxTotal[1]/cbc:TaxAmount) * 100) = round(//cbc:TaxInclusiveAmount * 100)',
        'ibr-co-16' => '//cbc:PayableAmount = //cbc:TaxInclusiveAmount',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
        $this->company->update(['trn' => '100000000000003', 'emirate' => 'dubai', 'trade_license_no' => '12345', 'license_authority' => 'DET', 'e_invoice' => ['street' => 'Tower One, First Street', 'city' => 'Dubai']]);
        $this->client->update(['trn' => '100999999900003', 'e_invoice' => ['street' => 'Second Street', 'city' => 'Abu Dhabi', 'region' => 'AUH']]);
    }

    private function xpath(TradeDocument $document): DOMXPath
    {
        $dom = new DOMDocument;
        $dom->loadXML(app(EInvoice::class)->xml($document->fresh()));
        $xpath = new DOMXPath($dom);
        foreach (['ubl' => 'Invoice-2', 'cn' => 'CreditNote-2', 'cac' => 'CommonAggregateComponents-2', 'cbc' => 'CommonBasicComponents-2'] as $prefix => $of) {
            $xpath->registerNamespace($prefix, 'urn:oasis:names:specification:ubl:schema:xsd:'.$of);
        }
        foreach (self::RULES as $name => $rule) {
            $this->assertTrue($xpath->evaluate('boolean('.$rule.')'), $name);
        }

        return $xpath;
    }

    /** @param list<string> $paths @return list<string> */
    private function read(DOMXPath $xpath, array $paths): array
    {
        return array_map(fn (string $path): string => $xpath->evaluate('string('.$path.')'), $paths);
    }

    public function test_a_tax_invoice_meets_the_rules(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, more: ['due_date' => '2027-03-10', 'supply_date' => '2027-02-01', 'description' => 'Report & <hearing>']);
        $xml = $this->xpath($invoice);

        $this->assertSame(
            ['380', '00000000', '2027-03-10', '2027-02-01', '1000000000', '1009999999', 'DXB', '1050.00', 'Report & <hearing>', '1050.00', '50.00'],
            $this->read($xml, ['//cbc:InvoiceTypeCode', '//cbc:ProfileExecutionID', '//cbc:DueDate', '//cbc:TaxPointDate', '//cac:AccountingSupplierParty//cbc:EndpointID', '//cac:AccountingCustomerParty//cbc:EndpointID', '//cbc:CountrySubentity', '//cbc:PayableAmount', '/*/cbc:Note', '//cac:ItemPriceExtension/cbc:Amount', '//cac:ItemPriceExtension//cbc:TaxAmount']),
        );
        $this->assertSame(app(EInvoice::class)->xml($invoice), app(EInvoice::class)->xml($invoice->fresh()));

        // As issued, though the customer has moved since.
        $this->client->update(['legal_name' => 'Renamed', 'e_invoice' => ['street' => 'Third Street', 'city' => 'Al Ain', 'region' => 'AUH']]);
        $this->assertSame(['Second Street'], $this->read($this->xpath($invoice), ['//cac:AccountingCustomerParty//cbc:StreetName']));
    }

    public function test_a_credit_note_an_export_and_an_invoice_without_vat(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);
        $note = app(TradeDocuments::class)->draftCredit($invoice);
        $note->update(['description' => 'Agreed less', 'date' => '2027-03-01']);
        app(TradeDocuments::class)->post($note, $this->keeper);
        $this->assertCount(1, app(EInvoice::class)->problems($note->fresh()));

        Livewire::test(ViewTaxInvoice::class, ['record' => $note->id])
            ->callAction('e_invoice', ['credit_reason' => CreditReason::AMOUNT_CHANGED->value])->assertHasNoFormErrors()->assertFileDownloaded($note->fresh()->number.'.xml');
        $this->assertSame(['381', 'DL8.61.1.C', $invoice->number, '1050.00'], $this->read($this->xpath($note), ['//cbc:CreditNoteTypeCode', '//cbc:ResponseCode', '//cac:InvoiceDocumentReference/cbc:ID', '//cbc:PayableAmount']));

        $this->client->update(['trn' => null, 'e_invoice' => ['country' => 'GB', 'region' => 'London', 'street' => 'High Street', 'city' => 'London', 'legal_id' => '0099']]);
        $export = $this->document(TradeDocumentKind::INVOICE, 100, VatCode::ZERO, ['currency' => 'USD', 'rate' => 3.6725]);
        $this->assertSame(
            ['00000001', '9900000099', 'AED 367.25', '3.6725', '100.00', '367.25', 'USD'],
            $this->read($this->xpath($export), ['//cbc:ProfileExecutionID', '//cac:AccountingCustomerParty//cbc:EndpointID', '//cbc:DocumentDescription', '//cbc:CalculationRate', '//cbc:PayableAmount', '//cac:ItemPriceExtension/cbc:Amount', '//cbc:PayableAmount/@currencyID']),
        );

        // Here, in a free zone, known by its licence alone.
        $this->client->update(['e_invoice' => ['region' => 'DXB', 'street' => 'Lake Street', 'city' => 'Dubai', 'legal_id' => 'FZ-1', 'legal_id_type' => 'TL', 'legal_id_authority' => 'DMCC', 'free_zone' => true]]);
        $plain = $this->document(TradeDocumentKind::INVOICE, 100, VatCode::OUT_OF_SCOPE);
        $this->assertSame(['480', '10000000', '9900000098', 'FZ-1', 'TL', 'O'], $this->read($this->xpath($plain), ['//cbc:InvoiceTypeCode', '//cbc:ProfileExecutionID', '//cac:AccountingCustomerParty//cbc:EndpointID', '//cac:BuyerCustomerParty//cbc:ID', '//cac:AccountingCustomerParty//cac:PartyLegalEntity/cbc:CompanyID/@schemeAgencyID', '//cac:TaxSubtotal//cbc:ID']));
    }

    public function test_what_is_missing_is_told_and_no_file_is_made(): void
    {
        $this->client->update(['trn' => '100999999900004', 'e_invoice' => ['tin' => '2009999999']]);
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000);
        $problems = app(EInvoice::class)->problems($invoice);
        $this->assertCount(5, $problems, implode("\n", $problems));
        $this->assertRefused(fn () => app(EInvoice::class)->xml($invoice));

        Livewire::test(ViewTaxInvoice::class, ['record' => $invoice->id])->callAction('e_invoice')->assertNoFileDownloaded()->assertNotified();
        Livewire::test(ListTaxInvoices::class)->mountAction('e_invoice_check')->assertMountedActionModalSee([$this->client->name, __('Every company has what it needs.')]);

        $this->client->update(['e_invoice' => ['not_in_business' => true]]);
        $this->assertSame([], app(EInvoice::class)->buyerProblems(EInvoiceParty::ofParty($this->client->fresh())));
        $this->assertCount(1, app(EInvoice::class)->problems($invoice->fresh()));
        $this->assertCount(1, app(EInvoice::class)->problems($this->document(TradeDocumentKind::BILL, 10)));
    }

    public function test_the_customer_form_takes_its_details(): void
    {
        $this->actingAs($this->userWith('ViewAny:Party', 'View:Party', 'Update:Party'));
        Livewire::test(EditParty::class, ['record' => $this->client->id])
            ->fillForm(['role.role' => ['party'], 'e_invoice.legal_id' => 'L-77', 'e_invoice.legal_id_type' => 'TL', 'e_invoice.legal_id_authority' => 'DET'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['L-77', 'AUH'], [$this->client->fresh()->e_invoice['legal_id'], $this->client->fresh()->e_invoice['region']]);
        $this->assertSame('AE', array_key_first(EInvoiceParty::countries()));
        $this->assertArrayNotHasKey('EU', EInvoiceParty::countries());
    }
}
