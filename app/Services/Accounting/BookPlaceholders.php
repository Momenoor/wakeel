<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\LetterTemplateCategories;
use App\Enums\MoneyMethod;
use App\Enums\VatCode;
use App\Models\Company;
use App\Models\MoneyEntry;
use App\Models\MoneyLine;
use App\Models\TradeDocument;
use App\Models\TradeDocumentLine;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Support\Currency;
use App\Support\MatterSearch;
use App\Support\Vat;
use NumberFormatter;

/**
 * The placeholders of an invoice's, a credit note's and a receipt's design (letter templates of those categories):
 * {{company.*}} from the company it is of, {{customer.*}}, {{invoice.*}} or {{receipt.*}}. Each is a list of one as
 * well, so a table row written {{each invoice.due_date}} … {{/each}} is there only when it has a value.
 */
class BookPlaceholders
{
    /** Values that are pictures, not text. */
    public const PICTURES = ['company.logo', 'company.stamp'];

    /** A line break within a value (LetterComposer writes it as one). */
    public const BREAK = "\u{2028}";

    /** @param  string|null  $bank  the bank details of its design; none: as issued @return array<string, string> */
    public static function ofInvoice(TradeDocument $document, ?string $bank = null): array
    {
        $document->loadMissing(['lines', 'credits', 'party', 'company', 'matter']);
        $company = $document->company;
        $party = $document->party;
        $note = $document->kind->reduces();
        // As issued; a draft, and what was not known then, as things are now.
        $said = array_filter($document->snapshot['company'] ?? [], filled(...)) + $company->invoiceDetails();
        $said['invoice_payment_details'] = $bank ?? $said['invoice_payment_details'];
        $customer = $document->snapshot['party'] ?? ['name' => $party->legal_name ?: $party->name, 'name_en' => $party->name_en, 'trn' => $party->trn, 'address' => $party->address];

        $total = (float) $document->total;
        $credited = $note ? 0.0 : round((float) $document->creditNotes()->posted()->sum('total'), 2);
        $open = $document->isPosted() ? $document->openAmount() : $total;
        $money = fn ($amount): string => self::money($amount);
        $foreign = $document->isForeign();
        $day = fn ($date): string => $date !== null && ! $date->isSameDay($document->date) ? $date->format('d/m/Y') : '';
        $byRate = $document->lines->groupBy(fn (TradeDocumentLine $line): string => self::rateOf($line->vat_code));

        $detail = fn (TradeDocumentLine $line): string => collect([
            (float) $line->quantity !== 1.0 ? rtrim(rtrim((string) $line->quantity, '0'), '.').' × '.$money($line->unit_price) : null,
            $byRate->count() > 1 ? self::rateOf($line->vat_code) : null,
        ])->filter()->map(fn (string $about): string => self::BREAK.$about)->implode('');

        return [
            ...self::company($company, $said, $document->isPosted()),
            ...self::scalars([
                'customer.name' => $customer['name'] ?? '',
                'customer.name_en' => ($customer['name_en'] ?? '') === ($customer['name'] ?? '') ? '' : $customer['name_en'] ?? '',
                'customer.trn' => $customer['trn'] ?? '',
                'customer.address' => $customer['address'] ?? '',
                'invoice.mark' => $document->isPosted() ? '' : 'DRAFT',
                'invoice.number' => $document->displayNumber(),
                'invoice.date' => $document->date->format('d/m/Y'),
                'invoice.supply_date' => $day($document->supply_date),
                'invoice.due_date' => $note ? '' : $day($document->due_date),
                'invoice.original' => $document->credits?->displayNumber() ?? '',
                'invoice.original_date' => $document->credits?->date->format('d/m/Y') ?? '',
                'invoice.reference' => $document->reference,
                'invoice.description' => $document->description,
                'invoice.matter' => $document->matter ? MatterSearch::label($document->matter, short: true) : '',
                'invoice.currency' => $document->currency,
                'invoice.net' => $money($document->net),
                'invoice.vat' => $money($document->vat),
                'invoice.total' => $money($total),
                'invoice.total.words' => self::words($total, $foreign ? '/100' : ' fils'),
                'invoice.credited' => $credited > 0 ? $money($credited) : '',
                'invoice.paid' => $money(round($total - $credited - $open, 2)),
                'invoice.open' => $money($open),
                // The law wants the VAT in dirhams, with the rate, whatever the invoice is in.
                'invoice.rate' => $foreign ? Currency::rate($document->rate) : '',
                'invoice.vat_aed' => $foreign ? $money($document->base_vat) : '',
                'invoice.total_aed' => $foreign ? $money($document->base_total) : '',
            ]),
            ...self::rows('invoice.lines', $document->lines->map(fn (TradeDocumentLine $line): array => [
                'name' => $line->description,
                'detail' => $detail($line),
                'quantity' => rtrim(rtrim((string) $line->quantity, '0'), '.'),
                'price' => $money($line->unit_price),
                'net' => $money($line->net),
                'vat_rate' => self::rateOf($line->vat_code),
                'vat' => $money($line->vat),
                'total' => $money($line->total()),
            ])->all()),
            ...self::rows('invoice.vat_rates', $byRate->map(fn ($lines, string $rate): array => [
                'name' => $rate,
                'vat' => $money($lines->sum('vat')),
                'net' => $money($lines->sum('net')),
            ])->values()->all()),
        ];
    }

    /** @param  string|null  $bank  the bank details of its design; none: the company's @return array<string, string> */
    public static function ofReceipt(MoneyEntry $entry, ?string $bank = null): array
    {
        $entry->loadMissing(['lines.document.lines', 'party', 'company', 'matter']);
        $company = $entry->company;
        $foreign = $entry->isForeign();
        $method = match ($entry->method) {
            MoneyMethod::CHEQUE => 'Cheque',
            MoneyMethod::TRANSFER => 'Bank transfer',
            MoneyMethod::CASH => 'Cash',
            MoneyMethod::CARD => 'Card',
        };
        $words = self::words((float) $entry->amount, $foreign ? '/100' : ' fils');

        return [
            ...self::company($company, [...$company->invoiceDetails(), ...array_filter(['invoice_payment_details' => $bank])], $entry->isPosted()),
            ...self::scalars([
                'customer.name' => $entry->party?->legal_name ?: $entry->party?->name,
                'customer.name_en' => $entry->party?->name_en,
                'customer.trn' => $entry->party?->trn,
                'customer.address' => $entry->party?->address,
                'receipt.mark' => match (true) {
                    $entry->isPosted() => '',
                    $entry->status === BookEntryStatus::CANCELLED => 'CANCELLED',
                    default => 'DRAFT',
                },
                'receipt.number' => $entry->displayNumber(),
                'receipt.date' => $entry->date->format('d/m/Y'),
                'receipt.date.long' => $entry->date->copy()->locale('en')->translatedFormat('F j, Y'),
                'receipt.method' => $method.(filled($entry->reference) ? ' No. '.$entry->reference : ''),
                'receipt.reference' => $entry->reference,
                'receipt.description' => $entry->description,
                'receipt.matter' => $entry->matter ? MatterSearch::label($entry->matter, short: true) : '',
                'receipt.currency' => $entry->currency,
                // What the two parts of an amount are headed.
                'receipt.unit' => $foreign ? $entry->currency : 'Dirhams',
                'receipt.unit.fils' => $foreign ? '' : 'Fils',
                'receipt.amount' => self::money($entry->amount),
                'receipt.amount.whole' => self::whole($entry->amount),
                'receipt.amount.fils' => self::fils($entry->amount),
                'receipt.amount.words' => $words === '' ? '' : ($foreign ? $entry->currency : 'Dirhams').': '.$words.'.',
                'receipt.rate' => $foreign ? Currency::rate($entry->rate) : '',
                'receipt.amount_aed' => $foreign ? self::money($entry->base_amount) : '',
                'receipt.amount_aed.whole' => $foreign ? self::whole($entry->base_amount) : '',
                'receipt.amount_aed.fils' => $foreign ? self::fils($entry->base_amount) : '',
            ]),
            ...self::rows('receipt.lines', $entry->lines->map(function (MoneyLine $line) use ($entry): array {
                $what = $line->description ?: $line->document?->description ?: $line->document?->lines->first()?->description;
                $invoice = $line->document ? 'Invoice '.$line->document->displayNumber() : '';

                return [
                    'name' => $what ?: ($invoice ?: $entry->description),
                    'detail' => $what && $invoice ? self::BREAK.$invoice : '',
                    'invoice' => $line->document?->displayNumber(),
                    'amount' => self::money($line->total()),
                    'whole' => self::whole($line->total()),
                    'fils' => self::fils($line->total()),
                ];
            })->all()),
        ];
    }

    /** Made up, to look at a design before there is an invoice. @return array<string, string> */
    public static function sample(LetterTemplateCategories $category, ?Company $company = null, ?string $bank = null): array
    {
        $company ??= new Company(['name' => 'Example Consultancy LLC', 'trn' => '100000000000003', 'invoice_address' => "Office 1, Example Tower\nDubai, UAE", 'invoice_phone' => 'T +971 4 000 0000', 'invoice_email' => 'accounts@example.com', 'invoice_payment_details' => "Example Bank\nIBAN AE00 0000 0000 0000 0000 000"]);
        $said = [...$company->invoiceDetails(), ...array_filter(['invoice_payment_details' => $bank])];
        $amounts = ['mark' => 'SAMPLE', 'number' => 'INV27-001', 'date' => '15/01/2027', 'date.long' => 'January 15, 2027', 'currency' => 'AED', 'reference' => '000123', 'description' => 'Sample description', 'matter' => '100/2027'];

        $of = $category === LetterTemplateCategories::RECEIPT ? 'receipt' : 'invoice';
        $values = array_fill_keys(array_keys(self::catalog($category)), '');

        foreach ($amounts as $key => $value) {
            $values[$of.'.'.$key] = $value;
        }

        $values = [...$values, 'customer.name' => 'Sample Customer LLC', 'customer.trn' => '100000000000099', 'customer.address' => "Business Bay\nDubai, UAE"];
        $more = $of === 'receipt'
            ? ['receipt.method' => 'Cheque No. 000123', 'receipt.unit' => 'Dirhams', 'receipt.unit.fils' => 'Fils', 'receipt.amount' => '10,500.00', 'receipt.amount.whole' => '10,500', 'receipt.amount.fils' => '00', 'receipt.amount.words' => 'Dirhams: '.(self::words(10500) ?: 'Ten thousand five hundred').'.']
            : ['invoice.net' => '10,000.00', 'invoice.vat' => '500.00', 'invoice.total' => '10,500.00', 'invoice.total.words' => self::words(10500), 'invoice.paid' => '0.00', 'invoice.open' => '10,500.00', 'invoice.original' => $category === LetterTemplateCategories::CREDIT_NOTE ? 'INV27-000' : '', 'invoice.original_date' => $category === LetterTemplateCategories::CREDIT_NOTE ? '02/01/2027' : ''];

        return [
            ...self::scalars(array_filter([...$values, ...$more], fn (string $key): bool => ! in_array($key, self::PICTURES, true), ARRAY_FILTER_USE_KEY)),
            ...self::company($company, $said, true),
            ...($of === 'receipt'
                ? self::rows('receipt.lines', [['name' => 'Expert fees', 'detail' => self::BREAK.'Invoice INV27-001', 'invoice' => 'INV27-001', 'amount' => '10,500.00', 'whole' => '10,500', 'fils' => '00']])
                : [
                    ...self::rows('invoice.lines', [['name' => 'Expert fees', 'detail' => self::BREAK.'2 × 5,000.00', 'quantity' => '2', 'price' => '5,000.00', 'net' => '10,000.00', 'vat_rate' => self::rateOf(VatCode::STANDARD), 'vat' => '500.00', 'total' => '10,500.00']]),
                    ...self::rows('invoice.vat_rates', [['name' => self::rateOf(VatCode::STANDARD), 'vat' => '500.00', 'net' => '10,000.00']]),
                ]),
        ];
    }

    /** What each is, for the editor's menu. @return array<string, string> */
    public static function catalog(LetterTemplateCategories $category): array
    {
        $company = [
            'company.logo' => __('Logo'), 'company.stamp' => __('Stamp, once posted'), 'company.name' => __('Name'), 'company.name_ar' => __('Name (Arabic)'), 'company.trn' => __('TRN'),
            'company.address' => __('Address'), 'company.address.line' => __('Address').' — '.__('on one line'), 'company.phone' => __('Telephone'), 'company.email' => __('Email'),
            'company.bank_details' => __('Bank details'), 'company.license_no' => __('Trade licence number'),
        ];
        $customer = ['customer.name' => __('Name'), 'customer.name_en' => __('Name (English)'), 'customer.trn' => __('TRN'), 'customer.address' => __('Address')];
        $catalog = [
            ...array_map(fn (string $label): string => __('Company').' — '.$label, $company),
            ...array_map(fn (string $label): string => __('Customer').' — '.$label, $customer),
        ];

        if ($category === LetterTemplateCategories::RECEIPT) {
            return [
                'receipt.number' => __('Number'), 'receipt.date' => __('Date'), 'receipt.date.long' => __('Date').' — '.__('in words'), 'receipt.mark' => __('DRAFT or CANCELLED, until it is posted'),
                'receipt.method' => __('Method and its number'), 'receipt.reference' => __('Cheque or transfer number'), 'receipt.description' => __('Description'), 'receipt.matter' => __('Matter'),
                'receipt.currency' => __('Currency'), 'receipt.unit' => __('Heading of the amounts').' — '.__('dirhams'), 'receipt.unit.fils' => __('Heading of the amounts').' — '.__('fils'), 'receipt.amount' => __('Amount'), 'receipt.amount.whole' => __('Amount').' — '.__('dirhams'), 'receipt.amount.fils' => __('Amount').' — '.__('fils'), 'receipt.amount.words' => __('Amount').' — '.__('in words'),
                'receipt.rate' => __('Exchange rate'), 'receipt.amount_aed' => __('Amount in dirhams'), 'receipt.amount_aed.whole' => __('Amount in dirhams').' — '.__('dirhams'), 'receipt.amount_aed.fils' => __('Amount in dirhams').' — '.__('fils'),
                ...$catalog,
            ];
        }

        return [
            'invoice.number' => __('Number'), 'invoice.date' => __('Date'), 'invoice.supply_date' => __('Date of supply'), 'invoice.due_date' => __('Due date'), 'invoice.mark' => __('DRAFT, until it is posted'),
            'invoice.original' => __('Invoice credited'), 'invoice.original_date' => __('Invoice credited').' — '.__('date'), 'invoice.reference' => __('Reference'), 'invoice.description' => __('Description'), 'invoice.matter' => __('Matter'),
            'invoice.currency' => __('Currency'), 'invoice.net' => __('Before VAT'), 'invoice.vat' => __('VAT amount'), 'invoice.total' => __('Total'), 'invoice.total.words' => __('Total').' — '.__('in words'),
            'invoice.credited' => __('Credited'), 'invoice.paid' => __('Paid'), 'invoice.open' => __('Balance due'),
            'invoice.rate' => __('Exchange rate'), 'invoice.vat_aed' => __('VAT in dirhams'), 'invoice.total_aed' => __('Total in dirhams'),
            ...$catalog,
        ];
    }

    /** What an editor of the design is told of its tables. */
    public static function help(LetterTemplateCategories $category): string
    {
        return $category === LetterTemplateCategories::RECEIPT
            ? __('A table row holding {{each receipt.lines}} … {{/each}} repeats for each line: {{item.name}}, {{item.detail}}, {{item.invoice}}, {{item.amount}}, {{item.whole}}, {{item.fils}}. A row holding {{each receipt.rate}} … {{/each}}, or any other placeholder in its place, shows only when that has a value.')
            : __('A table row holding {{each invoice.lines}} … {{/each}} repeats for each line: {{item.name}}, {{item.detail}}, {{item.quantity}}, {{item.price}}, {{item.net}}, {{item.vat_rate}}, {{item.vat}}, {{item.total}}; and {{each invoice.vat_rates}} for each VAT rate: {{item.name}}, {{item.vat}}, {{item.net}}. A row holding {{each invoice.due_date}} … {{/each}}, or any other placeholder in its place, shows only when that has a value.');
    }

    /** "Three thousand one hundred fifty and 25 fils" — of another currency, "and 25/100"; empty where the server cannot spell numbers. */
    public static function words(float $amount, string $cents = ' fils'): string
    {
        $fils = (int) round(abs($amount) * 100);
        $dirhams = rescue(fn () => (new NumberFormatter('en', NumberFormatter::SPELLOUT))->format(intdiv($fils, 100)), '', report: false);

        return blank($dirhams) ? '' : ucfirst((string) $dirhams).($fils % 100 ? ' and '.($fils % 100).$cents : '');
    }

    /** @param array<string, ?string> $said @return array<string, string> */
    private static function company(Company $company, array $said, bool $posted): array
    {
        $address = (string) ($said['invoice_address'] ?? '');

        return [
            ...self::scalars([
                'company.name' => $said['name'] ?? '',
                'company.name_en' => $said['name'] ?? '',
                'company.name_ar' => $said['name_ar'] ?? '',
                'company.trn' => $said['trn'] ?? '',
                'company.address' => $address,
                'company.address.line' => collect(preg_split('/\R/', $address))->map(fn (string $line): string => trim($line, " ,\t"))->filter()->implode(', '),
                'company.phone' => $said['invoice_phone'] ?? '',
                'company.email' => $said['invoice_email'] ?? '',
                'company.bank_details' => $said['invoice_payment_details'] ?? '',
                'company.license_no' => $company->trade_license_no,
            ]),
            'company.logo' => self::picture($company->invoiceLogoData(), 74, 22),
            'company.stamp' => $posted ? self::picture($company->invoiceStampData(), 40, 33) : '',
        ];
    }

    /** As large as it fits, in millimetres. */
    private static function picture(?string $data, float $width, float $height): string
    {
        if ($data === null) {
            return '';
        }

        $size = @getimagesizefromstring((string) base64_decode(substr($data, (int) strpos($data, ',') + 1)));

        if ($size !== false && $size[0] > 0 && $size[1] > 0) {
            $scale = min($width / $size[0], $height / $size[1]);
            [$width, $height] = [round($size[0] * $scale, 1), round($size[1] * $scale, 1)];

            return '<img src="'.$data.'" style="width: '.$width.'mm; height: '.$height.'mm;" />';
        }

        return '<img src="'.$data.'" style="height: '.$height.'mm;" />';
    }

    /** Each as text, and as a list of one or none. @param array<string, mixed> $values @return array<string, string> */
    private static function scalars(array $values): array
    {
        $all = [];

        foreach ($values as $key => $value) {
            $all[$key] = $all[PlaceholderRenderer::EACH.$key] = self::text($value);
        }

        return $all;
    }

    /** A list and what each of its items has. @param list<array<string, mixed>> $rows @return array<string, string> */
    private static function rows(string $list, array $rows): array
    {
        $values = [PlaceholderRenderer::EACH.$list => implode(PlaceholderRenderer::EACH_SEPARATOR, array_map(fn (array $row): string => self::text($row['name'] ?? '') ?: '—', $rows))];

        foreach (array_keys($rows[0] ?? []) as $field) {
            if ($field !== 'name') {
                $values[PlaceholderRenderer::EACH_FIELD.$list.'.'.$field] = implode(PlaceholderRenderer::EACH_SEPARATOR, array_map(fn (array $row): string => self::text($row[$field] ?? ''), $rows));
            }
        }

        return $values;
    }

    private static function text(mixed $value): string
    {
        // Typed braces are not placeholders.
        return str_replace(['{{', '}}'], ['{ {', '} }'], (string) preg_replace('/\R/u', self::BREAK, str_replace(PlaceholderRenderer::EACH_SEPARATOR, ' ', rtrim((string) $value, " \r\n\t"))));
    }

    private static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2);
    }

    private static function whole(mixed $amount): string
    {
        return ((float) $amount < 0 ? '-' : '').number_format(intdiv((int) round(abs((float) $amount) * 100), 100));
    }

    private static function fils(mixed $amount): string
    {
        return sprintf('%02d', (int) round(abs((float) $amount) * 100) % 100);
    }

    private static function rateOf(VatCode $code): string
    {
        return match ($code) {
            VatCode::STANDARD => 'VAT@'.number_format(Vat::rate(), 1).'%',
            VatCode::ZERO => 'VAT@0.0%',
            VatCode::EXEMPT => 'Exempt',
            default => 'Out of scope',
        };
    }
}
