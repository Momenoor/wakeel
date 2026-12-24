<?php

namespace App\Services\Accounting;

use App\Models\ExchangeRate;
use App\Models\LedgerAccount;
use App\Models\TradeDocument;
use App\Support\Currency;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** What a currency was worth in dirhams on a day: the last rate entered until then. */
class ExchangeRates
{
    /** The dirham is held to the US dollar at this rate: used until one is entered. */
    private const PEGGED = ['USD' => 3.6725];

    /** Null when none was entered. */
    public function on(string $currency, CarbonInterface $date): ?float
    {
        if ($currency === Currency::CODE) {
            return 1.0;
        }

        $rate = ExchangeRate::query()
            ->where('currency', $currency)
            ->where('date', '<', Carbon::parse($date->toDateString())->addDay()->toDateString())
            ->orderByDesc('date')
            ->value('rate');

        return $rate === null ? (self::PEGGED[$currency] ?? null) : (float) $rate;
    }

    /** An amount of one currency in another, through the dirham; null when a rate is missing. */
    public function convert(float $amount, string $from, string $to, CarbonInterface $date): ?float
    {
        $sold = $this->on($from, $date);
        $bought = $this->on($to, $date);

        return $sold === null || ! $bought ? null : round($amount * $sold / $bought, 2);
    }

    /** Whether the books have anything in another currency: until then the screens do not mention it. */
    public static function inUse(): bool
    {
        return LedgerAccount::query()->whereNotNull('currency')->exists()
            || TradeDocument::query()->where('currency', '!=', Currency::CODE)->exists();
    }
}
