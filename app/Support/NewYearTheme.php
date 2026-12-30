<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The New Year theme: falling snow, a string of lights along the top and a greeting beside the user menu, on every
 * page of both panels. Only between its two dates (the office's time): it comes and goes by itself, and a page left
 * open past the last one stops too. Drawn in the browser (filament.partials.new-year-script), over the page without
 * taking its clicks, and never printed.
 */
final class NewYearTheme
{
    /** Its first day. */
    public const FROM = '2026-12-30';

    /** Its last day, shown to the end of it. */
    public const LAST_DAY = '2027-01-04';

    /** The year greeted. */
    public const YEAR = '2027';

    public static function isOn(): bool
    {
        return now()->gte(Carbon::parse(self::FROM)->startOfDay()) && now()->lt(self::endsAt());
    }

    /** The midnight that ends it. */
    public static function endsAt(): CarbonInterface
    {
        return Carbon::parse(self::LAST_DAY)->addDay()->startOfDay();
    }
}
