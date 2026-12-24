<?php

namespace App\Http\Controllers;

use App\Models\TradeDocument;
use App\Services\Accounting\BookPrint;
use Illuminate\Http\Response;

/** A tax invoice or a credit note as it is given to the customer: a PDF in the office's design (BookPrint). */
class TaxInvoicePrintController extends Controller
{
    public function __invoke(TradeDocument $document): Response
    {
        abort_unless(config('modules.mms_accounting', true) && auth()->user()?->can('view', $document), 403);
        abort_unless($document->kind->isSale() && ! $document->is_opening, 404);

        return BookPrint::response($document);
    }
}
