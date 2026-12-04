<?php

namespace App\Services\MMS;

use App\Mail\LetterEmail;
use App\Models\Matter;
use App\Models\MatterEmail;
use App\Support\Documents;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every email sent from a matter, kept as it went — a PDF of the email
 * (who it was from and to, when, what was attached): with the matter's
 * attachments, and in its OneDrive folder's sent-emails subfolder (OneDrive
 * Settings; not when left empty). Letters, minutes and bulk mail alike.
 * Never stops the send it keeps.
 */
class SentEmailArchive
{
    /*
     * Names kept short enough for Windows: a OneDrive synced to a PC is opened through a path of at most
     * 260 characters — "C:\Users\…\OneDrive - JPA Auditing And Accounting LLC\" alone is some 60, then the
     * assistant's folder, the matter's, its received-emails folder, and the email's own; past the limit
     * Windows shortens each name to "2026-1~1" and OneDrive will not open the file.
     */

    /** The party's name in an email's file name — at most this long. */
    public const PARTY_LIMIT = 20;

    /**
     * An email's name, before ".pdf" — at most this long. Its PDF, its original (.eml) and the folder of
     * the files it came with are all named so, the folder's files inside it: that path too must fit.
     */
    public const NAME_LIMIT = 50;

    /** What an email is about (its subject, shortened) in its name — at most this long. */
    public const TOPIC_LIMIT = 20;

    /** A file an email came with, before its extension — at most this long. */
    public const FILE_LIMIT = 40;

    public function __construct(private readonly MatterOneDriveFolders $folders) {}

    /**
     * An email's file name, sent or received (a reply or not) — when, which way, the
     * party, what about: "2026-10-11 05.48 بريد صادر — شرطة دبي — JPA
     * 2026 986 1". The party's name and the whole kept short; nothing a
     * file name can't hold.
     */
    public static function emailName(bool $sent, string $party, string $about, ?CarbonInterface $at = null, bool $reply = true): string
    {
        // Which way in a word (صادر, وارد, رد): the name keeps its room for whom and what.
        $head = ($at ?? now())->format('Y-m-d H.i').' '.($sent ? __('Outgoing') : ($reply ? __('Reply') : __('Incoming')));
        $party = Str::limit(trim((string) preg_replace('/\s+/u', ' ', $party)), self::PARTY_LIMIT, '…');
        $name = implode(' — ', array_filter([$head, $party, self::topic($about)], fn ($part) => $part !== ''));

        return MatterOneDriveExplorer::cleanName(Str::limit($name, self::NAME_LIMIT, '…'));
    }

    /**
     * What an email is about, as its file name gives it: without "RE:", "FW:" or "رد:" (its name says
     * whether it is a reply already) and without the matter's reference (the matter's folder is named for
     * it) — "رد: إشعار بمأمورية الخبرة — JPA/2026/1010/1" is "إشعار بمأمورية الخبرة".
     */
    public static function topic(string $about): string
    {
        $about = preg_replace('/\bJPA\s*[\/\s]\s*\d{4}\s*[\/\s]\s*\d+(?:\s*[\/\s]\s*\d+)?/iu', ' ', $about) ?? $about;
        $about = preg_replace('/^\s*(?:(?:re|fw|fwd|aw|tr|رد|إعادة توجيه|اعادة توجيه|توجيه)\s*[:：]\s*)+/iu', '', trim($about)) ?? $about;

        $about = trim((string) preg_replace(['/\s+/u', '/^[\s—–\-|:]+|[\s—–\-|:]+$/u'], [' ', ''], $about));

        return Str::limit($about, self::TOPIC_LIMIT, '…');
    }

    /** A file an email came with, its name kept short (FILE_LIMIT), its extension kept. */
    public static function shortFileName(string $name): string
    {
        [$base, $extension] = self::splitName($name);
        $base = rtrim(Str::limit(self::cleanBase($base), self::FILE_LIMIT, ''), " .\t");

        return ($base !== '' ? $base : 'attachment').($extension !== '' ? '.'.$extension : '');
    }

    /**
     * A sent letter or minutes email, kept.
     *
     * @param  array<string, mixed>  $sender
     * @param  list<string|array{email: string, name: string}>  $to  addresses, or each with the name of whose it is
     * @param  list<string>  $cc
     */
    public function keepEmail(Matter $matter, LetterEmail $email, array $sender, string $names, array $to, array $cc, string $title, ?int $userId, ?MatterEmail $record = null): void
    {
        try {
            // Its images from their files (in the email, they're embedded).
            $html = $email->letterHtml;
            foreach ($email->images as $token => $path) {
                $html = str_replace($token, $path, $html);
            }

            $pdf = EmailPdf::render(
                $email->emailSubject,
                $html,
                ['name' => (string) ($sender['name'] ?? ''), 'address' => (string) ($sender['address'] ?? '')],
                $names,
                $to,
                $cc,
                [],
                [...array_map(fn (array $file): array => ['name' => $file['name'], 'size' => strlen((string) $file['data'])], $email->files), ...$email->sharedFiles],
                now(),
            );

            $kept = $this->keep($matter, $pdf, $names, $title, $userId, to: array_map(fn ($address) => is_array($address) ? (string) ($address['email'] ?? '') : (string) $address, $to), record: $record);
            // What was kept, and what it went with, on the email's record — for the matter's Emails tab.
            $record?->noteKept($kept, count($email->files));
        } catch (Throwable $e) {
            Log::warning('Sent email not kept on its matter', ['matter' => $matter->getKey(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * A sent email's PDF — named for its party (emailName()): with the
     * matter's attachments (unless it's kept elsewhere already — a bulk
     * mail's), and in the OneDrive sent-emails folder.
     */
    /**
     * @param  list<string>  $to  whom it went to — for a creditor's own folder (MatterOneDriveFolders::sentEmailsFolderFor())
     * @param  bool  $firstMail  a first mail to a creditor (CreditorFirstMails), named as set: in the creditor's sent
     *                           folder when it is on the list already, else in the first mails folder
     * @param  ?MatterEmail  $record  the email as remembered: an answer goes beside the email it answers
     */
    public function keep(Matter $matter, string $pdf, string $party, string $about, ?int $userId, bool $asAttachment = true, array $to = [], bool $firstMail = false, ?MatterEmail $record = null): array
    {
        $firstFolder = $firstMail ? MatterOneDriveFolders::firstMailFolderFor($matter, null, $to) : '';

        if ($firstFolder !== '') {
            $name = CreditorFirstMails::name($matter, $party, $about, now(), (string) ($to[0] ?? '')).'.pdf';
            $folder = $firstFolder;
        } else {
            $name = self::emailName(true, $party, $about).'.pdf';
            // An answer: in the folder of the email it answers, when that is where its kind go (a creditor's 01 …).
            $folder = MatterOneDriveFolders::threadFolder($record?->parent, $matter, MatterOneDriveFolders::sentEmailsFolderFor($matter, null, $to, nextSerial: false))
                ?? MatterOneDriveFolders::sentEmailsFolderFor($matter, null, $to);
        }

        $path = $this->keepFile($matter, $name, $pdf, 'application/pdf', $folder, $userId, $asAttachment, $inOneDrive);

        return ['name' => $name, 'path' => $path, 'inOneDrive' => (bool) $inOneDrive, 'folder' => $folder];
    }

    /**
     * A file name split into what it is called and its extension — the extension only when it is
     * one (letters and digits): a name that could not be read in full ("…?=") must not make a
     * path or a OneDrive name out of its pieces.
     *
     * @return array{0: string, 1: string} the name without the extension, the extension in lower case
     */
    public static function splitName(string $name): array
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', mb_scrub(SentMailImporter::decodeHeader($name), 'UTF-8')));
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        if (! preg_match('/^[A-Za-z0-9]{1,10}$/', $extension)) {
            return [$name, ''];
        }

        return [Str::beforeLast($name, '.'.$extension), strtolower($extension)];
    }

    /**
     * A file name OneDrive takes: cleaned of what it refuses — "attachment" when nothing is left
     * (a name of only "????").
     */
    public static function cleanBase(string $base): string
    {
        try {
            return MatterOneDriveExplorer::cleanName($base);
        } catch (\RuntimeException) {
            return 'attachment';
        }
    }

    /**
     * A file of an email — its PDF, or one it came with: with the matter's
     * attachments (unless kept elsewhere), and in this subfolder of its
     * OneDrive folder (none: not there).
     */
    public function keepFile(Matter $matter, string $name, string $contents, string $mime, string $subfolder, ?int $userId, bool $asAttachment = true, ?bool &$inOneDrive = null): ?string
    {
        [$base, $extension] = self::splitName($name);
        $name = $base !== '' ? $base.($extension !== '' ? '.'.$extension : '') : $name;
        $path = null;

        if ($asAttachment) {
            try {
                $path = 'attachments/emails/'.$matter->getKey().'/'.now()->format('Ymd-His').'-'.Str::random(6).($extension !== '' ? '.'.$extension : '');
                $disk = Documents::put($path, $contents);

                $matter->attachments()->create([
                    'user_id' => $userId ?? auth()->id(),
                    'type' => 'correspondence',
                    'path' => $path,
                    'disk' => $disk,
                    'name' => $name,
                    'size' => strlen($contents),
                    'extension' => $extension,
                ]);
            } catch (Throwable $e) {
                Log::warning('Email file not kept with the matter\'s attachments', ['matter' => $matter->getKey(), 'error' => $e->getMessage()]);
                $path = null;
            }
        }

        $inOneDrive = $this->keepInOneDrive($matter, $name, $contents, $mime, $subfolder);

        return $path;
    }

    /**
     * A file into a subfolder of the matter's OneDrive folder, and nowhere
     * else. Whether it was saved there: false when the matter has no folder,
     * there is no subfolder to put it in, or OneDrive refused.
     */
    public function keepInOneDrive(Matter $matter, string $name, string $contents, string $mime, string $subfolder, bool $replace = false): bool
    {
        $folder = trim($subfolder);
        if ($folder === '') {
            return false;
        }

        try {
            // As named — a "/" in it no folder.
            [$base, $extension] = self::splitName($name);
            $fileName = self::cleanBase($base).($extension !== '' ? '.'.$extension : '');

            return $this->folders->uploadToSubfolder($matter, $folder, $fileName, $contents, $mime, $replace) !== null;
        } catch (Throwable $e) {
            Log::warning('Email file not saved in OneDrive', ['matter' => $matter->getKey(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * A file of an email of no matter (a bulk mail campaign's reply), kept
     * in its own folder. Where it went.
     */
    public function keepLoose(string $folder, string $name, string $contents): string
    {
        [$base, $extension] = self::splitName($name);
        $path = trim($folder, '/').'/'.self::cleanBase($base).($extension !== '' ? '.'.$extension : '');
        Documents::put($path, $contents);

        return $path;
    }
}
