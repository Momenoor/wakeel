<?php

namespace Tests\Feature;

use App\Enums\MoneyEntryKind;
use App\Enums\MoneyMethod;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Mms\Clusters\Accounting\Approvals;
use App\Filament\Mms\Clusters\Accounting\Banking;
use App\Filament\Mms\Clusters\Accounting\FinancialReports;
use App\Filament\Mms\Clusters\Accounting\Ledger;
use App\Filament\Mms\Clusters\Accounting\Purchases;
use App\Filament\Mms\Clusters\Accounting\Sales;
use App\Filament\Mms\Pages\Accounting\Customers;
use App\Filament\Mms\Pages\Accounting\Receivables;
use App\Filament\Mms\Resources\BankStatements\Pages\ListBankStatements;
use App\Filament\Mms\Resources\JournalVouchers\Pages\CreateJournalVoucher;
use App\Filament\Mms\Resources\MoneyEntries\Pages\CreateReceipt;
use App\Filament\Mms\Resources\MoneyEntries\Pages\CreateSupplierPayment;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListSupplierPayments;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Mms\Resources\MoneyEntries\SupplierPaymentResource;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListTaxInvoices;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Filament\Mms\Resources\TradeItems\SalesItemResource;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\MoneyEntry;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\User;
use App\Services\Accounting\Books;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\TradeDocuments;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The accounting menu: six items, their screens tabs within; and the buttons that lead from one screen to the next step. */
class AccountingMenuTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Party $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-03-15 10:00:00');
        Filament::setCurrentPanel('mms');
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::findOrCreate(Utils::getSuperAdminName(), 'web'));
        $this->actingAs($this->admin);

        $this->client = Party::create(['name' => 'Client One']);
        $this->company = Company::create(['name' => 'Office One', 'trn' => '100000000000003', 'invoice_prefix' => 'OO']);
        app(Books::class)->start($this->company, Carbon::parse('2027-01-01'));
        $this->company->refresh();
    }

    private function invoice(bool $post = true): TradeDocument
    {
        $invoice = TradeDocument::create(['company_id' => $this->company->id, 'kind' => TradeDocumentKind::INVOICE, 'party_id' => $this->client->id, 'date' => '2027-02-01']);
        $invoice->lines()->create(['ledger_account_id' => LedgerAccount::system('fee_income')->id, 'description' => 'Work', 'unit_price' => 1000, 'vat_code' => VatCode::STANDARD, 'vat' => 50]);
        app(TradeDocuments::class)->total($invoice);

        return $post ? app(TradeDocuments::class)->post($invoice, $this->admin) : $invoice;
    }

    /** @return list<string> the Accounting items of the side menu */
    private function menu(): array
    {
        return collect(Filament::getPanel('mms')->getClusters())
            ->merge(Filament::getPanel('mms')->getPages())->merge(Filament::getPanel('mms')->getResources())->unique()
            ->filter(fn (string $screen): bool => blank($screen::getCluster()) && $screen::getNavigationGroup() === __('Accounting') && $screen::shouldRegisterNavigation() && $screen::canAccess())
            ->sortBy(fn (string $screen): int => $screen::getNavigationSort())->values()->all();
    }

    public function test_the_menu_has_six_items_and_every_screen_is_in_one_of_them(): void
    {
        $this->assertSame([Approvals::class, Sales::class, Purchases::class, Banking::class, Ledger::class, FinancialReports::class], $this->menu());

        $tabs = fn (string $cluster): array => collect(app($cluster)->getCachedSubNavigation())->flatMap(fn ($group) => $group->getItems())->map(fn (NavigationItem $item) => $item->getLabel())->values()->all();
        $this->assertSame([TaxInvoiceResource::getNavigationLabel(), ReceiptResource::getNavigationLabel(), __('Customers'), __('Matter fees and collections'), __('What customers owe'), SalesItemResource::getNavigationLabel()], $tabs(Sales::class));
        $this->assertSame([2, 6, 5, 2, 6, 4], array_map(fn (string $cluster): int => count($tabs($cluster)), $this->menu()));

        // Each address is the one it had.
        $this->assertStringEndsWith('/mms/tax-invoices', TaxInvoiceResource::getUrl());
        $this->get(Sales::getUrl())->assertRedirect(TaxInvoiceResource::getUrl());
        $this->get('/mms/tax-invoices')->assertOk()->assertSee(__('What customers owe'));
        $this->get('/mms/vat-return')->assertOk();
    }

    public function test_a_user_sees_only_the_items_with_a_screen_of_theirs(): void
    {
        $reader = User::factory()->create();
        $reader->givePermissionTo(Permission::findOrCreate('View:TrialBalance', 'web'));
        $this->actingAs($reader);
        $this->assertSame([FinancialReports::class], $this->menu());

        config(['modules.mms_accounting' => false]);
        $this->assertSame([], $this->menu());
    }

    public function test_payments_waiting_for_approval_show_on_purchases(): void
    {
        $this->assertNull(Purchases::getNavigationBadge());

        $payment = MoneyEntry::create(['company_id' => $this->company->id, 'kind' => MoneyEntryKind::PAYMENT, 'ledger_account_id' => LedgerAccount::system('cash')->id, 'method' => MoneyMethod::CASH, 'date' => '2027-02-10']);
        $payment->lines()->create(['ledger_account_id' => LedgerAccount::system('bank_charges')->id, 'net' => 20]);
        app(MoneyEntries::class)->total($payment);
        app(MoneyEntries::class)->submit($payment);
        $this->assertSame('1', Purchases::getNavigationBadge());

        Livewire::test(ListSupplierPayments::class)
            ->assertActionHasUrl(TestAction::make('approve')->table($payment), SupplierPaymentResource::getUrl('view', ['record' => $payment, 'action' => 'approve']))
            ->assertActionHidden(TestAction::make('post')->table($payment));
    }

    public function test_a_row_leads_to_the_next_step_of_its_invoice(): void
    {
        [$draft, $issued] = [$this->invoice(false), $this->invoice()];

        Livewire::test(ListTaxInvoices::class)
            ->assertActionVisible(TestAction::make('issue')->table($draft))
            ->assertActionHidden(TestAction::make('settle')->table($draft))
            ->assertActionHidden(TestAction::make('issue')->table($issued))
            ->assertActionHasUrl(TestAction::make('settle')->table($issued), TaxInvoiceResource::getUrl('view', ['record' => $issued, 'action' => 'settle']))
            ->assertActionVisible(TestAction::make('credit')->table($issued))
            ->assertActionHasUrl('new_receipt', ReceiptResource::getUrl('create'))
            ->assertActionExists('e_invoice_check');

        // The step's window opens with the page.
        $page = Livewire::withQueryParams(['action' => 'settle'])->test(ViewTaxInvoice::class, ['record' => $issued->id]);
        $this->assertSame('settle', $page->instance()->defaultAction);
    }

    public function test_a_customers_row_opens_the_forms_with_them_chosen(): void
    {
        $this->invoice();
        $receipt = ReceiptResource::getUrl('create', ['party' => $this->client->id]);

        Livewire::test(Customers::class)
            ->assertActionHasUrl(TestAction::make('new_document')->table($this->client), TaxInvoiceResource::getUrl('create', ['party' => $this->client->id]))
            ->assertActionHasUrl(TestAction::make('new_money')->table($this->client), $receipt);
        Livewire::test(Receivables::class)->assertActionHasUrl(TestAction::make('new_money')->table($this->client), $receipt);

        Livewire::withQueryParams(['party' => $this->client->id])->test(CreateTaxInvoice::class)->assertSet('data.party_id', $this->client->id);
        Livewire::withQueryParams(['party' => $this->client->id])->test(CreateReceipt::class)->assertSet('data.party_id', $this->client->id);
        Livewire::withQueryParams([])->test(CreateReceipt::class)->assertSet('data.party_id', null);

        $this->actingAs(tap(User::factory()->create(), fn (User $user) => $user->givePermissionTo(Permission::findOrCreate('View:Customers', 'web'))));
        Livewire::test(Customers::class)->assertActionHidden(TestAction::make('new_document')->table($this->client));
    }

    public function test_money_is_moved_between_accounts_from_the_bank_too(): void
    {
        $bank = LedgerAccount::query()->where('code', 1120)->sole();

        Livewire::test(ListBankStatements::class)
            ->callAction('transfer', ['company_id' => $this->company->id, 'from_id' => LedgerAccount::system('cash')->id, 'to_id' => $bank->id, 'date' => '2027-02-02', 'sent' => 300])
            ->assertHasNoFormErrors()
            ->assertRedirect();
        $this->assertDatabaseHas('journal_lines', ['ledger_account_id' => $bank->id, 'debit' => 300]);
    }

    public function test_the_lines_of_every_form_share_the_width_evenly(): void
    {
        LedgerAccount::query()->where('code', 1120)->sole()->update(['currency' => 'USD']);

        // Every column of an amount has a width, no column of a text has: none is squeezed by what is in another.
        foreach ([CreateReceipt::class => 3, CreateSupplierPayment::class => 3, CreateTaxInvoice::class => 3, CreateSupplierBill::class => 3, CreateJournalVoucher::class => 4] as $page => $texts) {
            $lines = Livewire::test($page)->assertSeeHtml('wk-line-columns')->instance()->getSchema('form')->getComponent(fn (mixed $component): bool => $component instanceof Repeater && $component->getName() === 'lines');
            $this->assertCount($texts, array_filter($lines->getTableColumns(), fn (TableColumn $column): bool => $column->getWidth() === null), $page);
        }
    }

    public function test_the_tables_of_a_document_keep_the_widths_of_their_columns(): void
    {
        $page = Livewire::test(ViewTaxInvoice::class, ['record' => $this->invoice()->id])->assertSeeHtml('wk-line-columns');

        $rows = $page->instance()->getSchema('infolist')->getComponent(fn (mixed $component): bool => $component instanceof RepeatableEntry && $component->getName() === 'rows');
        $this->assertSame([null, null, '80px', '125px', '150px', '125px', '125px'], array_map(fn (RepeatableEntry\TableColumn $column): ?string => $column->getWidth(), $rows->getTableColumns()));
    }
}
