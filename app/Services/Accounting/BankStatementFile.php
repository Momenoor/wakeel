<?php

namespace App\Services\Accounting;

use App\Models\JournalVoucher;
use App\Support\SheetCells;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * A bank's statement as Excel, CSV or PDF. Each bank has its own layout: the columns are known by their headings, in
 * English or Arabic; what is above them and below is passed over.
 */
class BankStatementFile
{
    /** What each column is usually called; the first that fits, in this order. */
    private const COLUMNS = [
        'kind' => '/debit\s*\/\s*credit|\b(dr|cr)\b.*\b(dr|cr)\b|^(type|indicator)$/iu',
        'balance' => '/balance|الرصيد/iu',
        'out' => '/debit|withdraw|paid out|money out|مدين|سحب|المسحوبات/iu',
        'in' => '/credit|deposit|paid in|money in|دائن|إيداع|ايداع|الإيداعات/iu',
        'date' => '/date|التاريخ|تاريخ/iu',
        'reference' => '/\bref|reference|cheque|check no|المرجع|رقم الشيك/iu',
        'description' => '/description|narration|narrative|details|particulars|remarks|البيان|الوصف|التفاصيل/iu',
        'amount' => '/amount|المبلغ/iu',
    ];

    /** What sums up a page or a statement, and is no movement. */
    private const SUMMARY = '/^((opening|closing|available|ledger|current)\s+balance|(sub-?|grand )?totals?\b|balance\b|(brought|carried)\s+(forward|down)|page\s+\d|end of\b|الرصيد|رصيد|الإجمالي|المجموع|صفحة)/iu';

    /**
     * Its movements, the oldest first.
     *
     * @return array{lines: Collection<int, array{date: Carbon, description: string, reference: string|null, amount: float}>, opening: float|null, closing: float|null}
     */
    public function read(string $path, bool $csv): array
    {
        return $this->movements(SheetCells::rows($path, $csv, __('This file could not be read. Save the statement as Excel (.xlsx) or CSV.')));
    }

    /**
     * The same from a PDF: its words with their places on the page, as the browser read them
     * (resources/js/statement-pdf-field.js): of each page a list of [left, width, down, size, right to left, text].
     *
     * @return array{lines: Collection<int, array{date: Carbon, description: string, reference: string|null, amount: float}>, opening: float|null, closing: float|null}
     */
    public function readPdf(string $words): array
    {
        $pages = json_decode($words, true, 8);

        if (! is_array($pages) || $pages === []) {
            throw new RuntimeException(__('This PDF has no text to read: it is a picture. Bring in the Excel file, or add its lines one by one.'));
        }

        return $this->movements(app(BankStatementPdf::class)->rows(
            $pages,
            fn (array $cells): bool => self::columns($cells) !== null,
            fn (string $heading): bool => in_array(self::columnOf($heading), ['in', 'out', 'amount', 'balance'], true),
        ));
    }

    /**
     * @param  iterable<list<mixed>>  $table  its rows, the headings among them
     * @return array{lines: Collection<int, array{date: Carbon, description: string, reference: string|null, amount: float}>, opening: float|null, closing: float|null}
     */
    private function movements(iterable $table): array
    {
        $columns = null;
        $rows = collect();
        $summed = false;

        foreach ($table as $cells) {
            if ($columns === null) {
                $columns = self::columns($cells);

                continue;
            }

            $of = fn (string $column): mixed => isset($columns[$column]) ? ($cells[$columns[$column]] ?? '') : '';
            $date = self::date($of('date'));
            $amount = self::movement($of, isset($columns['amount']));
            $about = SheetCells::text($of('description'));
            $summary = preg_match(self::SUMMARY, $about) === 1;

            // A day's movements, where only the first of them has its date.
            if ($date === null && $amount !== null && $about !== '' && ! $summary && SheetCells::text($of('date')) === '') {
                $date = $rows->last()['date'] ?? null;
            }

            // What follows a summary is more of the summary, not of the movement above it.
            $summed = $summary || ($summed && $amount === null);

            if ($date !== null && $amount !== null && JournalVoucher::fils($amount) !== 0) {
                $rows[] = [
                    'date' => $date,
                    'description' => $about,
                    'reference' => mb_substr(SheetCells::text($of('reference')), 0, 255) ?: null,
                    'amount' => $amount,
                    'balance' => SheetCells::number($of('balance')),
                ];
            } elseif ($date === null && $amount === null && $rows->isNotEmpty() && SheetCells::text($of('date')) === '' && $about !== '' && ! $summed) {
                // The rest of a long description, on a row of its own.
                $last = $rows->pop();
                $rows[] = [...$last, 'description' => trim($last['description'].' '.$about)];
            }
        }

        if ($columns === null) {
            throw new RuntimeException(__('The columns of this statement were not found: a date, a description, and what went in and out, or an amount.'));
        }
        if ($rows->isEmpty()) {
            throw new RuntimeException(__('No movements were found in this file.'));
        }

        $rows = self::oldestFirst($rows);
        $balances = $rows->every(fn (array $row): bool => $row['balance'] !== null);
        $opening = $balances ? round($rows->first()['balance'] - $rows->first()['amount'], 2) : null;
        $closing = $balances ? $rows->last()['balance'] : null;

        if ($balances && JournalVoucher::fils($opening + $rows->sum('amount')) !== JournalVoucher::fils($closing)) {
            throw new RuntimeException(__('The amounts in this file do not lead from its first balance to its last: a row may be missing.'));
        }

        return ['lines' => $rows->map(fn (array $row): array => collect($row)->except('balance')->all())->values(), 'opening' => $opening, 'closing' => $closing];
    }

    /** The place of each column, when a row is the headings. @param list<mixed> $cells @return array<string, int>|null */
    private static function columns(array $cells): ?array
    {
        $found = [];

        foreach ($cells as $place => $cell) {
            $heading = SheetCells::text($cell);

            if (($column = self::columnOf($heading)) !== null) {
                $found[$column] ??= $place;
            }
        }

        return isset($found['date']) && (isset($found['amount']) || (isset($found['in']) && isset($found['out']))) ? $found : null;
    }

    private static function columnOf(string $heading): ?string
    {
        return $heading === '' || mb_strlen($heading) > 60 ? null : array_find_key(self::COLUMNS, fn (string $names): bool => preg_match($names, $heading) === 1);
    }

    /** In above zero, out below; null when the row is no movement. */
    private static function movement(callable $of, bool $oneColumn): ?float
    {
        if ($oneColumn && ($amount = SheetCells::number($of('amount'))) !== null) {
            return match (true) {
                preg_match('/^\s*(d|مدين)/iu', SheetCells::text($of('kind'))) === 1 => -abs($amount),
                preg_match('/^\s*(c|دائن)/iu', SheetCells::text($of('kind'))) === 1 => abs($amount),
                default => $amount,
            };
        }

        [$in, $out] = [SheetCells::number($of('in')), SheetCells::number($of('out'))];

        return $in === null && $out === null ? null : round(abs($in ?? 0) - abs($out ?? 0), 2);
    }

    /** The day before the month, as banks here write it. */
    private static function date(mixed $cell): ?Carbon
    {
        if ($cell instanceof DateTimeInterface) {
            return Carbon::parse($cell->format('Y-m-d'));
        }

        // Excel's own count of days, where the cell is not marked as a date.
        if (is_int($cell) || is_float($cell)) {
            return $cell > 36000 && $cell < 73000 ? Carbon::create(1899, 12, 30)->startOfDay()->addDays((int) $cell) : null;
        }

        $text = SheetCells::text($cell);

        if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4}|\d{2})\b/', $text, $found) === 1) {
            $year = (int) $found[3] + (strlen($found[3]) === 2 ? 2000 : 0);

            return checkdate((int) $found[2], (int) $found[1], $year) ? Carbon::create($year, (int) $found[2], (int) $found[1])->startOfDay() : null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}|^\d{1,2}[\s-]?[a-z]{3,9}[\s,-]*\d{2,4}/i', $text) !== 1) {
            return null;
        }

        try {
            return Carbon::parse($text)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /** Some banks list the newest first: told by the balances, or without them by the dates. */
    private static function oldestFirst(Collection $rows): Collection
    {
        $follows = fn (Collection $rows): int => $rows->sliding(2)->filter(function (Collection $two): bool {
            [$one, $next] = $two->values()->all();

            return $next['balance'] !== null && JournalVoucher::fils(($one['balance'] ?? 0) + $next['amount']) === JournalVoucher::fils($next['balance']);
        })->count();
        $turned = $rows->reverse()->values();

        return match ($follows($rows->values()) <=> $follows($turned)) {
            1 => $rows->values(),
            -1 => $turned,
            default => $rows->first()['date']->gt($rows->last()['date']) ? $turned : $rows->values(),
        };
    }
}
