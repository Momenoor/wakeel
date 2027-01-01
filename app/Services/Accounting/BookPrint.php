<?php

namespace App\Services\Accounting;

use App\Enums\LetterTemplateCategories;
use App\Enums\TradeDocumentKind;
use App\Models\Company;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\MoneyEntry;
use App\Models\TradeDocument;
use App\Services\MMS\Letters\LetterComposer;
use App\Services\MMS\Letters\LetterPdf;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;

/**
 * An invoice, a credit note or a receipt as it is given out: in the office's design of it (Settings → Templates →
 * Letter Templates), the company's own first; as it came with the system when there is none.
 */
class BookPrint
{
    public static function categoryOf(TradeDocument|MoneyEntry $record): LetterTemplateCategories
    {
        return match (true) {
            $record instanceof MoneyEntry => LetterTemplateCategories::RECEIPT,
            $record->kind === TradeDocumentKind::CREDIT_NOTE => LetterTemplateCategories::CREDIT_NOTE,
            default => LetterTemplateCategories::TAX_INVOICE,
        };
    }

    public static function template(LetterTemplateCategories $category, ?int $companyId): LetterTemplate
    {
        return self::usual($category, $companyId) ?? new LetterTemplate(self::starter($category));
    }

    /** The one printed when none is chosen: the one marked so, the company's own before every company's; else the company's first, or the first there is. */
    public static function usual(LetterTemplateCategories $category, ?int $companyId): ?LetterTemplate
    {
        return self::designs($category, $companyId)->first();
    }

    /** Those to choose from, and the one chosen already, in use or not: id => name. @return array<int, string> */
    public static function options(LetterTemplateCategories $category, ?int $companyId, mixed $chosen = null): array
    {
        $options = self::designs($category, $companyId)->pluck('name', 'id')->all();

        return filled($chosen) && ! isset($options[$chosen]) ? $options + LetterTemplate::query()->whereKey($chosen)->where('category', $category->value)->pluck('name', 'id')->all() : $options;
    }

    /** @return Builder<LetterTemplate> */
    private static function designs(LetterTemplateCategories $category, ?int $companyId): Builder
    {
        return LetterTemplate::query()
            ->where('is_active', true)
            ->where('category', $category->value)
            ->where(fn (Builder $query) => $query->whereNull('company_id')->orWhere('company_id', $companyId))
            ->orderByDesc('is_default')
            ->orderByRaw('CASE WHEN company_id IS NULL THEN 1 ELSE 0 END')
            ->oldest('id');
    }

    /** The design a document is printed in: the one chosen on it, or the usual one. */
    public static function templateOf(TradeDocument|MoneyEntry $record): LetterTemplate
    {
        return ($record instanceof TradeDocument ? $record->template : null) ?? self::template(self::categoryOf($record), (int) $record->company_id);
    }

    /** The design it starts from. @return array<string, mixed> for LetterTemplate */
    public static function starter(LetterTemplateCategories $category): array
    {
        [$name, $subject] = match ($category) {
            LetterTemplateCategories::RECEIPT => ['Receipt', '{{receipt.number}} — {{customer.name}}'],
            LetterTemplateCategories::CREDIT_NOTE => ['Tax credit note', '{{invoice.number}} — {{customer.name}}'],
            default => ['Tax invoice', '{{invoice.number}} — {{customer.name}}'],
        };

        return [
            'name' => $name,
            'subject' => $subject,
            'body' => trim((string) preg_replace('/>\s*\n\s*</', '><', (string) file_get_contents(resource_path('letters/'.$category->value.'.html')))),
            'locale' => 'en',
            'category' => $category,
            'is_active' => true,
            'placeholders' => [],
            'inputs' => [],
        ];
    }

    /** @param  LetterTemplate|null  $template  to see it in another design than its own */
    public static function composer(TradeDocument|MoneyEntry $record, ?LetterTemplate $template = null): LetterComposer
    {
        $design = $template ?? self::templateOf($record);
        // An issued invoice keeps the bank details it was issued with.
        $bank = $template === null && $record instanceof TradeDocument && $record->isPosted() ? null : $design->bankDetailsFor($record->company);

        return self::compose(
            $design,
            $record instanceof MoneyEntry ? BookPlaceholders::ofReceipt($record, $bank) : BookPlaceholders::ofInvoice($record, $bank),
            $record->displayNumber(),
            $record->date,
        );
    }

    /** A design with made-up figures, on the first company that has books. */
    public static function sample(LetterTemplate $template): LetterComposer
    {
        $company = $template->company ?? Company::query()->whereNotNull('books_start_on')->oldest('id')->first();

        return self::compose($template, BookPlaceholders::sample($template->category, $company, $template->bank_details), 'INV27-001', now());
    }

    public static function response(TradeDocument|MoneyEntry $record): Response
    {
        return response(self::pdf(self::composer($record)), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^\w.-]+/', '-', $record->displayNumber()).'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public static function pdf(LetterComposer $composer): string
    {
        $files = [];

        // The pictures from files: written into the page, one of a few megabytes is more than the PDF engine reads.
        foreach (BookPlaceholders::PICTURES as $key) {
            $composer->extra[$key] = (string) preg_replace_callback('/src="data:image\/([a-z]+)[^,"]*,([^"]*)"/', function (array $found) use (&$files): string {
                $files[] = $file = storage_path('app/mpdf-tmp/'.uniqid('book-', true).'.'.$found[1]);

                if (! is_dir(dirname($file))) {
                    mkdir(dirname($file), 0755, true);
                }
                file_put_contents($file, base64_decode($found[2]));

                return 'src="'.e($file).'"';
            }, $composer->extra[$key] ?? '');
        }

        try {
            return (new LetterPdf($composer))->render();
        } finally {
            array_map(fn (string $file): bool => ! is_file($file) || unlink($file), $files);
        }
    }

    /** @param array<string, string> $values */
    private static function compose(LetterTemplate $template, array $values, string $number, CarbonInterface $date): LetterComposer
    {
        // Without a letterhead of its own, on plain paper: the design has the company's logo and address already.
        return new LetterComposer($template, null, reference: $number, date: $date, letterhead: $template->letterhead ?? Letterhead::plain(), extra: $values);
    }
}
