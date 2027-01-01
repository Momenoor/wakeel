<?php

namespace Tests\Feature;

use App\Enums\BookEntryStatus;
use App\Enums\JournalVoucherStatus;
use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Clusters\Accounting\Approvals;
use App\Filament\Mms\Pages\Accounting\EntriesToApprove;
use App\Filament\Mms\Pages\Accounting\EntriesToPost;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Models\JournalVoucher;
use App\Models\MoneyEntry;
use App\Services\Accounting\JournalVouchers;
use App\Services\Accounting\MoneyEntries;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Accounting → Approve & post: everything waiting for an approval in one list, everything to be posted in another. */
class AccountingPendingEntriesTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
    }

    private function voucher(float $amount = 100, bool $sent = true, string $description = 'Accrual'): JournalVoucher
    {
        $voucher = JournalVoucher::create(['company_id' => $this->company->id, 'date' => '2027-02-15', 'description' => $description]);
        $voucher->lines()->create(['ledger_account_id' => $this->key('bank_charges'), 'debit' => $amount]);
        $voucher->lines()->create(['ledger_account_id' => $this->key('cash'), 'credit' => $amount]);

        return $sent ? app(JournalVouchers::class)->submit($voucher) : $voucher;
    }

    private function payment(bool $sent = true): MoneyEntry
    {
        $payment = $this->moved(MoneyEntryKind::PAYMENT, ['ledger_account_id' => $this->key('bank_charges'), 'net' => 40], post: false);

        return $sent ? app(MoneyEntries::class)->submit($payment) : $payment;
    }

    public function test_what_waits_for_approval_is_in_one_list_and_approved_together(): void
    {
        [$payment, $voucher, $draft] = [$this->payment(), $this->voucher(), $this->voucher(sent: false)];
        $this->get(EntriesToApprove::getUrl())->assertForbidden();

        $this->actingAs($this->manager);
        $this->get(EntriesToApprove::getUrl())->assertOk();
        $this->assertSame(['2', '2'], [EntriesToApprove::getNavigationBadge(), Approvals::getNavigationBadge()]);

        $page = Livewire::test(EntriesToApprove::class)
            ->assertCanSeeTableRecords(['money-'.$payment->id, 'voucher-'.$voucher->id])
            ->assertCanNotSeeTableRecords(['voucher-'.$draft->id])
            ->assertSee('100.00')->assertSee('40.00')->assertSee('Supplier One')
            ->filterTable('type', ['payment'])->assertCountTableRecords(1)->resetTableFilters()
            ->searchTable('Accrual')->assertCountTableRecords(1)->searchTable('Supplier One')->assertCountTableRecords(1)->searchTable();
        $page->selectTableRecords(['money-'.$payment->id, 'voucher-'.$voucher->id])
            ->callAction(TestAction::make('approve_selected')->table()->bulk())->assertNotified(__('Approved.'));

        $this->assertSame(BookEntryStatus::APPROVED, $payment->refresh()->status);
        $this->assertSame([JournalVoucherStatus::APPROVED, $this->manager->id], [$voucher->refresh()->status, $voucher->approved_by]);
        $this->assertNull(EntriesToApprove::getNavigationBadge());
    }

    public function test_one_refused_does_not_hold_up_the_rest(): void
    {
        $theirs = $this->payment();
        $this->actingAs($both = $this->userWith('Approve:MoneyEntry', 'Approve:JournalVoucher', 'Create:JournalVoucher'));
        $own = $this->voucher();
        $this->assertSame($both->id, $own->created_by);

        Livewire::test(EntriesToApprove::class)
            ->selectTableRecords(['voucher-'.$own->id, 'money-'.$theirs->id])
            ->callAction(TestAction::make('approve_selected')->table()->bulk())
            ->assertNotified(__('Could not continue').' (1)');
        $this->assertSame([JournalVoucherStatus::AWAITING_APPROVAL, BookEntryStatus::APPROVED], [$own->refresh()->status, $theirs->refresh()->status]);

        Livewire::test(EntriesToApprove::class)
            ->selectTableRecords(['voucher-'.$own->id])
            ->callAction(TestAction::make('return_selected')->table()->bulk());
        $this->assertTrue($own->refresh()->isDraft());
    }

    public function test_everything_to_post_is_posted_in_the_order_of_the_books(): void
    {
        $later = $this->document(TradeDocumentKind::INVOICE, 1000, more: ['date' => '2027-02-20'], post: false);
        $earlier = $this->document(TradeDocumentKind::INVOICE, 500, more: ['date' => '2027-02-05'], post: false);
        $bill = $this->document(TradeDocumentKind::BILL, 200, post: false);
        // Dated before the invoice it settles is, as a cheque given ahead.
        $receipt = $this->moved(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('fee_income'), 'net' => 70], post: false);
        [$payment, $waiting, $voucher] = [$this->payment(), $this->payment(), $this->voucher()];
        app(MoneyEntries::class)->approve($payment, $this->manager);
        app(JournalVouchers::class)->approve($voucher, $this->manager);
        $empty = $this->document(TradeDocumentKind::INVOICE, 0, more: ['date' => '2027-02-01'], post: false);

        $all = ['document-'.$later->id, 'document-'.$earlier->id, 'document-'.$bill->id, 'document-'.$empty->id, 'money-'.$receipt->id, 'money-'.$payment->id, 'voucher-'.$voucher->id];
        Livewire::test(EntriesToPost::class)
            ->assertCanSeeTableRecords($all)->assertCanNotSeeTableRecords(['money-'.$waiting->id])->assertCountTableRecords(7)
            ->selectTableRecords($all)
            ->callAction(TestAction::make('post_selected')->table()->bulk())
            ->assertNotified(__('Could not continue').' (1)')
            ->assertCountTableRecords(1);

        // The numbers follow the dates, not the order they were chosen in.
        $this->assertSame([1, 2], [$earlier->refresh()->sequence, $later->refresh()->sequence]);
        $this->assertTrue($bill->refresh()->isPosted() && $receipt->refresh()->isPosted() && $payment->refresh()->isPosted() && $voucher->refresh()->isPosted());
        $this->assertTrue($empty->refresh()->isDraft());
    }

    public function test_a_row_is_opened_posted_or_sent_back_by_itself(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, post: false);
        $payment = app(MoneyEntries::class)->approve($this->payment(), $this->manager);

        $page = Livewire::test(EntriesToPost::class)
            ->assertActionHidden(TestAction::make('return_to_draft')->table('document-'.$invoice->id))
            ->callAction(TestAction::make('return_to_draft')->table('money-'.$payment->id))
            ->callAction(TestAction::make('post')->table('document-'.$invoice->id))->assertNotified(__('Posted.'));
        $this->assertTrue($payment->refresh()->isDraft());
        $this->assertTrue($invoice->refresh()->isPosted());
        $page->assertCountTableRecords(0);

        $next = $this->document(TradeDocumentKind::INVOICE, 10, post: false);
        $this->get(EntriesToPost::getUrl())->assertOk()->assertSee(TaxInvoiceResource::getUrl('view', ['record' => $next]));
    }

    public function test_a_reader_sees_only_the_kinds_they_may_post(): void
    {
        $invoice = $this->document(TradeDocumentKind::INVOICE, 1000, post: false);
        $receipt = $this->moved(MoneyEntryKind::RECEIPT, ['ledger_account_id' => $this->key('fee_income'), 'net' => 70], post: false);

        $this->actingAs($this->userWith('Post:MoneyEntry'));
        Livewire::test(EntriesToPost::class)->assertCanSeeTableRecords(['money-'.$receipt->id])->assertCanNotSeeTableRecords(['document-'.$invoice->id]);

        config(['modules.mms_accounting' => false]);
        $this->assertFalse(EntriesToPost::canAccess());
    }
}
