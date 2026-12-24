<?php

namespace App\Services\Accounting;

use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Models\Company;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\TradeDocumentLine;
use App\Support\Currency;
use App\Support\EInvoiceParty;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Collection;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * A tax invoice or credit note as an electronic one: a UBL 2.1 file in the UAE's format, PINT AE Billing 1.0.4
 * (docs.peppol.eu/poac/ae/pint-ae) — what the accredited service provider, once the office has one, is given to check,
 * send to the customer and report to the Federal Tax Authority. Nothing is sent from here.
 */
class EInvoice
{
    private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    /** The Peppol scheme of a UAE tax number, and the addresses the format gives customers who have none there. */
    private const UAE_SCHEME = '0235';

    private const NOT_REGISTERED = '9900000098';

    private const EXPORT = '9900000099';

    private DOMDocument $dom;

    /**
     * What is missing or wrong, in words; empty for one that is ready.
     *
     * @return list<string>
     */
    public function problems(TradeDocument $document): array
    {
        if (! $document->kind->isSale() || $document->is_opening || ! $document->isPosted()) {
            return [__('An electronic invoice is of a tax invoice or credit note issued here.')];
        }

        $seller = $this->seller($document);
        $buyer = $this->buyer($document);
        $lines = $document->lines;

        if ($buyer['not_in_business'] ?? false) {
            return [__('The customer is a private individual, not in business: no electronic invoice is needed.')];
        }

        $problems = [...$this->sellerProblems($seller), ...$this->buyerProblems($buyer)];

        // Not a taxable supply: its customer is named by its licence.
        if ($this->isOutOfScope($lines) && blank($buyer['legal_id'] ?? null)) {
            $problems[] = __('Customer: its licence or identity number is needed on an invoice without VAT.');
        }
        if ($lines->contains(fn (TradeDocumentLine $line): bool => $line->vat_code === VatCode::EXEMPT)) {
            $problems[] = __('An exempt line needs one of the law\'s four reasons (financial services, homes, bare land, local transport): not made here.');
        }
        if ($lines->contains(fn (TradeDocumentLine $line): bool => (float) $line->net < 0)) {
            $problems[] = __('A line below zero is not accepted: take it off the line it reduces, or issue a credit note.');
        }

        $standard = $lines->where('vat_code', VatCode::STANDARD);

        if (abs(round((float) $standard->sum('net') * 0.05, 2) - (float) $standard->sum('vat')) > 0.02) {
            $problems[] = __('Its VAT is not 5% of its amount.');
        }
        if ($document->kind === TradeDocumentKind::CREDIT_NOTE && $document->credit_reason === null) {
            $problems[] = __('Choose why the credit note is issued, by the VAT law.');
        }

        return $problems;
    }

    /** @param array<string, mixed> $seller @return list<string> */
    public function sellerProblems(array $seller): array
    {
        return $this->told(__('Company'), [
            ...$this->taxNumberProblems($seller),
            __('its tax registration number (TRN)') => blank($seller['trn'] ?? null),
            __('its trade licence number') => blank($seller['legal_id'] ?? null),
            __('who issued its trade licence') => blank($seller['legal_id_authority'] ?? null),
            __('its emirate') => blank($seller['region'] ?? null),
            __('its street') => blank($seller['street'] ?? null),
            __('its city') => blank($seller['city'] ?? null),
        ]);
    }

    /** @param array<string, mixed> $buyer @return list<string> */
    public function buyerProblems(array $buyer): array
    {
        if ($buyer['not_in_business'] ?? false) {
            return [];
        }

        $here = $buyer['country'] === 'AE';

        return $this->told(__('Customer'), [
            ...$this->taxNumberProblems($buyer),
            __('its tax number, or its licence or identity number') => blank($buyer['tin'] ?? null) && blank($buyer['legal_id'] ?? null),
            __('what its licence or identity number is') => $here && filled($buyer['legal_id'] ?? null) && blank($buyer['legal_id_type'] ?? null),
            __('who issued its licence') => filled($buyer['legal_id'] ?? null) && in_array($buyer['legal_id_type'] ?? null, ['TL', 'PAS'], true) && blank($buyer['legal_id_authority'] ?? null),
            __('its emirate, or its state abroad') => blank($buyer['region'] ?? null) || ($here && ! in_array($buyer['region'], EInvoiceParty::EMIRATES, true)),
            __('its street') => blank($buyer['street'] ?? null),
            __('its city') => blank($buyer['city'] ?? null),
        ]);
    }

    /** @param array<string, mixed> $side @return array<string, bool> */
    private function taxNumberProblems(array $side): array
    {
        return $side['country'] !== 'AE' ? [] : [
            __('a TRN of 15 digits, from 1 to 03') => filled($side['trn'] ?? null) && ! preg_match('/^1\d{12}03$/', (string) $side['trn']),
            __('a tax identification number (TIN) of 10 digits that starts with 1') => filled($side['tin'] ?? null) && ! preg_match('/^1\d{9}$/', (string) $side['tin']),
        ];
    }

    /** @param array<string, bool> $missing @return list<string> */
    private function told(string $side, array $missing): array
    {
        return array_map(fn (string $what): string => $side.': '.$what.'.', array_keys(array_filter($missing)));
    }

    public function fileName(TradeDocument $document): string
    {
        return preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $document->number).'.xml';
    }

    public function xml(TradeDocument $document): string
    {
        $problems = $this->problems($document);

        if ($problems !== []) {
            throw new RuntimeException(implode(' ', $problems));
        }

        $document->loadMissing(['lines', 'credits', 'company', 'party']);
        $credit = $document->kind === TradeDocumentKind::CREDIT_NOTE;
        $name = $credit ? 'CreditNote' : 'Invoice';
        $seller = $this->seller($document);
        $buyer = $this->buyer($document);
        $outOfScope = $this->isOutOfScope($document->lines);
        $export = $this->isExport($document, $buyer);
        $currency = $document->currency;

        $this->dom = new DOMDocument('1.0', 'UTF-8');
        $this->dom->formatOutput = true;
        $root = $this->dom->createElementNS("urn:oasis:names:specification:ubl:schema:xsd:{$name}-2", $name);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::CAC);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::CBC);
        $this->dom->appendChild($root);

        // The order of the elements is the format's.
        $this->fill($root, [
            'cbc:CustomizationID' => 'urn:peppol:pint:billing-1@ae-1',
            'cbc:ProfileID' => 'urn:peppol:bis:billing',
            // Free zone, deemed supply, margin scheme, summary, continuous, agent, e-commerce, export.
            'cbc:ProfileExecutionID' => (($seller['free_zone'] ?? false) || ($buyer['free_zone'] ?? false) ? '1' : '0').'000000'.($export ? '1' : '0'),
            'cbc:ID' => $document->number,
            // The same each time it is made.
            'cbc:UUID' => Uuid::uuid5(Uuid::NAMESPACE_URL, $seller['trn'].'/'.$document->number)->toString(),
            'cbc:IssueDate' => $document->date->toDateString(),
            ...($credit ? [] : [
                'cbc:DueDate' => ($document->due_date ?? $document->date)->toDateString(),
                'cbc:InvoiceTypeCode' => $outOfScope ? '480' : '380',
            ]),
            ...($credit ? ['cbc:CreditNoteTypeCode' => $outOfScope ? '81' : '381'] : []),
            'cbc:Note' => $document->description,
            // The day of the supply, when it was before.
            ...(! $credit && $document->supply_date?->lt($document->date) ? ['cbc:TaxPointDate' => $document->supply_date->toDateString()] : []),
            'cbc:DocumentCurrencyCode' => $currency,
            ...($document->isForeign() ? ['cbc:TaxCurrencyCode' => Currency::CODE] : []),
            'cbc:BuyerReference' => $document->reference,
            ...($credit ? [
                'cac:DiscrepancyResponse' => ['cbc:ResponseCode' => $document->credit_reason->value],
                'cac:BillingReference' => ['cac:InvoiceDocumentReference' => ['cbc:ID' => $document->credits->number, 'cbc:IssueDate' => $document->credits->date->toDateString()]],
            ] : []),
            ...($document->isForeign() ? ['cac:AdditionalDocumentReference' => [
                'cbc:ID' => $document->number,
                'cbc:DocumentTypeCode' => 'aedtotal-incl-vat',
                'cbc:DocumentDescription' => 'AED '.$this->number(array_sum($this->inDirhams($document))),
            ]] : []),
            'cac:AccountingSupplierParty' => ['cac:Party' => $this->party($seller, $seller['tin'])],
            'cac:AccountingCustomerParty' => ['cac:Party' => $this->party($buyer, $this->addressOf($buyer, $export))],
            // Who uses what is supplied in a free zone: the customer itself.
            ...(($seller['free_zone'] ?? false) || ($buyer['free_zone'] ?? false) ? ['cac:BuyerCustomerParty' => ['cac:Party' => ['cac:PartyIdentification' => ['cbc:ID' => $buyer['trn'] ?? $buyer['tin'] ?? $buyer['legal_id'] ?? $buyer['name']]]]] : []),
            ...($export ? ['cac:Delivery' => ['cac:DeliveryLocation' => ['cac:Address' => $this->address($buyer)]]] : []),
            // How it will be paid is not known when it is issued ("instrument not defined").
            ...($credit ? [] : ['cac:PaymentMeans' => ['cbc:PaymentMeansCode' => '1']]),
            'cac:PaymentTerms' => ['cbc:Note' => $document->snapshot['company']['invoice_payment_details'] ?? null],
            ...($document->isForeign() ? ['cac:TaxExchangeRate' => ['cbc:SourceCurrencyCode' => $currency, 'cbc:TargetCurrencyCode' => Currency::CODE, 'cbc:CalculationRate' => rtrim(rtrim(number_format((float) $document->rate, 6, '.', ''), '0'), '.')]] : []),
        ]);

        $this->taxTotals($root, $document);
        $this->fill($root, ['cac:LegalMonetaryTotal' => [
            'cbc:LineExtensionAmount' => $this->money($document->net, $currency),
            'cbc:TaxExclusiveAmount' => $this->money($document->net, $currency),
            'cbc:TaxInclusiveAmount' => $this->money($document->total, $currency),
            'cbc:PayableAmount' => $this->money($document->total, $currency),
        ]]);

        foreach ($document->lines->values() as $position => $line) {
            $this->line($root, $document, $line, $position);
        }

        return $this->dom->saveXML();
    }

    /** @return array<string, mixed> as issued, what was filled in since taken from the company today */
    private function seller(TradeDocument $document): array
    {
        return [...EInvoiceParty::ofCompany($document->company ?? new Company), ...array_filter($document->snapshot['company']['e_invoice'] ?? [], filled(...))];
    }

    /** @return array<string, mixed> */
    private function buyer(TradeDocument $document): array
    {
        return [...EInvoiceParty::ofParty($document->party ?? new Party), ...array_filter($document->snapshot['party']['e_invoice'] ?? [], filled(...))];
    }

    /** Whether nothing on it is of VAT at all. @param Collection<int, TradeDocumentLine> $lines */
    private function isOutOfScope(Collection $lines): bool
    {
        return $lines->every(fn (TradeDocumentLine $line): bool => in_array($line->vat_code, [VatCode::OUT_OF_SCOPE, VatCode::EXEMPT], true));
    }

    /** Work for a customer abroad, zero-rated as such. @param array<string, mixed> $buyer */
    private function isExport(TradeDocument $document, array $buyer): bool
    {
        return $buyer['country'] !== 'AE' && $document->lines->contains(fn (TradeDocumentLine $line): bool => $line->vat_code === VatCode::ZERO);
    }

    /** @param array<string, mixed> $buyer */
    private function addressOf(array $buyer, bool $export): string
    {
        return match (true) {
            $buyer['country'] === 'AE' && filled($buyer['tin'] ?? null) => (string) $buyer['tin'],
            $export => self::EXPORT,
            default => self::NOT_REGISTERED,
        };
    }

    /** @param array<string, mixed> $side @return array<string, mixed> */
    private function party(array $side, string $address): array
    {
        $here = $side['country'] === 'AE';
        $legalId = $side['legal_id'] ?? null;
        $type = $side['legal_id_type'] ?? null;

        return [
            'cbc:EndpointID' => [$address, ['schemeID' => self::UAE_SCHEME]],
            // Named by one of its numbers when it has no TRN.
            ...(blank($side['trn'] ?? null) ? ['cac:PartyIdentification' => ['cbc:ID' => $side['tin'] ?? $legalId]] : []),
            'cac:PostalAddress' => $this->address($side),
            ...($here && filled($side['trn'] ?? null) ? ['cac:PartyTaxScheme' => ['cbc:CompanyID' => $side['trn'], 'cac:TaxScheme' => ['cbc:ID' => 'VAT']]] : []),
            'cac:PartyLegalEntity' => [
                'cbc:RegistrationName' => $side['name'],
                'cbc:CompanyID' => $legalId === null ? null : [$legalId, array_filter($here ? ['schemeAgencyID' => $type, 'schemeAgencyName' => $side['legal_id_authority'] ?? null] : [], filled(...))],
            ],
        ];
    }

    /** @param array<string, mixed> $side @return array<string, mixed> */
    private function address(array $side): array
    {
        return [
            'cbc:StreetName' => $side['street'],
            'cbc:CityName' => $side['city'],
            'cbc:CountrySubentity' => $side['region'],
            'cac:Country' => ['cbc:IdentificationCode' => $side['country']],
        ];
    }

    private function taxTotals(DOMElement $root, TradeDocument $document): void
    {
        $total = $this->fill($root, ['cac:TaxTotal' => ['cbc:TaxAmount' => $this->money($document->vat, $document->currency), 'cbc:TaxIncludedIndicator' => 'false']]);

        foreach ($document->lines->groupBy(fn (TradeDocumentLine $line): string => $this->category($line->vat_code)) as $category => $lines) {
            $this->fill($total, ['cac:TaxSubtotal' => [
                'cbc:TaxableAmount' => $this->money($lines->sum('net'), $document->currency),
                'cbc:TaxAmount' => $this->money($lines->sum('vat'), $document->currency),
                'cac:TaxCategory' => $this->taxCategory((string) $category),
            ]]);
        }

        if ($document->isForeign()) {
            $this->fill($root, ['cac:TaxTotal' => ['cbc:TaxAmount' => $this->money($this->inDirhams($document)['vat'], Currency::CODE)]]);
        }
    }

    private function line(DOMElement $root, TradeDocument $document, TradeDocumentLine $line, int $position): void
    {
        $credit = $document->kind === TradeDocumentKind::CREDIT_NOTE;
        $price = $this->money($line->unit_price, $document->currency);
        // What a line is in dirhams is always given.
        $rate = (float) $document->rate;
        $vat = round((float) $line->vat * $rate, 2);
        $text = $line->description ?: $document->description ?: $line->account->displayName();

        $this->fill($root, [$credit ? 'cac:CreditNoteLine' : 'cac:InvoiceLine' => [
            'cbc:ID' => (string) ($position + 1),
            $credit ? 'cbc:CreditedQuantity' : 'cbc:InvoicedQuantity' => [rtrim(rtrim((string) $line->quantity, '0'), '.'), ['unitCode' => 'C62']],
            'cbc:LineExtensionAmount' => $this->money($line->net, $document->currency),
            'cac:Item' => [
                'cbc:Description' => $text,
                'cbc:Name' => mb_substr((string) $text, 0, 100),
                'cac:ClassifiedTaxCategory' => $this->taxCategory($this->category($line->vat_code)),
            ],
            'cac:Price' => [
                'cbc:PriceAmount' => $price,
                'cbc:BaseQuantity' => ['1', ['unitCode' => 'C62']],
                'cac:AllowanceCharge' => ['cbc:ChargeIndicator' => 'false', 'cbc:Amount' => $this->money(0, $document->currency), 'cbc:BaseAmount' => $price],
            ],
            'cac:ItemPriceExtension' => [
                'cbc:Amount' => $this->money(round((float) $line->net * $rate, 2) + $vat, Currency::CODE),
                'cac:TaxTotal' => ['cbc:TaxAmount' => $this->money($vat, Currency::CODE)],
            ],
        ]]);
    }

    private function category(VatCode $code): string
    {
        return match ($code) {
            VatCode::STANDARD => 'S',
            VatCode::ZERO => 'Z',
            VatCode::EXEMPT => 'E',
            VatCode::OUT_OF_SCOPE => 'O',
            VatCode::REVERSE_CHARGE => 'AE',
        };
    }

    /** @return array<string, mixed> */
    private function taxCategory(string $category): array
    {
        return [
            'cbc:ID' => $category,
            'cbc:Percent' => match ($category) {
                'S' => '5',
                'Z' => '0',
                default => null,
            },
            'cac:TaxScheme' => ['cbc:ID' => 'VAT'],
        ];
    }

    /** @return array{net: float, vat: float} in dirhams, as in the books */
    private function inDirhams(TradeDocument $document): array
    {
        return ['net' => (float) $document->base_net, 'vat' => (float) $document->base_vat];
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function money(float|string $amount, string $currency): array
    {
        return [$this->number($amount), ['currencyID' => $currency]];
    }

    private function number(float|string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * Elements under another: name => its text, [text, attributes], or the elements within it; one without a text is
     * left out.
     *
     * @param  array<string, mixed>  $elements
     * @return DOMElement the last one added
     */
    private function fill(DOMElement $parent, array $elements): DOMElement
    {
        $added = $parent;

        foreach ($elements as $name => $content) {
            [$text, $attributes, $within] = match (true) {
                ! is_array($content) => [$content, [], []],
                array_is_list($content) => [$content[0], $content[1], []],
                default => [null, [], $content],
            };

            if ($within === [] && blank($text)) {
                continue;
            }

            $element = $this->dom->createElementNS(str_starts_with($name, 'cac:') ? self::CAC : self::CBC, $name);
            foreach ($attributes as $attribute => $value) {
                $element->setAttribute($attribute, $value);
            }
            if ($within === []) {
                // Text a form took with a control character in it makes no XML.
                $element->appendChild($this->dom->createTextNode(preg_replace('/[^\P{C}\n\t]/u', '', (string) $text)));
            } else {
                $this->fill($element, $within);
                if (! $element->hasChildNodes()) {
                    continue;
                }
            }
            $added = $parent->appendChild($element);
        }

        return $added;
    }
}
