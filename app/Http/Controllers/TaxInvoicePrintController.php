<?php

namespace App\Http\Controllers;

use App\Models\TradeDocument;
use Illuminate\Contracts\View\View;

/** A tax invoice or a credit note, in English and Arabic, as it is given to the customer. */
class TaxInvoicePrintController extends Controller
{
    public function __invoke(TradeDocument $document): View
    {
        abort_unless(config('modules.mms_accounting', true) && auth()->user()?->can('view', $document), 403);
        abort_unless($document->kind->isSale() && ! $document->is_opening, 404);

        $party = $document->party;

        return view('filament.accounting.tax-invoice-print', [
            'document' => $document->load(['lines', 'credits']),
            // As issued; a draft, as things are now.
            'company' => $document->snapshot['company'] ?? $document->company->only(['name', 'name_ar', 'trn', 'invoice_address', 'invoice_payment_details']),
            'customer' => $document->snapshot['party'] ?? ['name' => $party->legal_name ?: $party->name, 'name_en' => $party->name_en, 'trn' => $party->trn, 'address' => $party->address],
        ]);
    }
}
