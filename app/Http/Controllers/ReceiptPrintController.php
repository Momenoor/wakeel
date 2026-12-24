<?php

namespace App\Http\Controllers;

use App\Enums\MoneyEntryKind;
use App\Models\MoneyEntry;
use Illuminate\Contracts\View\View;
use NumberFormatter;

/** A receipt voucher as it is given to who paid. */
class ReceiptPrintController extends Controller
{
    public function __invoke(MoneyEntry $entry): View
    {
        abort_unless(config('modules.mms_accounting', true) && auth()->user()?->can('view', $entry), 403);
        abort_unless($entry->kind === MoneyEntryKind::RECEIPT, 404);

        return view('filament.accounting.receipt-print', [
            'entry' => $entry->load(['lines.document.lines', 'party', 'company']),
            'logo' => $entry->company->invoiceLogoData(),
            'stamp' => $entry->isPosted() ? $entry->company->invoiceStampData() : null,
            'words' => self::words((float) $entry->amount, $entry->isForeign() ? '/100' : ' fils'),
        ]);
    }

    /** "Three thousand one hundred fifty and 25 fils" — of another currency, "and 25/100"; empty where the server cannot spell numbers. */
    public static function words(float $amount, string $cents = ' fils'): string
    {
        $fils = (int) round(abs($amount) * 100);
        $dirhams = rescue(fn () => (new NumberFormatter('en', NumberFormatter::SPELLOUT))->format(intdiv($fils, 100)), '', report: false);

        return blank($dirhams) ? '' : ucfirst((string) $dirhams).($fils % 100 ? ' and '.($fils % 100).$cents : '');
    }
}
