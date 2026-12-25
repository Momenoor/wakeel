<?php

namespace App\Services\Accounting;

use App\Models\Company;
use App\Models\Court;
use App\Models\Matter;
use App\Models\Party;
use App\Support\EInvoiceParty;

/**
 * Which emirate's line of the VAT return a sale is on, unless its invoice says another: that of whoever is invoiced —
 * a court's, or a client's — else of the matter's court, else Dubai.
 */
final class SupplyEmirate
{
    public const DEFAULT = 'dubai';

    public static function of(?Party $customer, ?Matter $matter): string
    {
        return self::ofParty($customer) ?? self::known($matter?->court?->emirate) ?? self::DEFAULT;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_map(fn (string $name): string => __($name), Company::EMIRATES);
    }

    public static function label(?string $emirate): string
    {
        return __(Company::EMIRATES[$emirate ?? ''] ?? Company::EMIRATES[self::DEFAULT]);
    }

    private static function ofParty(?Party $party): ?string
    {
        if ($party === null) {
            return null;
        }

        $court = Court::query()->where('party_id', $party->getKey())->whereNotNull('emirate')->value('emirate');
        $address = $party->e_invoice ?? [];

        return self::known($court)
            // Of its address in the country, as an electronic invoice has it.
            ?? (($address['country'] ?? null ?: 'AE') === 'AE' ? (array_search($address['region'] ?? null, EInvoiceParty::EMIRATES, true) ?: null) : null);
    }

    private static function known(?string $emirate): ?string
    {
        return isset(Company::EMIRATES[$emirate ?? '']) ? $emirate : null;
    }
}
