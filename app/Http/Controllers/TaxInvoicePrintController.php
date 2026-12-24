<?php

namespace App\Http\Controllers;

use App\Models\TradeDocument;
use Illuminate\Contracts\View\View;

/** A tax invoice or a credit note as it is given to the customer. */
class TaxInvoicePrintController extends Controller
{
    public function __invoke(TradeDocument $document): View
    {
        abort_unless(config('modules.mms_accounting', true) && auth()->user()?->can('view', $document), 403);
        abort_unless($document->kind->isSale() && ! $document->is_opening, 404);

        $party = $document->party;
        $total = (float) $document->total;
        $credited = round((float) $document->creditNotes()->posted()->sum('total'), 2);
        $open = $document->isPosted() ? $document->openAmount() : $total;

        return view('filament.accounting.tax-invoice-print', [
            'document' => $document->load(['lines', 'credits']),
            // As issued; a draft, as things are now.
            'company' => ($document->snapshot['company'] ?? []) + $document->company->invoiceDetails(),
            'customer' => $document->snapshot['party'] ?? ['name' => $party->legal_name ?: $party->name, 'name_en' => $party->name_en, 'trn' => $party->trn, 'address' => $party->address],
            'logo' => $document->company->invoiceLogoData(),
            'stamp' => $document->isPosted() ? $document->company->invoiceStampData() : null,
            'credited' => $credited,
            'paid' => round($total - $credited - $open, 2),
            'open' => $open,
        ]);
    }
}
