<?php

namespace App\Services\Accounting;

use App\Enums\VatCode;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\TradeItem;
use App\Support\SheetCells;
use App\Support\Vat;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/**
 * The lines of an invoice or a bill from an Excel or CSV file: its columns known by their headings, in English or
 * Arabic, in any order. Nothing is saved: the lines go onto the form, and what could not be told is left empty there.
 */
class TradeLinesFile
{
    /** More would make the form too slow to work with. */
    public const MOST = 200;

    /** What each column is usually called; the first that fits, in this order. An amount with its VAT in it is not read. */
    private const COLUMNS = [
        'none' => '/incl|gross|with vat|شامل|بعد الضريبة/iu',
        'recoverable' => '/recoverable|قابلة للاسترداد/iu',
        'unit_price' => '/price|^(unit )?(rate|cost)$|سعر/iu',
        'net' => '/before (vat|tax)|excl|\bnet\b|قبل|الصافي/iu',
        'vat_amount' => '/(vat|tax).*(amount|value)|(amount|value).*(vat|tax)|مبلغ.*ضريبة|قيمة الضريبة/iu',
        'vat' => '/\bvat\b|\btax\b|ضريبة/iu',
        'quantity' => '/quantity|\bqty\b|الكمية/iu',
        'description' => '/description|details|particulars|narration|الوصف|البيان|التفاصيل/iu',
        'item' => '/^(item|product|service)s?( (name|code))?$|^(البند|الصنف|الخدمة)$/iu',
        'account' => '/account|الحساب/iu',
        'amount' => '/^(line )?amount\b|^المبلغ/iu',
    ];

    private const TOTALS = '/^((sub-?|grand )?totals?|الإجمالي|الاجمالي|المجموع)\b/iu';

    /**
     * @param  array{account: int|null, vat: VatCode}  $otherwise  for the lines the file does not say it of
     * @return array{lines: list<array<string, mixed>>, notes: list<string>}
     */
    public function read(string $path, bool $csv, bool $sale, array $otherwise, bool $inDirhams = true): array
    {
        $columns = null;
        $lines = [];
        $notes = [];
        $items = TradeItem::query()->ofSide($sale)->where('is_active', true)->get()->keyBy(fn (TradeItem $item): string => self::same($item->name));
        $accounts = LedgerAccount::query()->postable()->get();

        foreach (SheetCells::rows($path, $csv, __('This file could not be read. Save it as Excel (.xlsx) or CSV.')) as $number => $cells) {
            if ($columns === null) {
                $columns = self::columns($cells);

                continue;
            }

            $of = fn (string $column): mixed => isset($columns[$column]) ? ($cells[$columns[$column]] ?? '') : '';
            $text = fn (string $column): string => SheetCells::text($of($column));

            if (implode('', array_map(SheetCells::text(...), $cells)) === '') {
                continue;
            }
            // The sum below the lines; an amount with nothing said of it is most often one too.
            $words = $text('item').$text('description').$text('account');
            if ($words === '' || ($text('account') === '' && $text('unit_price') === '' && preg_match(self::TOTALS, $words) === 1)) {
                $notes[__('Left out: totals, and rows with no item, description or account')][] = $number;

                continue;
            }
            if (count($lines) === self::MOST) {
                throw new RuntimeException(__('This file has more than :most lines. Divide it over more than one document.', ['most' => self::MOST]));
            }

            $item = $items->get(self::same($text('item')));
            if ($item === null && $text('item') !== '') {
                $notes[__('The item is not in your list; it was written in the description')][] = $number;
            }

            $account = $text('account') !== ''
                ? self::account($accounts, $text('account'))
                : ($accounts->find($item?->ledger_account_id)?->getKey() ?? $otherwise['account']);
            if ($account === null) {
                $notes[__('Choose the account')][] = $number;
            }

            [$quantity, $price, $agrees] = self::priced($text, $of, $inDirhams ? $item : null);
            if ($quantity === null || $price === null) {
                $notes[__('Write the quantity or the price')][] = $number;
            } elseif (! $agrees) {
                $notes[__('Check: the amount in the file is not the quantity times the price')][] = $number;
            }

            $said = SheetCells::number($of('vat_amount'));
            $vat = self::vat($of('vat'), $said, $sale, $text('vat') === '' && $item?->vat_code ? $item->vat_code : $otherwise['vat']);
            if ($vat === null) {
                $notes[__('Choose the VAT')][] = $number;
            }

            $lines[] = [
                'trade_item_id' => $item?->getKey(),
                'description' => $item !== null
                    ? ($text('description') ?: $item->lineDescription())
                    : implode(' — ', array_unique(array_filter([$text('item'), $text('description')], filled(...)))),
                'ledger_account_id' => $account,
                'quantity' => $quantity,
                'unit_price' => $price,
                'vat_code' => $vat?->value,
                'vat' => $vat?->hasVat() ? ($said ?? $vat->vatOn(round((float) $quantity * (float) $price, 2))) : 0,
                ...($sale ? [] : ['vat_recoverable' => self::yes($text('recoverable')) ?? $item->vat_recoverable ?? true]),
            ];
        }

        if ($columns === null) {
            throw new RuntimeException(__('The columns were not found. The file needs a row of headings with a description or an item, and a unit price or an amount.'));
        }
        if ($lines === []) {
            throw new RuntimeException(__('No lines were found in this file.'));
        }

        return ['lines' => $lines, 'notes' => array_map(
            fn (string $note, array $rows): string => $note.' ('.__('rows in the file: :rows', ['rows' => implode(', ', array_slice($rows, 0, 15)).(count($rows) > 15 ? ' …' : '')]).')',
            array_keys($notes), $notes,
        )];
    }

    /** A file to fill: the headings, and on a second sheet what can be written under them. Its path. */
    public function sample(bool $sale): string
    {
        $path = storage_path('app/temp/'.Str::uuid().'.xlsx');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        $writer = new Writer;
        $writer->openToFile($path);
        $bold = (new Style)->setFontBold();
        $sheet = function (string $name) use ($writer): void {
            $writer->getCurrentSheet()->setName($name);
            if (app()->getLocale() === 'ar') {
                $writer->getCurrentSheet()->setSheetView((new SheetView)->setRightToLeft(true));
            }
        };

        $sheet(__('Lines'));
        $writer->addRow(Row::fromValues([
            __('Item'), __('Description'), __('Account'), __('Quantity'), __('Unit price'), __('VAT'), __('VAT amount'), ...($sale ? [] : [__('Recoverable')]),
        ], $bold));

        $writer->addNewSheetAndMakeItCurrent();
        $sheet(__('What to write'));
        $writer->addRow(Row::fromValues([__('Item'), __('Account'), __('Name'), __('VAT')], $bold));
        $lists = [
            array_values(TradeItem::options($sale)),
            LedgerAccount::query()->postable()->orderBy('code')->get()->all(),
            array_values(VatCode::optionsFor($sale)),
        ];
        for ($row = 0; $row < max(array_map(count(...), $lists)); $row++) {
            $account = $lists[1][$row] ?? null;
            $writer->addRow(Row::fromValues([$lists[0][$row] ?? '', (string) $account?->code, (string) $account?->displayName(), $lists[2][$row] ?? '']));
        }
        $writer->close();

        return $path;
    }

    /** The place of each column, when a row is the headings. @param list<mixed> $cells @return array<string, int>|null */
    private static function columns(array $cells): ?array
    {
        $found = [];

        foreach ($cells as $place => $cell) {
            $heading = SheetCells::text($cell);
            $column = $heading === '' || mb_strlen($heading) > 60 ? null : array_find_key(self::COLUMNS, fn (string $names): bool => preg_match($names, $heading) === 1);

            if ($column !== null) {
                $found[$column] ??= $place;
            }
        }

        if (! isset($found['net']) && isset($found['amount'])) {
            $found['net'] = $found['amount'];
        }

        return (isset($found['description']) || isset($found['item'])) && (isset($found['unit_price']) || isset($found['net'])) ? $found : null;
    }

    /**
     * The quantity and the price that come to the amount in the file, and whether they do. A price is kept to the
     * fils: where that would change the amount of the line, the line is one of its whole amount.
     *
     * @return array{float|null, float|null, bool}
     */
    private static function priced(callable $text, callable $of, ?TradeItem $item): array
    {
        $quantity = $text('quantity') === '' ? 1.0 : SheetCells::number($of('quantity'), 3);
        $net = SheetCells::number($of('net'));
        $price = SheetCells::number($of('unit_price'), 6);

        if ($price === null && $text('unit_price') === '') {
            $price = match (true) {
                $net !== null => $quantity ? $net / $quantity : null,
                default => $item?->unit_price !== null ? (float) $item->unit_price : null,
            };
        }
        if ($quantity === null || $price === null) {
            return [$quantity, $price === null ? null : round($price, 2), true];
        }
        if ($quantity < 0) {
            [$quantity, $price] = [-$quantity, -$price];
        }

        $fils = fn (float $amount): int => JournalVoucher::fils(round($amount, 2));
        $comes = round($quantity * $price, 2);

        // Another amount altogether, a discount perhaps: told, and the quantity and price are kept.
        if ($net !== null && abs($fils($net) - $fils($comes)) > ceil($quantity / 2)) {
            return [$quantity, round($price, 2), false];
        }

        return $fils($quantity * round($price, 2)) === $fils($net ?? $comes) ? [$quantity, round($price, 2), true] : [1.0, $net ?? $comes, true];
    }

    /** By its code, alone or before its name, or by its name in either language. @param Collection<int, LedgerAccount> $accounts */
    private static function account(Collection $accounts, string $said): ?int
    {
        $code = preg_match('/^([\w.-]*\d[\w.-]*)(\s|$)/u', $said, $found) === 1 ? $found[1] : null;
        $byCode = $code === null ? null : $accounts->first(fn (LedgerAccount $account): bool => (string) $account->code === $code);
        $named = $accounts->filter(fn (LedgerAccount $account): bool => in_array(self::same($said), [self::same((string) $account->name), self::same((string) $account->name_ar)], true));

        return ($byCode ?? ($named->count() === 1 ? $named->first() : null))?->getKey();
    }

    /**
     * How VAT treats the line. No VAT can be zero-rated, exempt or out of scope, which the return tells apart: a bare 0
     * is not taken for one of them unless it is what the other lines are.
     */
    private static function vat(mixed $cell, ?float $amount, bool $sale, VatCode $otherwise): ?VatCode
    {
        $said = self::same(SheetCells::text($cell));
        $rate = is_numeric($bare = trim($said, '% ')) ? (float) $bare : null;
        $code = match (true) {
            $said === '' => $amount === null || ($amount != 0.0) === $otherwise->hasVat() ? $otherwise : ($amount != 0.0 ? VatCode::STANDARD : null),
            // A cell of Excel shown as 5% holds 0.05.
            $rate !== null && $rate > 0 => in_array(round($rate, 4), [round(Vat::rate(), 4), round(Vat::fraction(), 4)], true) ? VatCode::STANDARD : null,
            $rate !== null => $otherwise->hasVat() ? null : $otherwise,
            default => collect(VatCode::cases())->first(fn (VatCode $code): bool => in_array($said, [$code->value, self::same((string) $code->getLabel())], true)) ?? match (true) {
                preg_match('/reverse|عكسي/u', $said) === 1 => VatCode::REVERSE_CHARGE,
                preg_match('/exempt|معف/u', $said) === 1 => VatCode::EXEMPT,
                preg_match('/zero|صفر/u', $said) === 1 => VatCode::ZERO,
                preg_match('/no vat|out of scope|خارج|بدون/u', $said) === 1 => VatCode::OUT_OF_SCOPE,
                preg_match('/standard|أساسي/u', $said) === 1 => VatCode::STANDARD,
                default => null,
            },
        };

        // An amount of VAT on a line said to have none, or a sale that cannot be reversed: for the person to say.
        return ($code && ! $code->hasVat() && (float) $amount != 0.0) || ($sale && $code === VatCode::REVERSE_CHARGE) ? null : $code;
    }

    private static function yes(string $said): ?bool
    {
        return match (true) {
            preg_match('/^(yes|y|true|1|نعم)$/iu', $said) === 1 => true,
            preg_match('/^(no|n|false|0|لا)$/iu', $said) === 1 => false,
            default => null,
        };
    }

    private static function same(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
