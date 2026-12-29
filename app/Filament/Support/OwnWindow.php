<?php

namespace App\Filament\Support;

/**
 * A link that opens in a window of its own rather than a tab, to be put beside the page or on another screen.
 */
class OwnWindow
{
    /**
     * The link's onclick. The same name, the same window: opened again, it comes to the front. With Ctrl, Shift or
     * the middle button, or where the browser blocks windows, the link opens as links do (a tab).
     *
     * No double quote, & or < in it: written in an attribute as it is.
     *
     * @param  string  $name  letters, digits and dashes
     */
    public static function onclick(string $name, int $width = 1100): string
    {
        return 'if (event.ctrlKey || event.metaKey || event.shiftKey) { return true; } '
            ."const own = window.open(this.href, '{$name}', 'popup=yes,width=' + Math.min({$width}, screen.availWidth) + ',height=' + screen.availHeight + ',top=0,left=' + Math.max(0, screen.availWidth - {$width})); "
            .'if (! own) { return true; } own.focus(); return false;';
    }
}
