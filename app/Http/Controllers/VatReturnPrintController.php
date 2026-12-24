<?php

namespace App\Http\Controllers;

use App\Filament\Mms\Pages\Accounting\VatReturns as VatReturnsPage;
use App\Models\Company;
use App\Services\Accounting\VatReturns;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;

/** A period's VAT return as a sheet to file: its boxes, then every entry in them. */
class VatReturnPrintController extends Controller
{
    public function __invoke(Company $company, string $until, VatReturns $returns): View
    {
        abort_unless(VatReturnsPage::canAccess(), 403);
        // Only a period the page offers.
        abort_unless(isset(Company::withBooks()[$company->getKey()]) && isset($returns->periods($company)[$until]), 404);

        [$from, $until] = $returns->periodOf($company, Carbon::parse($until));

        return view('filament.accounting.vat-return-print', [
            'company' => $company,
            'from' => $from,
            'until' => $until,
            'standing' => $returns->standing($company, $until),
            'rows' => $returns->rows($company, $until),
            'entries' => $returns->entries($company, $until)->with(['party', 'voucher'])->orderBy('date')->orderBy('id')->get(),
        ]);
    }
}
