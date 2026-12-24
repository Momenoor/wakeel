<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Party;

/**
 * One side of an electronic invoice, as the UAE's format (PINT AE) asks for it: its tax number, its legal registration
 * and its address in parts. Kept in the e_invoice column of a company and of a party.
 */
class EInvoiceParty
{
    /** What a legal registration is: the codes of the format. */
    public const LEGAL_IDS = ['TL' => 'Trade licence', 'EID' => 'Emirates ID', 'PAS' => 'Passport', 'CD' => 'Cabinet decision'];

    /** The format's code of each emirate. */
    public const EMIRATES = [
        'abu_dhabi' => 'AUH',
        'dubai' => 'DXB',
        'sharjah' => 'SHJ',
        'ajman' => 'AJM',
        'umm_al_quwain' => 'UAQ',
        'ras_al_khaimah' => 'RAK',
        'fujairah' => 'FUJ',
    ];

    /** @return array<string, mixed> */
    public static function ofCompany(Company $company): array
    {
        return self::tidy([
            ...($company->e_invoice ?? []),
            'name' => $company->name,
            'trn' => $company->trn,
            'country' => 'AE',
            'region' => self::EMIRATES[(string) $company->emirate] ?? null,
            'legal_id' => $company->trade_license_no,
            'legal_id_type' => 'TL',
            'legal_id_authority' => $company->license_authority,
        ]);
    }

    /** @return array<string, mixed> */
    public static function ofParty(Party $party): array
    {
        return self::tidy([
            ...($party->e_invoice ?? []),
            'name' => $party->legal_name ?: $party->name,
            'trn' => $party->trn,
        ]);
    }

    /** @param array<string, mixed> $details @return array<string, mixed> */
    private static function tidy(array $details): array
    {
        $details['country'] = $details['country'] ?? null ?: 'AE';
        // The first ten digits of a tax registration number, unless another was entered.
        $details['tin'] = $details['tin'] ?? null ?: (filled($details['trn'] ?? null) ? substr((string) $details['trn'], 0, 10) : null);

        return array_filter($details, filled(...));
    }

    /** Every country by its code, in the user's language. @return array<string, string> */
    public static function countries(): array
    {
        $codes = array_filter(
            array_keys(iterator_to_array(\ResourceBundle::create('en', 'ICUDATA-region')->get('Countries'))),
            // Not the unions and the codes that are no country's.
            fn (int|string $code): bool => preg_match('/^(?!EU|EZ|UN|QO|X[AB]|ZZ)[A-Z]{2}$/', (string) $code) === 1,
        );
        $names = array_combine($codes, array_map(fn (string $code): string => \Locale::getDisplayRegion('-'.$code, app()->getLocale()), $codes));
        asort($names);

        return ['AE' => $names['AE'], ...$names];
    }
}
