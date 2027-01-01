<?php

namespace Tests\Feature;

use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Resources\JournalVouchers\Pages\ViewJournalVoucher;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ViewSupplierPayment;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewTaxInvoice;
use App\Filament\Support\StatusStamp;
use App\Models\JournalVoucher;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\MoneyEntries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Where a document stands, stamped across the top of its page. */
class AccountingStatusStampTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
    }

    public function test_an_invoice_is_stamped_with_what_was_paid_of_it(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, post: false);
        $seen = fn () => Livewire::test(ViewTaxInvoice::class, ['record' => $invoice->id]);

        $seen()->assertSeeHtml('data-stamp="Draft"')->callAction('post')->assertSeeHtml('data-stamp="Posted"')->assertDontSeeHtml('data-stamp="Draft"');
        $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 50]);
        $seen()->assertSeeHtml('data-stamp="Partially paid"')->assertSeeHtml('wk-stamp-warning');
        $this->moved(MoneyEntryKind::RECEIPT, ['trade_document_id' => $invoice->id, 'net' => 1000]);
        $seen()->assertSeeHtml('data-stamp="Paid"')->assertSeeHtml('wk-stamp-success');

        $bill = $this->document(TradeDocumentKind::BILL, 100);
        Livewire::test(ViewSupplierBill::class, ['record' => $bill->id])->assertSeeHtml('data-stamp="Posted"');
    }

    public function test_a_payment_is_stamped_at_each_step(): void
    {
        $payment = $this->moved(MoneyEntryKind::PAYMENT, ['ledger_account_id' => $this->key('bank_charges'), 'net' => 40], post: false);
        $money = app(MoneyEntries::class);

        $this->assertSame(['Draft', 'gray'], StatusStamp::of($payment));
        $this->assertSame(['Awaiting approval', 'warning'], StatusStamp::of($money->submit($payment)));
        $this->assertSame(['Approved', 'info'], StatusStamp::of($money->approve($payment, $this->manager)));
        $this->assertSame(['Posted', 'success'], StatusStamp::of($money->post($payment, $this->keeper)));
        $this->assertSame(['Cancelled', 'danger'], StatusStamp::of($money->cancel($payment, $this->manager, now(), 'Twice')));
        Livewire::test(ViewSupplierPayment::class, ['record' => $payment->id])->assertSeeHtml('data-stamp="Cancelled"');
    }

    public function test_a_voucher_taken_back_is_stamped_reversed(): void
    {
        $voucher = JournalVoucher::create(['company_id' => $this->company->id, 'date' => '2027-02-15', 'description' => 'Accrual']);
        $voucher->lines()->create(['ledger_account_id' => $this->key('bank_charges'), 'debit' => 10]);
        $voucher->lines()->create(['ledger_account_id' => $this->key('cash'), 'credit' => 10]);
        $vouchers = app(JournalVouchers::class);
        $vouchers->post($vouchers->approve($vouchers->submit($voucher), $this->manager), $this->keeper);
        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])->assertSeeHtml('data-stamp="Posted"');

        $reversal = $vouchers->reverse($voucher, $this->manager, now(), 'Wrong month');
        Livewire::test(ViewJournalVoucher::class, ['record' => $voucher->id])->assertSeeHtml('data-stamp="Reversed"');
        Livewire::test(ViewJournalVoucher::class, ['record' => $reversal->id])->assertSeeHtml('data-stamp="Posted"');
    }
}
