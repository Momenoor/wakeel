<?php

namespace App\Filament\Support;

use App\Enums\LetterTemplateCategories;
use App\Models\TradeDocument;
use App\Services\Accounting\BookPrint;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

/** What an invoice, or a credit note, is printed in: a design with its bank details (Settings → Templates). */
final class InvoiceTemplateField
{
    /** @param  (Closure(): TradeDocument)|null  $of  the document; none: the one on the form */
    public static function make(?Closure $of = null): Select
    {
        $document = fn (?TradeDocument $record): ?TradeDocument => $of ? $of() : $record;
        $category = fn (?TradeDocument $record): LetterTemplateCategories => ($record = $document($record)) ? BookPrint::categoryOf($record) : LetterTemplateCategories::TAX_INVOICE;
        $company = fn (Get $get, ?TradeDocument $record): ?int => (int) ($document($record)?->company_id ?? $get('company_id')) ?: null;

        return Select::make('letter_template_id')
            ->label(__('Template'))
            ->options(fn (Get $get, ?TradeDocument $record): array => BookPrint::options($category($record), $company($get, $record), $document($record)?->letter_template_id))
            ->placeholder(fn (Get $get, ?TradeDocument $record): string => __('The usual one: :name', ['name' => BookPrint::template($category($record), $company($get, $record))->name]))
            ->helperText(__('Its design and its bank details.'))
            ->searchable();
    }
}
