<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\Books;
use App\Services\Accounting\QuickBooksFolder;
use App\Services\Accounting\QuickBooksImport;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The opening balances from QuickBooks' Trial Balance and both contact lists (see AccountingBooksSeeder): a draft
 * voucher, to be checked, approved and posted under Accounting → Journal vouchers. Run again with newer files, the
 * draft is replaced; once posted, it is left as it is. Books not started yet start the day after the trial balance.
 */
class OpeningBalancesSeeder extends Seeder
{
    public function run(QuickBooksImport $import, QuickBooksFolder $folder, Books $books): void
    {
        $trial = $folder->trialBalance();
        $company = $this->company($trial['company']);

        if ($company->books_start_on === null && $trial['date'] !== null) {
            $books->start($company, $trial['date']->copy()->addDay());
            $company->refresh();
        }
        if ($books->hasOpening($company)) {
            $this->command?->info("Opening balances of {$company->name}: posted already, left as they are.");

            return;
        }

        $customers = $folder->contacts(customers: true);
        $suppliers = $folder->contacts(customers: false);
        $by = auth()->user() ?? User::role(Utils::getSuperAdminName())->orderBy('id')->first()
            ?? throw new RuntimeException('There is no administrator yet to prepare the opening balances.');
        $done = $import->importOpening($company, $trial, $customers, $suppliers, $by, $folder->inOthers($trial, $customers, $suppliers));

        $this->command?->info("Opening balances of {$company->name}: a draft of {$done['voucher']->lines()->count()} lines, ".number_format((float) $done['voucher']->lines()->sum('debit'), 2).' on each side.');
        array_map(fn (string $note) => $this->command?->warn($note), $done['notes']);
    }

    /** The one the trial balance names; the only one there is, whatever it is called there. */
    private function company(string $name): Company
    {
        $companies = Company::query()->get();
        $key = fn (string $name): string => Str::lower(Str::squish($name));

        return ($companies->count() === 1 ? $companies->first() : null)
            ?? $companies->first(fn (Company $company): bool => str_starts_with($key($name), $key((string) $company->name)))
            ?? throw new RuntimeException("No company here is called \"{$name}\", as in the trial balance.");
    }
}
