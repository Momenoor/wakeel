<?php

namespace App\Services\Accounting;

/**
 * A PDF has no table: only words, each at its place. The rows are the words on one line, and the columns are where the
 * headings stand: each value belongs to the heading it lines up with, at its left, its right or its middle.
 */
class BankStatementPdf
{
    /** "1,250.00", "(1,250.00)", "1,250.00 DR": money, with its fils. */
    private const MONEY = '/^[\s(+-]*([a-z]{3}\s*)?[\s(+-]*\d[\d,]*\.\d{2}[\s)-]*(dr|cr|[a-z]{3})?$/i';

    /**
     * @param  list<list<array{float|int, float|int, float|int, float|int, bool|int, string}>>  $pages  [left, width, down, size, right to left, text]
     * @param  callable(list<string>): bool  $isHeading  whether a row is the table's headings
     * @param  callable(string): bool  $ofMoney  whether a heading is of amounts
     * @return list<list<string>> the headings once, then a cell for each of them
     */
    public function rows(array $pages, callable $isHeading, callable $ofMoney): array
    {
        $table = [];
        $headings = null;

        foreach ($pages as $page) {
            $lines = $this->lines(is_array($page) ? $page : []);
            $start = $this->headingAt($lines, $isHeading);

            if ($start !== null) {
                [$index, $height, $headings] = $start;
                $headings = array_map(fn (array $heading): array => [...$heading, 'money' => $ofMoney($heading['text'])], $headings);
                $lines = array_slice($lines, $index + $height);
                $table = $table === [] ? [array_column($headings, 'text')] : $table;
            }
            if ($headings === null) {
                continue;
            }

            $last = null;
            $ahead = [];

            foreach ($lines as $index => $line) {
                $cells = array_fill(0, count($headings), []);

                foreach ($line['cells'] as $cell) {
                    $cells[$this->under($cell, $headings)][] = $cell['text'];
                }

                $money = array_filter($line['cells'], fn (array $cell): bool => preg_match(self::MONEY, $cell['text']) === 1);

                // Without an amount: more of the description of the row it stands closer to, above or below.
                if ($money === []) {
                    $above = $last === null ? INF : $line['y'] - $last;
                    $below = isset($lines[$index + 1]) ? $lines[$index + 1]['y'] - $line['y'] : INF;
                    $far = 2.2 * $line['size'];

                    if ($ahead !== [] || ($below <= $far && $below < 0.85 * $above)) {
                        $ahead = $below <= $far ? [...$ahead, $cells] : [];

                        continue;
                    }
                    // Far from both: the page's head or foot.
                    if ($above > $far) {
                        continue;
                    }
                }

                $table[] = array_map(
                    fn (int $place): string => implode(' ', array_merge(...array_column([...$ahead, $cells], $place))),
                    array_keys($headings),
                );
                $ahead = [];
                $last = $line['y'];
            }
        }

        return $table;
    }

    /**
     * The words of a page as lines, from the top, those close together joined.
     *
     * @return list<array{y: float, size: float, cells: list<array{left: float, right: float, text: string}>}>
     */
    private function lines(array $words): array
    {
        $words = array_values(array_filter($words, fn (mixed $word): bool => is_array($word) && count($word) === 6 && trim((string) $word[5]) !== ''));
        usort($words, fn (array $a, array $b): int => [(float) $a[2], (float) $a[0]] <=> [(float) $b[2], (float) $b[0]]);
        $lines = [];

        foreach ($words as [$left, $width, $down, $size, $rtl, $text]) {
            $at = array_key_last($lines);
            $size = max(1.0, (float) $size);

            if ($at === null || abs($lines[$at]['y'] - (float) $down) > 0.4 * $size) {
                $lines[] = ['y' => (float) $down, 'size' => $size, 'words' => []];
                $at = array_key_last($lines);
            }
            $lines[$at]['words'][] = ['left' => (float) $left, 'right' => (float) $left + (float) $width, 'rtl' => (bool) $rtl, 'text' => trim((string) $text)];
        }

        return array_map(function (array $line): array {
            usort($line['words'], fn (array $a, array $b): int => $a['left'] <=> $b['left']);
            $cells = [];

            foreach ($line['words'] as $word) {
                $at = array_key_last($cells);

                if ($at !== null && 0.5 * $line['size'] > $word['left'] - $cells[$at]['right']) {
                    // Arabic is read from the right.
                    $cells[$at]['text'] = $word['rtl'] && $cells[$at]['rtl'] ? $word['text'].' '.$cells[$at]['text'] : $cells[$at]['text'].' '.$word['text'];
                    $cells[$at]['right'] = max($cells[$at]['right'], $word['right']);
                } else {
                    $cells[] = $word;
                }
            }

            return ['y' => $line['y'], 'size' => $line['size'], 'cells' => $cells];
        }, $lines);
    }

    /**
     * Where the headings are on a page: on one line, or on up to three ("Transaction" over "Date").
     *
     * @return array{int, int, list<array{left: float, right: float, text: string}>}|null the line, how many lines, the headings
     */
    private function headingAt(array $lines, callable $isHeading): ?array
    {
        foreach ([1, 2, 3] as $height) {
            foreach (array_keys($lines) as $index) {
                $cells = [];

                foreach (array_slice($lines, $index, $height) as $line) {
                    foreach ($line['cells'] as $cell) {
                        foreach ($cells as $at => $above) {
                            if ($cell['left'] < $above['right'] && $cell['right'] > $above['left']) {
                                $cells[$at] = ['left' => min($above['left'], $cell['left']), 'right' => max($above['right'], $cell['right']), 'text' => $above['text'].' '.$cell['text']];

                                continue 2;
                            }
                        }
                        $cells[] = ['left' => $cell['left'], 'right' => $cell['right'], 'text' => $cell['text']];
                    }
                }
                if ($isHeading(array_column($cells, 'text'))) {
                    usort($cells, fn (array $a, array $b): int => $a['left'] <=> $b['left']);

                    return [$index, $height, $cells];
                }
            }
        }

        return null;
    }

    /** The heading a value lines up with: money under one of amounts, words under another. */
    private function under(array $cell, array $headings): int
    {
        $money = preg_match(self::MONEY, $cell['text']) === 1;
        $fit = array_filter($headings, fn (array $heading): bool => $heading['money'] === $money);
        $headings = $fit === [] ? $headings : $fit;
        $away = array_map(fn (array $heading): float => min(
            abs($cell['left'] - $heading['left']),
            abs($cell['right'] - $heading['right']),
            abs($cell['left'] + $cell['right'] - $heading['left'] - $heading['right']) / 2,
        ), $headings);

        return (int) array_search(min($away), $away, true);
    }
}
