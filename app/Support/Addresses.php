<?php

namespace App\Support;

use App\Services\WhatsAppService;

/**
 * Email addresses and phone numbers compared as what they reach, so nothing
 * is sent twice to the same place: "Info@Office.ae" and "info@office.ae"
 * are one inbox; 050…, +97150… and 0097150… one WhatsApp number.
 */
class Addresses
{
    /**
     * The valid addresses, each once (the first spelling kept), in order.
     *
     * @param  iterable<mixed>  $emails
     * @return list<string>
     */
    public static function emails(iterable $emails): array
    {
        $kept = [];

        foreach (collect($emails)->flatten() as $email) {
            $email = trim((string) $email);

            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $kept[self::emailKey($email)] ??= $email;
            }
        }

        return array_values($kept);
    }

    /**
     * What was typed or pasted as addresses, each its own: "a@x.ae; b@y.ae, c@z.ae" (and with spaces, tabs,
     * new lines or the Arabic comma between them) three of them — trimmed, each inbox once (the first spelling
     * kept), in order. Not checked as addresses here: a wrong one is left for the field to show as wrong.
     *
     * @param  iterable<mixed>|string|null  $typed
     * @return list<string>
     */
    public static function split(iterable|string|null $typed): array
    {
        $kept = [];

        foreach (collect(is_iterable($typed) ? $typed : [$typed])->flatten() as $value) {
            foreach (preg_split('/[\s,;،]+/u', (string) $value) ?: [] as $email) {
                $email = trim($email);

                if ($email !== '') {
                    $kept[self::emailKey($email)] ??= $email;
                }
            }
        }

        return array_values($kept);
    }

    /**
     * Addresses with the names of those they belong to, for an email's To: one entry per inbox (the first
     * spelling kept), in order, named after everyone it is given for — a party and its lawyer sharing an
     * address are "the party / the lawyer" on it.
     *
     * @param  iterable<array{name?: ?string, emails?: iterable<mixed>}>  $rows  each someone and their addresses
     * @return list<array{email: string, name: string}>
     */
    public static function named(iterable $rows): array
    {
        $to = [];

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));

            foreach (self::emails((array) ($row['emails'] ?? [])) as $email) {
                $to[self::emailKey($email)] ??= ['email' => $email, 'names' => []];
                if ($name !== '' && ! in_array($name, $to[self::emailKey($email)]['names'], true)) {
                    $to[self::emailKey($email)]['names'][] = $name;
                }
            }
        }

        return array_values(array_map(fn (array $a): array => ['email' => $a['email'], 'name' => implode(' / ', $a['names'])], $to));
    }

    /**
     * The addresses alone, for an email's To or Cc — no one's name beside them: Outlook's Sent Items shows a
     * recipient's name in place of the address, and which address it went to could not be seen there.
     *
     * @param  iterable<string|array{email: string, name?: ?string}>  $addresses
     * @return list<string>
     */
    public static function bare(iterable $addresses): array
    {
        return self::emails(collect($addresses)->map(fn ($address) => is_array($address) ? ($address['email'] ?? '') : $address));
    }

    public static function emailKey(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function phoneKey(string $phone): string
    {
        return WhatsAppService::formatWhatsAppNumber($phone) ?? (preg_replace('/\D+/', '', $phone) ?? '');
    }

    /**
     * The phone numbers, each once (the first spelling kept), in order — one typed "0502254994" and one
     * "502254994", "+971 50 225 4994" or "04 2572778" and "042572778" are one number. Several in one
     * ("506766630;509700057") are each a number.
     *
     * @param  iterable<mixed>  $phones
     * @return list<string>
     */
    public static function phones(iterable $phones): array
    {
        $kept = [];

        foreach (collect($phones)->flatten() as $value) {
            foreach (preg_split('/[;,،\/\n]+/u', (string) $value) ?: [] as $phone) {
                $phone = trim($phone);
                $key = self::localPhoneKey($phone);

                if ($key !== '') {
                    $kept[$key] ??= $phone;
                }
            }
        }

        return array_values($kept);
    }

    /** A phone number as it is dialled in the UAE without its leading 0: no +971, 00971 or 971 before it. */
    public static function localPhoneKey(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);
        $digits = (string) preg_replace('/^(?:00)?971/', '', $digits);

        return ltrim($digits, '0');
    }

    /**
     * $emails without those in $already (compared as inboxes).
     *
     * @param  list<string>  $emails
     * @param  iterable<string>  $already
     * @return list<string>
     */
    public static function without(array $emails, iterable $already): array
    {
        $taken = collect($already)->map(fn ($email) => self::emailKey((string) $email))->flip();

        return array_values(array_filter($emails, fn (string $email): bool => ! $taken->has(self::emailKey($email))));
    }
}
