<?php

namespace App\Filament\Support;

use App\Support\Addresses;
use Filament\Forms\Components\TagsInput;

/**
 * A tags field of email addresses where several typed or pasted at once are each a tag of their own: split on
 * ";", ",", "،", spaces, tabs and new lines, trimmed, each inbox once (Addresses::split()).
 */
final class EmailTags
{
    /** The keys that end an address as it is typed. */
    public const SPLIT_KEYS = ['Tab', ',', ';', '،', ' '];

    /**
     * In the browser, a paste has its new lines and every separator made a comma before the field splits it
     * (a one-line input would drop the new lines, joining the addresses); on the server, whatever still holds
     * several (one typed and left by clicking away) is split before it is checked and saved.
     */
    public static function configure(TagsInput $field): TagsInput
    {
        return $field
            ->splitKeys(self::SPLIT_KEYS)
            ->extraInputAttributes([
                'x-on:paste' => "\$event.preventDefault(); newTag = (newTag + ',' + (\$event.clipboardData?.getData('text') ?? '')).replace(/[\\s,;،]+/g, ',')",
            ])
            ->nestedRecursiveRules(['email'])
            ->mutateStateForValidationUsing(fn ($state): array => Addresses::split($state))
            ->mutateDehydratedStateUsing(fn ($state): array => Addresses::split($state));
    }

    public static function make(string $name): TagsInput
    {
        return self::configure(TagsInput::make($name));
    }
}
