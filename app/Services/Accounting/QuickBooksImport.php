<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\JournalVoucherKind;
use App\Enums\LedgerAccountType;
use App\Enums\TradeDocumentKind;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\MoneyLine;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\TradeDocumentLine;
use App\Models\User;
use App\Support\Currency;
use App\Support\Dates;
use App\Support\PartyNames;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Throwable;

/**
 * What QuickBooks exports to Excel, brought into the books: its account list as the chart — Wakeel's own accounts
 * taking the numbers and names of theirs — its customers and suppliers as parties, and its trial balance as the
 * opening balances, what each customer owes and each supplier is owed with it.
 */
class QuickBooksImport
{
    /** Its account types: [the ledger's type, whether it holds money]; one not here is not posted to. */
    private const TYPES = [
        'Bank' => [LedgerAccountType::ASSET, true],
        'Accounts Receivable' => [LedgerAccountType::ASSET, false],
        'Other Current Asset' => [LedgerAccountType::ASSET, false],
        'Fixed Asset' => [LedgerAccountType::ASSET, false],
        'Other Asset' => [LedgerAccountType::ASSET, false],
        'Accounts Payable' => [LedgerAccountType::LIABILITY, false],
        'Credit Card' => [LedgerAccountType::LIABILITY, true],
        'Other Current Liability' => [LedgerAccountType::LIABILITY, false],
        'Long Term Liability' => [LedgerAccountType::LIABILITY, false],
        'Equity' => [LedgerAccountType::EQUITY, false],
        'Income' => [LedgerAccountType::INCOME, false],
        'Other Income' => [LedgerAccountType::INCOME, false],
        'Cost of Goods Sold' => [LedgerAccountType::EXPENSE, false],
        'Expense' => [LedgerAccountType::EXPENSE, false],
        'Other Expense' => [LedgerAccountType::EXPENSE, false],
    ];

    /** The accounts Wakeel posts to by itself, and what theirs are usually called. */
    private const USUALLY = [
        'cash' => '/^(petty )?cash( box| on hand)?$/i',
        'cheques_in_hand' => '/undeposited funds/i',
        'receivables' => '/^accounts receivable$/i',
        'payables' => '/^accounts payable$/i',
        'vat_payable' => '/sales tax|vat payable|vat control/i',
        'net_salary_payable' => '/salar(y|ies) payable/i',
        'commissions_payable' => '/commissions? payable/i',
        'eosg_provision' => '/end of service provision/i',
        LedgerAccount::PARTNER_CURRENT => '/(share ?holders?|partners?).*current account/i',
        LedgerAccount::RETAINED_EARNINGS => '/retained earnings/i',
        'fee_income' => '/court services income/i',
        'discounts' => '/discounts? (on sales|allowed)/i',
        'salaries' => '/^salaries$/i',
        'car_allowance' => '/^car rent$/i',
        'staff_incentive' => '/^incentives?$/i',
        'air_tickets' => '/tickets/i',
        'eosg_expense' => '/end (of )?services? exp/i',
        'salary_transfer_fees' => '/salary transfer/i',
        'marketing_commissions' => '/^commission expense$/i',
        'bad_debts' => '/^bad debts/i',
        'bank_charges' => '/^bank (service )?charges/i',
        'depreciation' => '/^depreciation expense/i',
    ];

    /**
     * The account list ("Account Listing").
     *
     * @return Collection<string, array{code: string, name: string, parent: string|null, type: string, group: bool}> by code
     */
    public function accounts(string $path): Collection
    {
        $accounts = collect();
        $codes = [];

        foreach ($this->rows($path, ['Account', 'Type']) as $row) {
            if (! isset(self::TYPES[$row['Type']])) {
                continue;
            }

            $full = explode(':', $row['Account']);
            $own = array_pop($full);
            $parent = $full === [] ? null : ($codes[implode(':', $full)] ?? null);
            [$code, $name] = self::named($own);

            // One without a number: the next under the account it is under.
            for ($next = 1; $code === null || $accounts->has($code); $next++) {
                $code = ($parent ?? '9').'-'.sprintf('%02d', $next);
            }

            $codes[$row['Account']] = $code;
            $accounts[$code] = ['code' => $code, 'name' => $name, 'parent' => $parent, 'type' => $row['Type'], 'group' => false];

            if ($parent !== null) {
                $accounts[$parent] = [...$accounts[$parent], 'group' => true];
            }
        }

        return $accounts;
    }

    /**
     * Which of them each of Wakeel's own accounts is, by their usual names.
     *
     * @param  Collection<string, array<string, mixed>>  $accounts
     * @return array<string, string> system key => code
     */
    public function suggest(Collection $accounts): array
    {
        $open = $accounts->reject(fn (array $account): bool => $account['group']);

        return array_filter(array_map(
            fn (string $usual): ?string => $open->first(fn (array $account): bool => preg_match($usual, trim($account['name'], ' .')) === 1)['code'] ?? null,
            self::USUALLY,
        ));
    }

    /** @return array<string, string> the accounts that can be matched: system key => its name */
    public static function matchable(): array
    {
        return LedgerAccount::query()->whereIn('system_key', array_keys(self::USUALLY))->orderBy('code')->get()
            ->mapWithKeys(fn (LedgerAccount $account): array => [(string) $account->system_key => $account->displayName()])->all();
    }

    /** Whether the chart can still be replaced: nothing is posted, nor written on any draft. */
    public function chartIsFree(): bool
    {
        return ! JournalLine::query()->exists() && ! TradeDocumentLine::query()->exists() && ! MoneyLine::query()->exists();
    }

    /**
     * Their accounts as the chart, with their numbers. Wakeel's own accounts matched to one of theirs become it; the
     * others stay, moved to a free number when theirs is taken; the starting accounts nobody changed go.
     *
     * @param  Collection<string, array{code: string, name: string, parent: string|null, type: string, group: bool}>  $accounts
     * @param  array<string, string|null>  $matches  system key => code
     * @return int how many accounts were brought in
     */
    public function importChart(Collection $accounts, array $matches): int
    {
        $matches = array_filter($matches);

        if ($accounts->isEmpty()) {
            throw new RuntimeException(__('No accounts were found in this file.'));
        }
        if (count($matches) !== count(array_unique($matches))) {
            throw new RuntimeException(__('Two of Wakeel\'s accounts are matched to the same account.'));
        }

        return DB::transaction(function () use ($accounts, $matches): int {
            if (! $this->chartIsFree()) {
                throw new RuntimeException(__('The chart is in use already: accounts are added to it by hand.'));
            }

            $table = fn () => DB::table('ledger_accounts');
            $system = $table()->whereNotNull('system_key')->pluck('id', 'system_key');

            foreach ($matches as $key => $code) {
                $theirs = $accounts->get($code);
                $mine = $table()->where('system_key', $key)->first();

                if ($theirs === null || $mine === null || $theirs['group'] || ! self::sameKind(self::TYPES[$theirs['type']][0], LedgerAccountType::from($mine->type))) {
                    throw new RuntimeException(__(':account cannot be matched to :code: it is of another type, or a group.', ['account' => $mine->name ?? $key, 'code' => $code]));
                }
            }

            // The five headings, by what is under them.
            $tops = $table()->whereNull('parent_id')->where('is_group', true)->orderBy('code')->get()->unique('type')->pluck('id', 'type');

            foreach (LedgerAccountType::cases() as $number => $type) {
                $tops[$type->value] ??= $table()->insertGetId(['code' => 'T'.$number, 'name' => $type->name, 'type' => $type->value, 'is_group' => true, 'created_at' => now(), 'updated_at' => now()]);
                $table()->whereNotNull('system_key')->where('type', $type->value)->update(['parent_id' => $tops[$type->value]]);
            }

            $this->dropStartingAccounts($tops->values()->all());

            // Out of the way first: a number is one account's only.
            $table()->update(['code' => DB::raw(DB::getDriverName() === 'sqlite' ? "'~' || code" : "CONCAT('~', code)")]);
            $ids = [];

            foreach ($accounts as $code => $account) {
                [$type, $money] = self::TYPES[$account['type']];
                $key = array_search((string) $code, array_map(strval(...), $matches), true);
                $row = [
                    'code' => (string) $code,
                    'name' => mb_substr($account['name'], 0, 255),
                    'type' => $type->value,
                    'parent_id' => $account['parent'] === null ? $tops[$type->value] : $ids[$account['parent']],
                    'is_group' => $account['group'],
                    'holds_money' => $money && ! $account['group'],
                    'updated_at' => now(),
                ];

                if ($key !== false) {
                    $table()->where('id', $system[$key])->update($row);
                    $ids[$code] = $system[$key];
                } else {
                    $ids[$code] = $table()->insertGetId([...$row, 'created_at' => now()]);
                }
            }

            foreach ($table()->where('code', 'like', '~%')->orderBy('code')->get(['id', 'code', 'type', 'parent_id']) as $left) {
                $top = array_search($left->id, $tops->all(), true);
                $wanted = $top === false ? ltrim($left->code, '~') : (string) (1 + (int) array_search(LedgerAccountType::from($top), LedgerAccountType::cases(), true));

                while ($table()->where('code', $wanted)->exists()) {
                    $wanted = is_numeric($wanted) ? (string) ((int) $wanted + 1) : $wanted.'-1';
                }
                $table()->where('id', $left->id)->update(['code' => $wanted]);
            }

            return $accounts->count();
        });
    }

    /**
     * Whether their chart was brought in before: Wakeel's own accounts have their numbers and names.
     *
     * @param  Collection<string, array{code: string, name: string, parent: string|null, type: string, group: bool}>  $accounts
     */
    public function chartIsTheirs(Collection $accounts): bool
    {
        $matches = $this->suggest($accounts);

        return $matches !== [] && LedgerAccount::query()->whereIn('system_key', array_keys($matches))->get()
            ->every(fn (LedgerAccount $account): bool => $account->code === (string) $matches[$account->system_key] && $account->name === $accounts[$matches[$account->system_key]]['name']);
    }

    /**
     * The accounts opened there since, added to the chart brought in before. Those here already are left as they are.
     *
     * @param  Collection<string, array{code: string, name: string, parent: string|null, type: string, group: bool}>  $accounts
     * @return int how many were added
     */
    public function addAccounts(Collection $accounts): int
    {
        return DB::transaction(function () use ($accounts): int {
            $here = LedgerAccount::query()->get()->keyBy('code');
            $added = 0;

            foreach ($accounts as $code => $account) {
                if ($here->has($code)) {
                    continue;
                }

                [$type, $money] = self::TYPES[$account['type']];
                $parent = $account['parent'] === null ? null : $here->get($account['parent']);

                // One with entries, or that Wakeel posts to, takes none under it: the new one stands beside it.
                if ($parent !== null && ! $parent->is_group) {
                    if ($parent->system_key !== null || JournalLine::query()->where('ledger_account_id', $parent->getKey())->exists()) {
                        $parent = $parent->parent;
                    } else {
                        $parent->update(['is_group' => true, 'holds_money' => false]);
                    }
                }

                $parent ??= $here->first(fn (LedgerAccount $top): bool => $top->parent_id === null && $top->is_group && $top->type === $type);
                $here[$code] = LedgerAccount::create([
                    'code' => (string) $code,
                    'name' => mb_substr($account['name'], 0, 255),
                    'type' => $type,
                    'parent_id' => $parent?->getKey(),
                    'is_group' => $account['group'],
                    'holds_money' => $money && ! $account['group'],
                ]);
                $added++;
            }

            return $added;
        });
    }

    /** A discount is less income in one chart and an expense in the other: of the year's result either way. */
    private static function sameKind(LedgerAccountType $theirs, LedgerAccountType $mine): bool
    {
        $result = [LedgerAccountType::INCOME, LedgerAccountType::EXPENSE];

        return $theirs === $mine || (in_array($theirs, $result, true) && in_array($mine, $result, true));
    }

    /** The starting accounts left as they were, that nothing refers to: theirs take their place. @param list<int> $keep */
    private function dropStartingAccounts(array $keep): void
    {
        $starting = StartingChart::names();

        do {
            $gone = DB::table('ledger_accounts')
                ->whereNull('system_key')
                ->whereNotIn('id', $keep)
                ->whereNotIn('id', DB::table('trade_items')->whereNotNull('ledger_account_id')->select('ledger_account_id'))
                ->whereNotIn('id', DB::table('ledger_accounts')->whereNotNull('parent_id')->select('parent_id')->distinct()->pluck('parent_id'))
                ->get(['id', 'code', 'name'])
                ->filter(fn (object $account): bool => ($starting[$account->code] ?? null) === $account->name)
                ->pluck('id');
            DB::table('ledger_accounts')->whereIn('id', $gone)->delete();
        } while ($gone->isNotEmpty());
    }

    /**
     * The customer or the supplier list: the Contact List, or the Customer/Supplier List with all its columns, which has
     * the tax number, the email and each balance's currency too. Any other column is passed over.
     *
     * @return Collection<int, array{name: string, address: string|null, phone: string|null, phones: list<string>, email: string|null, fax: string|null, trn: string|null, wrong_trn: string|null, currency: string|null, dirhams: float|null, balance: float}>
     */
    public function contacts(string $path, bool $customers): Collection
    {
        [$who, $where] = $customers ? ['Customer', 'Bill to'] : ['Supplier', 'Bill from'];

        return $this->rows($path, [$who, 'Balance Total'])
            ->map(function (array $row) use ($who, $where): array {
                $cell = fn (string $column): string => $row[$column] ?? '';
                // In one column, or a line in each of five; its own name again is no address.
                $lines = collect([$cell($where), ...array_map(fn (int $line): string => $cell($where.' '.$line), range(1, 5))])
                    ->map(fn (string $line): string => trim($line, ' ,'))
                    ->reject(fn (string $line): bool => $line === '' || in_array(PartyNames::key($line), [PartyNames::key($row[$who]), PartyNames::key($cell('Company'))], true));
                $phones = array_values(array_unique(array_filter([$cell('Main Phone'), $cell('Alt. Phone')])));
                $trn = preg_replace('/\D/', '', $cell('VAT Registration Number'));
                $currency = strtoupper($cell('Currency'));

                return [
                    'name' => PartyNames::tidy($row[$who]),
                    'address' => $lines->implode(', ') ?: null,
                    'phone' => $phones[0] ?? null,
                    'phones' => $phones,
                    'email' => filter_var($cell('Main Email'), FILTER_VALIDATE_EMAIL) ?: null,
                    'fax' => $cell('Fax') ?: null,
                    'trn' => strlen($trn) === 15 ? $trn : null,
                    'wrong_trn' => $trn !== '' && strlen($trn) !== 15 ? $cell('VAT Registration Number') : null,
                    'currency' => $currency !== '' && $currency !== Currency::CODE ? $currency : null,
                    'dirhams' => is_numeric($cell('Balance Total (AED)')) ? round(abs((float) $cell('Balance Total (AED)')), 2) : null,
                    'balance' => round((float) $row['Balance Total'], 2),
                ];
            })
            ->filter(fn (array $contact): bool => $contact['name'] !== '')
            ->values();
    }

    /**
     * The contacts as parties: one of the same name is used, given what it lacks of its tax number, address, phone, email
     * and fax; the others added. Nothing a party has is changed.
     *
     * @param  Collection<int, array<string, mixed>>  $contacts  as contacts() reads them
     * @return array{ids: array<string, int>, added: int, notes: list<string>} by name; what is to be looked at, in words
     */
    public function importContacts(Collection $contacts, bool $customers): array
    {
        $role = $customers ? 'customer' : 'supplier';

        return DB::transaction(function () use ($contacts, $role): array {
            $here = fn () => Party::query()->whereNull('parent_id')->orderByDesc('id');
            // By its name, or its name in English: matters have most of them in Arabic.
            $known = $here()->whereNotNull('name_en')->pluck('id', 'name_en')->mapWithKeys(fn (int $id, string $name): array => [PartyNames::key($name) => $id])
                ->forget('')->replace($here()->whereNotNull('name_key')->pluck('id', 'name_key'));
            $ids = [];
            $added = 0;
            $wrong = $contacts->filter(fn (array $contact): bool => ($contact['wrong_trn'] ?? null) !== null)->map(fn (array $contact): string => $contact['name'].' ('.$contact['wrong_trn'].')');

            foreach ($contacts as $contact) {
                $details = array_filter([
                    'trn' => $contact['trn'] ?? null,
                    'address' => $contact['address'] ?? null,
                    'phone' => $contact['phones'] ?? array_filter([$contact['phone'] ?? null]),
                    'email' => array_filter([$contact['email'] ?? null]),
                    'fax' => $contact['fax'] ?? null,
                ]);
                $key = PartyNames::key($contact['name']);
                $id = $known[$key] ?? null;

                if ($id === null) {
                    $party = new Party(['name' => $contact['name'], 'phone' => [], ...$details]);
                    $party->setRawAttributes([...$party->getAttributes(), 'role' => json_encode([['role' => $role]])]);
                    // Quietly: no name is sent out to be translated for a list brought in whole.
                    $party->saveQuietly();
                    $known[$key] = $id = $party->getKey();
                    $added++;
                } else {
                    $this->addRole((int) $id, $role);

                    if ($details !== [] && $party = Party::query()->find($id)) {
                        $party->fill(array_filter($details, fn (string $field): bool => blank(is_array($party->{$field}) ? array_filter($party->{$field}) : $party->{$field}), ARRAY_FILTER_USE_KEY))->saveQuietly();
                    }
                }

                $ids[$contact['name']] = (int) $id;
            }

            return ['ids' => $ids, 'added' => $added, 'notes' => $wrong->isEmpty() ? [] : [__('A tax registration number is 15 digits: left out for :names.', ['names' => $wrong->implode(', ')])]];
        });
    }

    /**
     * The balances in another currency, each in dirhams: those the lists say are, and those given. Where the dirhams are
     * not given: its part of what the trial balance has on that currency's account ("Accounts Receivable - USD"), else
     * what its list says.
     *
     * @param  array<string, mixed>  $trial
     * @param  Collection<string, array{currency: string, dirhams: string}>  $given  by name
     * @param  Collection<int, array<string, mixed>>  ...$lists  customers, suppliers
     * @return array<string, array{currency: string, dirhams: float}> by name
     */
    public function inOthers(array $trial, Collection $given, Collection ...$lists): array
    {
        $others = [];

        foreach (['Accounts Receivable', 'Accounts Payable'] as $side => $control) {
            $with = ($lists[$side] ?? collect())->where('balance', '!=', 0)
                ->map(fn (array $contact): array => [...$contact, 'other' => $given[$contact['name']] ?? (($contact['currency'] ?? null) === null ? null : ['currency' => $contact['currency'], 'dirhams' => ''])])
                ->filter(fn (array $contact): bool => $contact['other'] !== null);

            foreach ($with->groupBy('other.currency') as $currency => $contacts) {
                $account = $trial['rows']->first(fn (array $row): bool => preg_match('/^'.$control.'\b.*\b'.$currency.'\b/i', $row['name']) === 1);
                $sum = round($contacts->sum('balance'), 2);
                $rate = $account === null || $sum === 0.0 ? null : abs($account['amount'] / $sum);
                $left = abs($account['amount'] ?? 0) * ($sum < 0 ? -1 : 1);

                // The largest last: it takes the fils left by rounding.
                foreach ($contacts->sortBy(fn (array $contact): float => abs($contact['balance']))->values() as $number => $contact) {
                    $dirhams = $contact['other']['dirhams'];
                    $listed = $contact['dirhams'] ?? null;

                    if ($dirhams === '' && $rate === null && ! $listed) {
                        throw new RuntimeException(__(':file: give the dirhams of :name.', ['file' => QuickBooksFolder::OTHERS, 'name' => $contact['name']]));
                    }

                    $value = match (true) {
                        $dirhams !== '' => abs((float) $dirhams),
                        $rate === null => (float) $listed,
                        $number === $contacts->count() - 1 => round(abs($left), 2),
                        default => round(abs($contact['balance']) * $rate, 2),
                    };
                    $left -= $value * ($contact['balance'] < 0 ? -1 : 1);
                    $others[$contact['name']] = ['currency' => $currency, 'dirhams' => $value];
                }
            }
        }

        return $others;
    }

    private function addRole(int $partyId, string $role): void
    {
        $kept = json_decode((string) DB::table('parties')->where('id', $partyId)->value('role'), true);
        $roles = is_array($kept) && array_is_list($kept) ? $kept : [];

        // Of a shape not known here: left as it is.
        if (($kept !== null && $roles !== $kept) || in_array($role, array_column($roles, 'role'), true)) {
            return;
        }

        DB::table('parties')->where('id', $partyId)->update(['role' => json_encode([...$roles, ['role' => $role]], JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * The trial balance, and whose it is.
     *
     * @return array{company: string, date: Carbon|null, rows: Collection<int, array{code: string|null, name: string, amount: float}>} a debit above zero
     */
    public function trialBalance(string $path): array
    {
        $date = null;
        $rows = collect();
        $columns = null;
        $company = '';

        foreach ($this->sheet($path, fn (array $cells): bool => in_array('Debit', $cells, true) && in_array('Credit', $cells, true) && ! in_array('Type', $cells, true)) as $cells) {
            foreach ($cells as $cell) {
                $company = $company ?: trim($cell);

                if ($date === null && preg_match('/^As of (.+)$/i', $cell, $found)) {
                    try {
                        $date = Carbon::parse($found[1])->startOfDay();
                    } catch (Throwable) {
                        // Another wording: said by the caller, who needs it.
                    }
                }
            }

            if ($columns === null) {
                $columns = in_array('Debit', $cells, true) ? [array_search('Debit', $cells, true), array_search('Credit', $cells, true)] : null;

                continue;
            }

            $label = trim(collect($cells)->only(range(0, $columns[0] - 1))->first(fn (string $cell): bool => trim($cell) !== '') ?? '');

            if ($label === '' || $label === 'TOTAL') {
                continue;
            }

            $full = explode(':', $label);
            [$code, $name] = self::named(end($full));
            $amount = round((float) ($cells[$columns[0]] ?? 0) - (float) ($cells[$columns[1]] ?? 0), 2);

            if ($amount !== 0.0) {
                $rows[] = ['code' => $code, 'name' => $name, 'amount' => $amount];
            }
        }

        return ['company' => $company, 'date' => $date, 'rows' => $rows];
    }

    /**
     * The trial balance as a company's opening balances, a draft to be checked and approved as any; what each customer
     * owes and each supplier is owed, as the documents their receipts and payments will settle. Brought in again, it
     * takes the place of the draft before it.
     *
     * @param  array{date: Carbon|null, rows: Collection<int, array{code: string|null, name: string, amount: float}>}  $trial
     * @param  Collection<int, array{name: string, balance: float}>  $customers
     * @param  Collection<int, array{name: string, balance: float}>  $suppliers
     * @param  array<string, array{currency: string, dirhams: float}>  $inOthers  by name: whose balance is in another currency, and what it is in dirhams
     * @return array{voucher: JournalVoucher, notes: list<string>} what is to be looked at, in words
     */
    public function importOpening(Company $company, array $trial, Collection $customers, Collection $suppliers, User $by, array $inOthers = []): array
    {
        return DB::transaction(function () use ($company, $trial, $customers, $suppliers, $by, $inOthers): array {
            $books = app(Books::class);
            $company = $books->lock((int) $company->getKey());
            $date = $books->openingDate($company);

            if ($trial['rows']->isEmpty()) {
                throw new RuntimeException(__('No accounts were found in this file.'));
            }
            if ($trial['date'] === null || ! $trial['date']->isSameDay($date)) {
                throw new RuntimeException(__('The trial balance is to be as of :date, the day before the books start.', ['date' => Dates::date($date)]));
            }
            if (JournalVoucher::fils($trial['rows']->sum('amount')) !== 0) {
                throw new RuntimeException(__('Debits and credits are not equal.'));
            }
            if ($books->hasOpening($company)) {
                throw new RuntimeException(__('The opening balances of this company are already posted. Reverse them first.'));
            }

            $this->dropOpening($company);

            $lines = [];
            $notes = [];
            $control = [];

            foreach ($trial['rows'] as $row) {
                $account = $this->accountFor($row);
                // QuickBooks keeps one more for each other currency: what is owed is on one account here, in dirhams.
                $key = match (true) {
                    preg_match('/^accounts receivable\b/i', $row['name']) === 1 => 'receivables',
                    preg_match('/^accounts payable\b/i', $row['name']) === 1 => 'payables',
                    default => $account->system_key,
                };

                if (in_array($key, ['receivables', 'payables'], true)) {
                    $control[$key] = ($control[$key] ?? 0) + $row['amount'];

                    continue;
                }

                $lines[] = [
                    'ledger_account_id' => $account->getKey(),
                    'party_id' => $account->system_key === LedgerAccount::PARTNER_CURRENT ? $company->partner_id : null,
                    'amount' => $row['amount'],
                ];

                if ($account->needs_party && end($lines)['party_id'] === null) {
                    $notes[] = __('Choose the party of the line on :account.', ['account' => $account->label()]);
                }
                if ($account->currency !== null) {
                    $notes[] = __('Enter what :account had in :currency on its line.', ['account' => $account->label(), 'currency' => $account->currency]);
                }
            }

            foreach ([['receivables', $customers, 1, true], ['payables', $suppliers, -1, false]] as [$key, $contacts, $sign, $sale]) {
                $account = LedgerAccount::system($key);
                $with = $contacts->filter(fn (array $contact): bool => JournalVoucher::fils($contact['balance']) !== 0)->values();
                ['ids' => $ids, 'notes' => $wrong] = $this->importContacts($contacts, $sale);
                array_push($notes, ...$wrong);
                $left = $control[$key] ?? 0.0;

                foreach ($with as $number => $contact) {
                    $owed = $contact['balance'] > 0;
                    $other = $inOthers[$contact['name']] ?? null;
                    $dirhams = $other === null ? $contact['balance'] : abs($other['dirhams']) * ($owed ? 1 : -1);
                    $lines[] = [
                        // Paid ahead by a customer: owed to them.
                        'ledger_account_id' => $owed || ! $sale ? $account->getKey() : LedgerAccount::system('customer_advances')->getKey(),
                        'party_id' => $ids[$contact['name']],
                        'amount' => $dirhams * $sign,
                        ...($other === null ? [] : ['currency' => $other['currency'], 'currency_amount' => $contact['balance'] * $sign]),
                    ];
                    $left -= $dirhams * $sign;

                    if ($owed) {
                        $this->openingDocument($company, $sale, $ids[$contact['name']], $contact['balance'], $date, $number + 1, $by, $other['currency'] ?? Currency::CODE, $dirhams);
                    }
                }

                if (JournalVoucher::fils($left) !== 0) {
                    $lines[] = ['ledger_account_id' => $account->getKey(), 'party_id' => null, 'amount' => $left, 'description' => __('Difference between the list and the trial balance')];
                    $notes[] = __(':amount on :account is on nobody\'s balance. QuickBooks lists a balance in another currency in that currency: name whose it is, with its amount in dirhams, when you bring the files in again.', ['amount' => number_format($left, 2), 'account' => $account->label()]);
                }
            }

            $voucher = new JournalVoucher(['company_id' => $company->getKey(), 'kind' => JournalVoucherKind::OPENING, 'date' => $date->toDateString(), 'reference' => 'QuickBooks', 'description' => __('Opening balances from QuickBooks')]);
            $voucher->created_by = $by->getKey();
            $voucher->save();

            foreach ($lines as $position => $line) {
                $voucher->lines()->create([
                    ...collect($line)->except('amount')->all(),
                    'debit' => max(0, round($line['amount'], 2)),
                    'credit' => max(0, -round($line['amount'], 2)),
                    'position' => $position,
                ]);
            }

            return ['voucher' => $voucher, 'notes' => $notes];
        });
    }

    /** The opening draft brought in before, and the documents that came with it. */
    private function dropOpening(Company $company): void
    {
        $documents = TradeDocument::query()->where('company_id', $company->getKey())->where('is_opening', true)->pluck('id');

        if (MoneyLine::query()->whereIn('trade_document_id', $documents)->exists() || TradeDocument::query()->whereIn('credits_id', $documents)->exists()) {
            throw new RuntimeException(__('Something was already received, paid or credited on the opening balances: they can no longer be brought in again.'));
        }

        // Past the guard of a posted document: no voucher of their own is in the books.
        TradeDocument::query()->whereKey($documents)->toBase()->delete();
        JournalVoucher::query()->where('company_id', $company->getKey())->where('kind', JournalVoucherKind::OPENING->value)->get()
            ->filter(fn (JournalVoucher $voucher): bool => $voucher->isDraft())
            ->each(fn (JournalVoucher $voucher) => $voucher->delete());

        if (JournalVoucher::query()->where('company_id', $company->getKey())->where('kind', JournalVoucherKind::OPENING->value)->whereIn('status', ['awaiting_approval', 'approved'])->exists()) {
            throw new RuntimeException(__('The opening balances are waiting for approval. Return them to draft first.'));
        }
    }

    private function openingDocument(Company $company, bool $sale, int $partyId, float $amount, Carbon $date, int $number, User $by, string $currency, float $dirhams): void
    {
        (new TradeDocument)->forceFill([
            'company_id' => $company->getKey(),
            'kind' => $sale ? TradeDocumentKind::INVOICE : TradeDocumentKind::BILL,
            'status' => BookEntryStatus::POSTED,
            'is_opening' => true,
            'party_id' => $partyId,
            'number' => sprintf('OB-%03d', $number),
            'date' => $date->toDateString(),
            'description' => __('Balance before the books started'),
            'net' => $amount,
            'total' => $amount,
            'currency' => $currency,
            'rate' => round($dirhams / $amount, 8),
            'base_net' => $dirhams,
            'base_total' => $dirhams,
            'created_by' => $by->getKey(),
            'posted_by' => $by->getKey(),
            'posted_at' => now(),
        ])->save();
    }

    /**
     * The account of a trial balance's row; a group with entries of its own, one under it for them.
     *
     * @param  array{code: string|null, name: string, amount: float}  $row
     */
    private function accountFor(array $row): LedgerAccount
    {
        $account = $row['code'] !== null
            ? LedgerAccount::query()->where('code', $row['code'])->first()
            : LedgerAccount::query()->where('name', $row['name'])->first();

        if ($account === null) {
            throw new RuntimeException(__('The account :account is not in the chart. Bring in the account list first, or add it.', ['account' => trim($row['code'].' '.$row['name'])]));
        }

        return $account->is_group
            ? LedgerAccount::query()->firstOrCreate(['code' => $account->code.'-00'], ['name' => $account->name.' ('.__('general', [], 'en').')', 'type' => $account->type, 'parent_id' => $account->getKey()])
            : $account;
    }

    /** "1300 · Petty Cash" → its number and its name, whatever stands between them. @return array{string|null, string} */
    private static function named(string $label): array
    {
        return preg_match('/^\s*(\d[\w.-]*)\s+[^\w\s]+\s+(.+)$/u', $label, $found) === 1
            ? [$found[1], trim($found[2])]
            : [null, trim($label)];
    }

    /**
     * The rows under a heading, by its columns; those with nothing in the first of the needed are left out.
     *
     * @param  list<string>  $needed
     * @return Collection<int, array<string, string>>
     */
    public function rows(string $path, array $needed): Collection
    {
        $header = null;
        $rows = collect();
        $isHeader = fn (array $cells): bool => array_diff($needed, $cells) === [];

        foreach ($this->sheet($path, $isHeader) as $cells) {
            if ($header === null) {
                $header = $isHeader($cells) ? array_filter($cells, fn (string $cell): bool => $cell !== '') : null;

                continue;
            }

            $row = array_map(fn (int $column): string => trim($cells[$column] ?? ''), array_flip($header));

            if ($row[$needed[0]] !== '') {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * The cells of the sheet the heading is on, as text.
     *
     * @param  callable(list<string>): bool  $isHeader
     * @return list<list<string>>
     */
    private function sheet(string $path, callable $isHeader): array
    {
        $reader = new Reader;

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                $found = false;

                foreach ($sheet->getRowIterator() as $row) {
                    /** @var Row $row */
                    $cells = array_map(function (Cell $cell): string {
                        $value = $cell->getValue();

                        return match (true) {
                            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
                            is_scalar($value) => trim((string) $value),
                            default => '',
                        };
                    }, $row->getCells());
                    $found = $found || $isHeader($cells);
                    $rows[] = $cells;
                }

                if ($found) {
                    return $rows;
                }
            }
        } catch (Throwable $unreadable) {
            throw new RuntimeException(__('This file could not be read as an Excel workbook.'), previous: $unreadable);
        } finally {
            $reader->close();
        }

        throw new RuntimeException(__('This is not the report expected here: its columns were not found.'));
    }
}
