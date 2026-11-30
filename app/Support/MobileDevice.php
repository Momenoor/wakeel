<?php

namespace App\Support;

/**
 * Whether the page is being opened on a phone, read from the browser's
 * user agent. Used where the server must choose before the page is drawn
 * (a calendar's first view), which a CSS breakpoint can't do.
 */
class MobileDevice
{
    public static function is(?string $userAgent = null): bool
    {
        $userAgent ??= request()?->userAgent();

        if (blank($userAgent)) {
            return false;
        }

        // iPads and Android tablets have room for the month grid: phones only.
        return (bool) preg_match('/iPhone|iPod|Android.+Mobile|Windows Phone|BlackBerry|Opera Mini|IEMobile/i', $userAgent)
            && ! preg_match('/iPad|Tablet/i', $userAgent);
    }
}
