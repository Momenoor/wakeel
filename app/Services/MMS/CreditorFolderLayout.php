<?php

namespace App\Services\MMS;

use App\Models\Type;

/**
 * A matter type's email folders put in line with its own folders, and its creditors' correspondence in one place:
 *
 *  - a numbered folder an email folder names ("04 الإجراءات") named as the type's folders number it now ("03 الإجراءات")
 *    — one renamed by hand in the list of folders, its email folders left behind, split the emails between the two;
 *  - everything with a creditor in the creditors' claims folder ("04 مطالبات الدائنين"), a folder for each creditor,
 *    and in it what is sent to it (الصادر: the first mail too, once it is on the list) apart from what comes from it
 *    (الوارد: its emails and the files they came with, each in a numbered folder).
 *
 * Only the type's settings change: the emails already in OneDrive move when the type is saved with "Apply to existing
 * matters" (ExistingEmailsRefiling).
 */
final class CreditorFolderLayout
{
    /** In a creditor's folder: what is sent to it. */
    public const OUTGOING = 'الصادر';

    /** In a creditor's folder: what comes from it, with its files. */
    public const INCOMING = 'الوارد';

    /** The claims folder is the one of the type's folders so named. */
    public const CLAIMS = 'مطالبات الدائنين';

    /** A creditor's folder inside it, when the type has none of its own. */
    public const CREDITOR = '{{creditor.number}} {{creditor}}';

    /** The email folders put in line with the type's folders. */
    private const PATHS = ['onedrive_received_emails', 'onedrive_received_plaintiff', 'onedrive_received_defendant', 'onedrive_received_creditors', 'onedrive_sent_emails', 'onedrive_signed_minutes', 'onedrive_minutes', 'onedrive_periodic_reports', 'onedrive_attachments', 'onedrive_attachments_plaintiff', 'onedrive_attachments_defendant', 'onedrive_attachments_creditors', 'onedrive_sent_creditors', 'onedrive_first_to_creditors'];

    /**
     * The fields of the type that change: field => its new value. Nothing when all is as it should be.
     *
     * @return array<string, string>
     */
    public static function changes(Type $type): array
    {
        $lines = array_map(fn (string $line): array => OneDriveClient::segments($line), MatterOneDriveFolders::lines((string) $type->onedrive_subfolders));
        $fields = [];

        foreach (self::PATHS as $field) {
            $value = trim((string) $type->getAttribute($field));

            if ($value !== '') {
                $fields[$field] = self::aligned($value, $lines);
            }
        }

        $keep = MatterOneDriveFolders::lines((string) $type->phase_keep_folders);
        if ($keep !== []) {
            $fields['phase_keep_folders'] = implode("\n", array_map(fn (string $name): string => self::alignedName($name, $lines), $keep));
        }

        $fields = [...$fields, ...self::creditors($type, $fields, $lines)];

        return array_filter($fields, fn (string $value, string $field): bool => $value !== trim((string) $type->getAttribute($field)), ARRAY_FILTER_USE_BOTH);
    }

    /** The type's fields changed (changes()), saved. Whether any changed. */
    public static function apply(Type $type): bool
    {
        $changes = self::changes($type);

        if ($changes === []) {
            return false;
        }

        $type->forceFill($changes)->save();

        return true;
    }

    /**
     * A creditor's folders: its emails and files under الوارد, what is sent to it under الصادر, both in its folder
     * in the claims folder — for a type that files its creditors' emails apart, or keeps a list of them and has a
     * claims folder. The first mails folder moved into the claims folder too.
     *
     * @param  array<string, string>  $fields  the type's email folders, in line already
     * @param  list<list<string>>  $lines
     * @return array<string, string>
     */
    private static function creditors(Type $type, array $fields, array $lines): array
    {
        $received = $fields['onedrive_received_creditors'] ?? '';
        $claims = self::claimsFolder($lines) ?? self::before($received, '{{creditor');

        $ownTemplates = $received !== '' || ($fields['onedrive_sent_creditors'] ?? '') !== '' || ($fields['onedrive_attachments_creditors'] ?? '') !== '';
        if ($claims === null || $claims === '' || (! $ownTemplates && ! $type->has_creditors)) {
            return [];
        }

        // The creditor's folder as the type names it ("{{creditor.number}} {{creditor}}"), else the usual.
        $creditor = collect(OneDriveClient::segments($received ?: ($fields['onedrive_sent_creditors'] ?? '')))
            ->first(fn (string $segment): bool => (bool) preg_match('/\{\{\s*creditor(\.number)?\s*\}\}/u', $segment)) ?? self::CREDITOR;
        $serial = str_contains($received.($fields['onedrive_attachments_creditors'] ?? ''), '{{serial.2}}') ? '{{serial.2}}' : '{{serial}}';
        $folder = $claims.'/'.$creditor;

        $changes = [
            'onedrive_received_creditors' => $folder.'/'.self::INCOMING.'/'.$serial,
            'onedrive_attachments_creditors' => $folder.'/'.self::INCOMING.'/'.$serial,
            'onedrive_sent_creditors' => $folder.'/'.self::OUTGOING,
        ];

        // The first mails, to those not on the list yet: in the claims folder, as the type names theirs.
        $first = $fields['onedrive_first_to_creditors'] ?? '';
        if ($first !== '') {
            $segments = OneDriveClient::segments($first);
            $changes['onedrive_first_to_creditors'] = $claims.'/'.end($segments);
        }

        return $changes;
    }

    /**
     * The claims folder among the type's folders, as the list writes it ("{{matter.phase}}/04 مطالبات الدائنين"),
     * or null when it has none.
     *
     * @param  list<list<string>>  $lines
     */
    private static function claimsFolder(array $lines): ?string
    {
        $claims = MatterOneDriveFolders::looseName(self::CLAIMS);

        foreach ($lines as $segments) {
            if ($segments !== [] && MatterOneDriveFolders::looseName((string) end($segments)) === $claims) {
                return implode('/', $segments);
            }
        }

        return null;
    }

    /** A path up to the folder that holds $mark — null when none does, or the first one does. */
    private static function before(string $path, string $mark): ?string
    {
        $segments = OneDriveClient::segments($path);
        $at = collect($segments)->search(fn (string $segment): bool => str_contains($segment, $mark));

        return is_int($at) && $at > 0 ? implode('/', array_slice($segments, 0, $at)) : null;
    }

    /**
     * A path with each numbered folder of it named as the type's folders number the folder of that name at that
     * place: "{{matter.phase}}/04 الإجراءات/صادر" → "{{matter.phase}}/03 الإجراءات/صادر" when the list has
     * "{{matter.phase}}/03 الإجراءات". One the list has none of, or more than one of, stays as it is.
     *
     * @param  list<list<string>>  $lines
     */
    public static function aligned(string $path, array $lines): string
    {
        $segments = OneDriveClient::segments($path);

        foreach ($segments as $depth => $segment) {
            $before = array_slice($segments, 0, $depth);
            $matches = collect($lines)
                ->filter(fn (array $line): bool => count($line) > $depth && array_slice($line, 0, $depth) === $before && self::sameFolder($line[$depth], $segment))
                ->map(fn (array $line): string => $line[$depth])
                ->unique()
                ->values();

            if ($matches->count() === 1) {
                $segments[$depth] = $matches->first();
            }
        }

        return implode('/', $segments);
    }

    /**
     * A folder of a phase's, by its name alone (a phase's folder kept in progress): named as the list names it.
     *
     * @param  list<list<string>>  $lines
     */
    private static function alignedName(string $name, array $lines): string
    {
        $matches = collect($lines)->map(fn (array $line): string => (string) end($line))
            ->filter(fn (string $folder): bool => self::sameFolder($folder, $name))->unique()->values();

        return $matches->count() === 1 ? $matches->first() : $name;
    }

    /** Two numbered folders of one name ("04 الإجراءات", "03 – الإجراءات"); one with no number is matched by nothing. */
    private static function sameFolder(string $a, string $b): bool
    {
        $numbered = '/^[\d٠-٩]+\s*[-–—_.)]?\s*\S/u';

        return preg_match($numbered, $a) && preg_match($numbered, $b)
            && self::name($a) !== '' && self::name($a) === self::name($b);
    }

    /** A folder's name without its number in front. */
    private static function name(string $folder): string
    {
        return MatterOneDriveFolders::looseName((string) preg_replace('/^[\d٠-٩]+\s*[-–—_.)]?\s*/u', '', $folder));
    }
}
