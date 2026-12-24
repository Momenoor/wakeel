<?php

namespace App\Http\Controllers;

use App\Enums\MoneyEntryKind;
use App\Models\MoneyEntry;
use App\Services\Accounting\BookPrint;
use Illuminate\Http\Response;

/** A receipt voucher as it is given to who paid: a PDF in the office's design (BookPrint). */
class ReceiptPrintController extends Controller
{
    public function __invoke(MoneyEntry $entry): Response
    {
        abort_unless(config('modules.mms_accounting', true) && auth()->user()?->can('view', $entry), 403);
        abort_unless($entry->kind === MoneyEntryKind::RECEIPT, 404);

        return BookPrint::response($entry);
    }
}
