<?php

namespace Tests\Support;

use App\Enums\MoneyEntryKind;
use App\Enums\MoneyMethod;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\MoneyEntry;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\User;
use App\Services\Accounting\Books;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\TradeDocuments;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use RuntimeException;
use Spatie\Permission\Models\Permission;

/** A company with its books open from 2027, someone who keeps them and someone who approves; names and figures made up. */
trait KeepsBooks
{
    use PrintsBooks;

    protected Company $company;

    protected Party $client;

    protected Party $supplier;

    protected User $keeper;

    protected User $manager;

    protected function openBooks(string $today = '2027-03-15'): void
    {
        Carbon::setTestNow($today.' 10:00:00');
        Filament::setCurrentPanel('mms');

        $this->client = Party::create(['name' => 'Client One']);
        $this->supplier = Party::create(['name' => 'Supplier One']);
        $this->company = Company::create(['name' => 'Office One', 'trn' => '100000000000003', 'invoice_prefix' => 'OO', 'partner_id' => Party::create(['name' => 'Partner One'])->id]);
        app(Books::class)->start($this->company, Carbon::parse('2027-01-01'));
        $this->company->refresh();

        $this->keeper = $this->userWith(...array_merge(...array_map(fn (string $of): array => array_map(fn (string $verb): string => $verb.':'.$of, ['ViewAny', 'View', 'Create', 'Update', 'Delete', 'Post']), ['JournalVoucher', 'TradeDocument', 'TradeItem', 'MoneyEntry', 'LedgerAccount', 'ExchangeRate', 'BankStatement', 'FixedAsset'])));
        $this->manager = $this->userWith('ViewAny:JournalVoucher', 'View:JournalVoucher', 'Approve:JournalVoucher', 'Reverse:JournalVoucher', 'Approve:MoneyEntry', 'Cancel:MoneyEntry', 'ViewAny:BankStatement', 'View:BankStatement');
        $this->actingAs($this->keeper);
    }

    protected function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));

        return $user;
    }

    protected function key(string $system): int
    {
        return (int) LedgerAccount::system($system)->getKey();
    }

    /** A bank account of the office. */
    protected function bank(string $code, ?string $currency = null): LedgerAccount
    {
        return LedgerAccount::create(['code' => $code, 'name' => 'Bank '.$code, 'type' => 'asset', 'parent_id' => LedgerAccount::system('cash')->parent_id, 'holds_money' => true, 'currency' => $currency]);
    }

    /** An account's balance in the books, a debit above zero: in dirhams, or in its currency. */
    protected function balance(string|int $account, ?int $partyId = null, bool $inCurrency = false): float
    {
        return round((float) JournalLine::query()->where('ledger_account_id', is_int($account) ? $account : $this->key($account))
            ->when($partyId, fn ($query) => $query->where('party_id', $partyId))->get()
            ->sum(fn (JournalLine $line): float => $inCurrency ? (float) $line->currency_amount : (float) $line->debit - (float) $line->credit), 2);
    }

    protected function document(TradeDocumentKind $kind, float $net, VatCode $code = VatCode::STANDARD, array $more = [], bool $post = true, array $line = []): TradeDocument
    {
        $sale = $kind->isSale();
        $document = TradeDocument::create(['company_id' => $this->company->id, 'kind' => $kind, 'party_id' => ($sale ? $this->client : $this->supplier)->id, 'date' => '2027-02-10', 'number' => $sale ? null : 'S-'.TradeDocument::query()->count(), ...$more]);
        $document->lines()->create(['ledger_account_id' => $this->key($sale ? 'fee_income' : 'bank_charges'), 'description' => 'Work', 'unit_price' => $net, 'vat_code' => $code, 'vat' => $code->vatOn($net), ...$line]);
        app(TradeDocuments::class)->total($document);

        return $post ? app(TradeDocuments::class)->post($document, $this->keeper) : $document;
    }

    /** Money received, or paid once the manager approved it: posted. */
    protected function moved(MoneyEntryKind $kind, array $line, array $more = [], bool $post = true): MoneyEntry
    {
        $entry = MoneyEntry::create(['company_id' => $this->company->id, 'kind' => $kind, 'party_id' => ($kind === MoneyEntryKind::RECEIPT ? $this->client : $this->supplier)->id, 'ledger_account_id' => $this->key('cash'), 'method' => MoneyMethod::TRANSFER, 'date' => '2027-02-20', ...$more]);
        $entry->lines()->create($line);
        app(MoneyEntries::class)->total($entry);

        return $post ? $this->postMoney($entry) : $entry;
    }

    protected function postMoney(MoneyEntry $entry): MoneyEntry
    {
        if ($entry->kind === MoneyEntryKind::PAYMENT) {
            app(MoneyEntries::class)->submit($entry);
            app(MoneyEntries::class)->approve($entry->refresh(), $this->manager);
        }

        return app(MoneyEntries::class)->post($entry->refresh(), $this->keeper);
    }

    protected function assertRefused(callable $step, string $why = ''): void
    {
        try {
            $step();
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString($why, $refusal->getMessage());

            return;
        }
        $this->fail('Not refused.');
    }
}
