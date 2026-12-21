<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * A service out for now (Microsoft 365 answering 502, 503…): a failure that passes by itself is not an error to
 * look into, one that has lasted is. Each failure calls lasted(), which notes when the outage began; a success
 * calls over(), which forgets it.
 */
final class Outage
{
    /** Whether the outage under this key has lasted at least these minutes — the first failure begins it. */
    public static function lasted(string $key, int $minutes): bool
    {
        Cache::add(self::key($key), now()->getTimestamp(), now()->addDays(7));

        return now()->getTimestamp() - (int) Cache::get(self::key($key), now()->getTimestamp()) >= $minutes * 60;
    }

    /** It works again: the next failure begins a new outage. */
    public static function over(string $key): void
    {
        Cache::forget(self::key($key));
    }

    private static function key(string $key): string
    {
        return 'outage:'.$key;
    }
}
