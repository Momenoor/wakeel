<?php

namespace App\Filament\Support;

use App\Enums\FeeStatus;
use App\Models\JournalVoucher;
use App\Models\MoneyEntry;
use App\Models\TradeDocument;
use Filament\Schemas\Components\Section;

/**
 * Where an invoice, bill, receipt, payment or voucher stands, as a rubber stamp across the top of its page
 * (.wk-stamp, the theme). Only to be seen at a glance: the status is written among its details too.
 */
final class StatusStamp
{
    public static function on(Section $section): Section
    {
        return $section->extraAttributes(function (TradeDocument|MoneyEntry|JournalVoucher $record): array {
            [$label, $color] = self::of($record);

            return ['class' => 'wk-stamp wk-stamp-'.$color, 'data-stamp' => $label];
        });
    }

    /** What is stamped, and its colour: of a posted invoice or bill, what was paid of it says more. @return array{string, string} */
    public static function of(TradeDocument|MoneyEntry|JournalVoucher $record): array
    {
        $paid = $record instanceof TradeDocument ? $record->payment() : null;

        return match (true) {
            $paid === FeeStatus::PAID => [__('Paid'), 'success'],
            $paid === FeeStatus::PARTIAL => [__('Partially paid'), 'warning'],
            $record instanceof JournalVoucher && $record->reversal !== null => [__('Reversed'), 'danger'],
            default => [(string) $record->status->getLabel(), (string) $record->status->getColor()],
        };
    }
}
