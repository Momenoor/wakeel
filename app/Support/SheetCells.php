<?php

namespace App\Support;

use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;
use Throwable;

/** The cells of an uploaded Excel or CSV file, and what is written in one. */
final class SheetCells
{
    /**
     * The rows of its first sheet, by their number in the file; of a formula, what it comes to.
     *
     * @return iterable<int, list<mixed>>
     */
    public static function rows(string $path, bool $csv, string $unreadable): iterable
    {
        $options = new CsvOptions;
        $options->FIELD_DELIMITER = $csv ? self::delimiter($path) : ',';
        $reader = $csv ? new CsvReader($options) : new XlsxReader;

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $number => $row) {
                    /** @var Row $row */
                    yield $number => array_map(fn (Cell $cell): mixed => $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue(), $row->getCells());
                }

                break;
            }
        } catch (Throwable $reason) {
            throw new RuntimeException($unreadable, previous: $reason);
        } finally {
            $reader->close();
        }
    }

    /** "1,250.00", "(1,250.00)", "1,250.00 DR", "AED 1,250.00"; null when it is no number. */
    public static function number(mixed $cell, int $decimals = 2): ?float
    {
        if (is_int($cell) || is_float($cell)) {
            return round((float) $cell, $decimals);
        }

        $text = self::text($cell);
        $bare = preg_replace('/[^\d.]/', '', $text);

        if (! is_numeric($bare) || preg_match('/^[\s(+-]*([a-z]{3})?[\s(+-]*[\d.,\s]+[)\s-]*(dr|cr|d|c|[a-z]{3})?\.?$/iu', $text) !== 1) {
            return null;
        }

        return round((float) $bare * (preg_match('/-|\(|\bdr?\.?$|\ddr?\.?$/i', $text) === 1 ? -1 : 1), $decimals);
    }

    public static function text(mixed $cell): string
    {
        return match (true) {
            $cell instanceof DateTimeInterface => $cell->format('Y-m-d'),
            is_scalar($cell) => trim((string) preg_replace('/\s+/u', ' ', (string) $cell)),
            default => '',
        };
    }

    private static function delimiter(string $path): string
    {
        $start = (string) file_get_contents($path, length: 4096);

        return collect([',', ';', "\t"])->sortByDesc(fn (string $with): int => substr_count($start, $with))->first();
    }
}
