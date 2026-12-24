<?php

namespace App\Http\Controllers;

use App\Filament\Mms\Resources\JournalVouchers\Schemas\JournalVoucherInfolist;
use App\Models\JournalVoucher;
use Illuminate\Contracts\View\View;

/** A journal voucher as a sheet to sign and file. */
class JournalVoucherPrintController extends Controller
{
    public function __invoke(JournalVoucher $voucher): View
    {
        abort_unless(config('modules.mms_accounting', true) && auth()->user()?->can('view', $voucher), 403);

        return view('filament.accounting.journal-voucher-print', [
            'voucher' => $voucher,
            'rows' => JournalVoucherInfolist::rows($voucher),
        ]);
    }
}
