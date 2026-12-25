<?php

namespace App\Services\Accounting;

use App\Support\PartyNames;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SplFileInfo;

/**
 * The QuickBooks exports the seeders read, in storage/app/private/quickbooks: the office's own clients and figures, so
 * they are on the computer only and never in the code. Each file is known by what is in it, whatever its name; of two
 * of a kind, the one saved last.
 */
class QuickBooksFolder
{
    public const NAME = 'quickbooks';

    /** Whose balance is in another currency: name, currency and, where known, its dirhams. */
    public const OTHERS = 'other-currencies.csv';

    public function __construct(private readonly QuickBooksImport $import) {}

    public static function path(string $file = ''): string
    {
        return Storage::disk('local')->path(self::NAME.($file === '' ? '' : '/'.$file));
    }

    /**
     * Files put there: the one of other currencies (.csv) under its own name, each workbook under a number.
     *
     * @param  iterable<SplFileInfo>  $files
     */
    public static function put(iterable $files): void
    {
        File::ensureDirectoryExists(self::path());

        foreach ($files as $number => $file) {
            $extension = strtolower($file instanceof UploadedFile ? $file->getClientOriginalExtension() : $file->getExtension());
            $to = self::path($extension === 'csv' ? self::OTHERS : 'export-'.((int) $number + 1).'.'.($extension === 'xlsm' ? 'xlsm' : 'xlsx'));

            File::copy($file->getRealPath(), $to);
            // The newest of its kind, whatever was there.
            touch($to);
        }
    }

    /** Whether any was put there. */
    public static function hasExports(): bool
    {
        return self::workbooks() !== [];
    }

    /** @return Collection<string, array<string, mixed>> */
    public function accounts(): Collection
    {
        return $this->newest('Account Listing', fn (string $path): Collection => $this->import->accounts($path));
    }

    /** @return Collection<int, array<string, mixed>> */
    public function contacts(bool $customers): Collection
    {
        return $this->newest($customers ? 'Customer Contact List' : 'Supplier Contact List', fn (string $path): Collection => $this->import->contacts($path, $customers));
    }

    /** @return array<string, mixed> */
    public function trialBalance(): array
    {
        return $this->newest('Trial Balance', function (string $path): ?array {
            $trial = $this->import->trialBalance($path);

            return $trial['rows']->isEmpty() ? null : $trial;
        });
    }

    /**
     * The balances in another currency, each in dirhams. Where that is not given: its part of what the trial balance
     * has on that currency's account ("Accounts Receivable - USD").
     *
     * @param  array<string, mixed>  $trial
     * @param  Collection<int, array{name: string, balance: float}>  ...$lists  customers, suppliers
     * @return array<string, array{currency: string, dirhams: float}> by name
     */
    public function inOthers(array $trial, Collection ...$lists): array
    {
        if (! is_file(self::path(self::OTHERS))) {
            return [];
        }

        $given = collect(File::lines(self::path(self::OTHERS)))
            ->map(fn (string $line): array => array_map(fn (?string $cell): string => trim((string) $cell), str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', $line), escape: '')))
            ->filter(fn (array $row): bool => count($row) > 1 && preg_match('/^[A-Z]{3}$/', $row[1]) === 1)
            ->mapWithKeys(fn (array $row): array => [PartyNames::tidy($row[0]) => ['currency' => $row[1], 'dirhams' => $row[2] ?? '']]);
        $others = [];

        foreach (['Accounts Receivable', 'Accounts Payable'] as $side => $control) {
            $with = ($lists[$side] ?? collect())->where('balance', '!=', 0)->filter(fn (array $contact): bool => $given->has($contact['name']));

            foreach ($with->groupBy(fn (array $contact): string => $given[$contact['name']]['currency']) as $currency => $contacts) {
                $account = $trial['rows']->first(fn (array $row): bool => preg_match('/^'.$control.'\b.*\b'.$currency.'\b/i', $row['name']) === 1);
                $sum = round($contacts->sum('balance'), 2);
                $rate = $account === null || $sum === 0.0 ? null : abs($account['amount'] / $sum);
                $left = abs($account['amount'] ?? 0) * ($sum < 0 ? -1 : 1);

                // The largest last: it takes the fils left by rounding.
                foreach ($contacts->sortBy(fn (array $contact): float => abs($contact['balance']))->values() as $number => $contact) {
                    $dirhams = $given[$contact['name']]['dirhams'];

                    if ($dirhams === '' && $rate === null) {
                        throw new RuntimeException(__(':file: give the dirhams of :name.', ['file' => self::OTHERS, 'name' => $contact['name']]));
                    }

                    $value = match (true) {
                        $dirhams !== '' => abs((float) $dirhams),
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

    /** @return list<SplFileInfo> the Excel files there, the one saved last first */
    private static function workbooks(): array
    {
        $files = array_filter(
            is_dir(self::path()) ? File::files(self::path()) : [],
            // "~$": one open in Excel, its lock file.
            fn (SplFileInfo $file): bool => in_array(strtolower($file->getExtension()), ['xlsx', 'xlsm'], true) && ! str_starts_with($file->getFilename(), '~$'),
        );
        usort($files, fn (SplFileInfo $a, SplFileInfo $b): int => $b->getMTime() <=> $a->getMTime());

        return $files;
    }

    /**
     * @template T
     *
     * @param  callable(string): (T|null)  $read
     * @return T
     */
    private function newest(string $report, callable $read): mixed
    {
        foreach (self::workbooks() as $file) {
            try {
                $found = $read($file->getPathname());
            } catch (RuntimeException) {
                continue;
            }
            if ($found !== null && ! ($found instanceof Collection && $found->isEmpty())) {
                return $found;
            }
        }

        throw new RuntimeException(__('Put QuickBooks\' ":report", exported to Excel, in :folder first.', ['report' => $report, 'folder' => self::path()]));
    }
}
