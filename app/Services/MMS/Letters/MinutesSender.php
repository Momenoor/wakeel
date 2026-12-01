<?php

namespace App\Services\MMS\Letters;

use App\Mail\LetterEmail;
use App\Models\MatterContact;
use App\Models\MatterEmail;
use App\Models\MatterMinutes;
use App\Models\MinutesDelivery;
use App\Models\Party;
use App\Models\WhatsAppTemplate;
use App\Services\MMS\MatterProgressRecorder;
use App\Services\MMS\SenderMailer;
use App\Services\MMS\SentEmailArchive;
use App\Services\MMS\SentFolder;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Services\WhatsAppCloud;
use App\Services\WhatsAppService;
use App\Support\Addresses;
use App\Support\EmailGrouping;
use App\Support\Honorific;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Finalised minutes, sent to the attendees to sign and send back: each by
 * email and/or WhatsApp, the PDF attached. Every send is kept (a
 * MinutesDelivery) — a WhatsApp reply with the signed copy is matched to
 * it (see MinutesSignedCopies).
 */
class MinutesSender
{
    /** Between those one email greets, each on their own line (a <br> once filled in). */
    private const LINE = "\u{2028}";

    public function __construct(private readonly WhatsAppCloud $whatsapp, private readonly SharedAttachments $shared) {}

    /**
     * @param  list<array{name?: string, party_id?: ?int, emails?: list<string>, email?: ?string, phone?: ?string, by_email?: bool, by_whatsapp?: bool}>  $recipients
     * @param  list<array{path: string, name: string}>  $attachments  more files, by email only
     * @param  list<string>  $cc  copied in on each email
     * @param  string|bool|null  $grouping  EmailGrouping: one email each, by party, or one for all
     * @param  list<string>|null  $contactsCc  of the addresses recipients brought in (MatterContact), those to copy in on the email to them — null: all
     * @return array{sent: int, failed: int, errors: list<string>}
     */
    public function send(
        MatterMinutes $minutes,
        array $recipients,
        ?string $senderKey = null,
        ?string $subject = null,
        ?string $body = null,
        ?WhatsAppTemplate $template = null,
        ?int $userId = null,
        array $attachments = [],
        array $cc = [],
        string|bool|null $grouping = EmailGrouping::SEPARATE,
        ?array $contactsCc = null,
    ): array {
        $result = ['sent' => 0, 'failed' => 0, 'errors' => []];
        $composer = MinutesService::composer($minutes);
        $values = $composer->values();
        $pdf = $this->pdf($minutes, $composer);
        $fileName = MinutesService::fileName($minutes).'.pdf';
        // Files of this send's own, with the minutes in each email (not on
        // WhatsApp: its approved template carries the minutes only).
        $files = [
            ['name' => $fileName, 'data' => $pdf, 'mime' => 'application/pdf'],
            ...LetterMailer::attachedFiles($attachments),
        ];
        $mediaId = null;
        $arabic = $composer->isArabic();
        $personal = fn (array $group): array => [...$values, ...self::recipientValues($group, $arabic)];
        // A WhatsApp number once to the same person (each to whom it is theirs, though shared).
        $messaged = [];
        // Who it reached (by line), and how, for the matter's progress.
        $reachedRows = [];
        $methods = [];
        $recipients = array_values(array_filter($recipients, 'is_array'));

        // By email: in one email each, by party, or all together.
        $byEmail = $senderKey ? self::emailLines($recipients) : [];
        // Over what an email takes: the files added go by a link in the email, the minutes attached as usual.
        $shared = null;
        if ($byEmail !== []) {
            try {
                ['files' => $files, 'shared' => $shared] = $this->shared->offload($minutes->matter, $files, 1, MinutesService::fileName($minutes), Addresses::emails(collect($byEmail)->flatMap(fn (array $row): array => (array) ($row['emails'] ?? []))->all()), $minutes->shared_files);
            } catch (\RuntimeException $e) {
                $result['errors'][] = $e->getMessage();
                $result['failed'] += count($byEmail);
                $byEmail = [];
            }

            if ($shared !== null && $shared !== $minutes->shared_files) {
                $minutes->forceFill(['shared_files' => $shared])->save();
            }

            if ($shared !== null && ! $shared['anyone']) {
                $result['errors'][] = __('Microsoft 365 allows no links for anyone here: the link to the files opens for the office\'s own accounts only.');
            }
        }
        foreach (self::emailGroups($byEmail, EmailGrouping::from($grouping), $arabic) as $group) {
            $emails = Addresses::emails(collect($group['rows'])->flatMap(fn (array $r) => $r['emails'])->all());
            $greeting = $personal($group);

            $email = self::letterEmail($subject, $body, $greeting, $arabic, $files, SenderMailer::sender($senderKey), $shared);
            // …and whom these recipients brought into the matter.
            $theirs = MatterContact::copiedFor($minutes->matter_id, $emails, collect($group['rows'])->pluck('party_id')->filter()->all(), $contactsCc);
            $copied = Addresses::without(Addresses::emails([...$cc, ...$theirs]), $emails);

            $record = null;
            $raws = [];
            $refused = [];
            $deliveries = [];
            $sent = $this->attempt($minutes, array_values($group['rows']), MinutesDelivery::EMAIL, Str::limit(implode(', ', $emails), 250, ''), $userId, $result, function () use ($senderKey, $email, $group, $copied, $minutes, $userId, &$record, &$raws, &$refused) {
                $sender = SenderMailer::sender($senderKey);
                $to = self::addressed($group['rows']);
                $cc = $copied;

                try {
                    // Each address alone, no name beside it: so it is seen in the mailbox's Sent Items.
                    $message = SenderMailer::using($sender, fn () => Mail::to(Addresses::bare($to))->cc($cc)->send($email));
                    $copies = [$message];
                } catch (\Throwable $refusal) {
                    if (! LetterMailer::refusedAddress($refusal)) {
                        throw $refusal;
                    }

                    // An address that does not exist stops the whole email at the mail server ("550 No Such User Here"):
                    // each is tried on its own, as a letter's — the others get it, and the ones refused are named.
                    [$message, $reached, $cc, $refused, $copies] = LetterMailer::withoutRefused($sender, $email, array_column($to, 'email'), $cc, $refusal);
                    $to = array_values(array_filter($to, fn (array $address): bool => in_array($address['email'], $reached, true)));
                }

                // Every email that went — one an address when they went one by one.
                $raws = array_map(fn ($copy): ?string => $copy?->toString(), $copies);
                // Remembered, for its replies.
                $record = MatterEmail::recordSent($minutes->matter_id, $minutes, $senderKey, $message?->getMessageId(), $email->emailSubject, [...array_column($to, 'email'), ...$cc], $userId);

                return null;
            }, $deliveries);

            // A line whose every address was refused: its delivery failed, not sent.
            $refusedRows = [];
            if ($refused !== []) {
                $result['errors'][] = __('The mail server refused these addresses (they do not exist or cannot receive): :addresses', ['addresses' => implode(', ', $refused)]);
                $lower = fn (array $addresses): array => array_map('mb_strtolower', $addresses);

                foreach (array_values($group['rows']) as $i => $row) {
                    $theirs = $lower(Addresses::emails((array) ($row['emails'] ?? [])));

                    if ($theirs !== [] && array_diff($theirs, $lower($refused)) === [] && isset($deliveries[$i])) {
                        $deliveries[$i]->update(['status' => MinutesDelivery::FAILED, 'error' => Str::limit(__('The mail server refused these addresses (they do not exist or cannot receive): :addresses', ['addresses' => implode(', ', $theirs)]), 1000)]);
                        $result['sent']--;
                        $result['failed']++;
                        $refusedRows[array_keys($group['rows'])[$i]] = true;
                    }
                }
            }

            if ($sent) {
                // A copy in the sender's Sent folder, as a letter's.
                foreach ($raws as $raw) {
                    if ($notCopied = SentFolder::copyQuietly($senderKey, $raw)) {
                        $result['errors'][] = $notCopied;
                    }
                }

                $reachedRows += array_diff_key(array_fill_keys(array_keys($group['rows']), true), $refusedRows);
                $methods[MatterProgressRecorder::EMAIL] = true;

                // Kept with the matter as it went — once the page has answered.
                $names = collect($group['rows'])->pluck('name')->filter()->implode('، ');
                $title = __('Minutes no. :number', ['number' => $minutes->number]);
                $sender = SenderMailer::sender($senderKey);
                if ($minutes->matter) {
                    defer(fn () => app(SentEmailArchive::class)->keepEmail($minutes->matter, $email, $sender, $names, self::addressed($group['rows']), $copied, $title, $userId, $record));
                }
            }
        }

        // By WhatsApp: each on their own.
        foreach ($recipients as $i => $recipient) {
            $phone = WhatsAppService::formatWhatsAppNumber($recipient['phone'] ?? null);

            $once = $phone.'|'.mb_strtolower(trim((string) ($recipient['name'] ?? '')));
            if (! empty($recipient['by_whatsapp']) && $template && $phone && ! in_array($once, $messaged, true)) {
                $messaged[] = $once;
                $greeting = $personal(self::emailGroups([$i => $recipient], EmailGrouping::SEPARATE, $arabic)[0]);

                $sent = $this->attempt($minutes, [$recipient], MinutesDelivery::WHATSAPP, $phone, $userId, $result, function () use ($template, $phone, $greeting, $pdf, $fileName, &$mediaId) {
                    if ($template->header === 'document' && $mediaId === null) {
                        $mediaId = $this->whatsapp->upload($pdf, 'application/pdf', $fileName);
                    }

                    return $this->whatsapp->sendTemplate(
                        $phone,
                        $template->meta_name,
                        $template->language,
                        $template->parameterValues($greeting),
                        $template->header === 'document' ? ['id' => $mediaId, 'filename' => $fileName] : null,
                    );
                });

                if ($sent) {
                    $reachedRows[$i] = true;
                    $methods[MatterProgressRecorder::WHATSAPP] = true;
                }
            }
        }

        ksort($reachedRows);
        $reached = array_values(array_map(fn (int $i): string => trim((string) ($recipients[$i]['name'] ?? '')), array_keys($reachedRows)));

        if ($reached !== []) {
            MatterProgressRecorder::minutesSent($minutes, $reached, $userId, methods: array_keys($methods));
        }

        return $result;
    }

    /**
     * One send — to one line, or to several in one email — kept for each,
     * whether it went or not.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{sent: int, failed: int, errors: list<string>}  $result
     * @param  callable(): ?string  $send  the message id, if any
     * @param  list<MinutesDelivery>  $made  the deliveries made, one a row in their order — for the caller to mark one of them failed after
     */
    private function attempt(MatterMinutes $minutes, array $rows, string $channel, string $address, ?int $userId, array &$result, callable $send, array &$made = []): bool
    {
        $deliveries = array_map(fn (array $row) => $minutes->deliveries()->create([
            'party_id' => filled($row['party_id'] ?? null) ? (int) $row['party_id'] : null,
            'name' => trim((string) ($row['name'] ?? '')) ?: $address,
            'channel' => $channel,
            'address' => $address,
            'status' => MinutesDelivery::SENT,
            'sent_by' => $userId,
        ]), $rows);
        $made = $deliveries;

        try {
            $messageId = $send();

            foreach ($deliveries as $delivery) {
                $delivery->update(['message_id' => $messageId, 'sent_at' => now()]);
                $result['sent']++;
            }

            return true;
        } catch (\Throwable $e) {
            foreach ($deliveries as $delivery) {
                $delivery->update(['status' => MinutesDelivery::FAILED, 'error' => Str::limit($e->getMessage(), 1000)]);
                $result['failed']++;
            }
            $result['errors'][] = collect($deliveries)->pluck('name')->implode('، ').': '.$e->getMessage();

            return false;
        }
    }

    /**
     * The emails to send: one a line; one a party — its own line, its
     * representatives' and theirs who attended for it (a line of no party
     * on its own); or one for all. Each named as it greets: the person, the
     * party, or the parties.
     *
     * @param  array<int, array<string, mixed>>  $rows  by their place in the list
     * @return list<array{name: string, rows: array<int, array<string, mixed>>}>
     */
    /**
     * The first email as it will go — to the first party or person, or to all — its placeholders filled for
     * them, as send() fills them: for the send screen's preview.
     *
     * @param  list<array<string, mixed>>  $recipients  the send screen's lines
     * @return array{to: string, others: int, subject: string, html: string, rtl: bool}
     */
    public static function preview(MatterMinutes $minutes, array $recipients, string $grouping, ?string $subject, ?string $body, ?string $senderKey = null): array
    {
        $composer = MinutesService::composer($minutes);
        $arabic = $composer->isArabic();

        $groups = self::emailGroups(self::emailLines(array_values(array_filter($recipients, 'is_array'))), $grouping, $arabic);
        $first = $groups[0] ?? ['name' => '', 'capacity' => '', 'rows' => []];
        $greeting = [...$composer->values(), ...self::recipientValues($first, $arabic)];
        $email = self::letterEmail($subject, $body, $greeting, $arabic, [], filled($senderKey) ? (SenderMailer::all()[$senderKey] ?? null) : null);

        $html = $email->letterHtml;
        foreach ($email->images as $token => $path) {
            $html = str_replace($token, 'data:'.(mime_content_type($path) ?: 'image/png').';base64,'.base64_encode((string) file_get_contents($path)), $html);
        }

        $to = collect(self::addressed($first['rows']))->map(fn (array $a): string => trim($a['name'].' <'.$a['email'].'>'))->implode(' · ');

        return ['to' => $to, 'others' => max(count($groups) - 1, 0), 'subject' => $email->emailSubject, 'html' => $html, 'rtl' => $email->rtl];
    }

    public static function emailGroups(array $rows, string $grouping, bool $arabic): array
    {
        $name = fn (array $row): string => trim((string) ($row['name'] ?? ''));
        $capacity = fn (array $row): string => trim((string) ($row['capacity'] ?? ''));

        if ($rows === []) {
            return [];
        }

        if ($grouping === EmailGrouping::ALL) {
            return [count($rows) === 1
                ? ['name' => $name(reset($rows)), 'capacity' => $capacity(reset($rows)), 'rows' => $rows]
                : ['name' => $arabic ? 'السادة/ أطراف الدعوى' : 'All parties', 'capacity' => '', 'rows' => $rows]];
        }

        if ($grouping === EmailGrouping::SEPARATE) {
            return array_values(array_map(fn (array $row, int $i): array => ['name' => $name($row), 'capacity' => $capacity($row), 'rows' => [$i => $row]], $rows, array_keys($rows)));
        }

        $groups = [];
        foreach ($rows as $i => $row) {
            $key = filled($row['group'] ?? null) ? 'party-'.(int) $row['group'] : 'line-'.$i;
            $groups[$key][$i] = $row;
        }

        return array_values(array_map(function (array $group) use ($name, $capacity): array {
            // Greeted as the party, when it's among them; else the first.
            $party = collect($group)->first(fn (array $row) => filled($row['group'] ?? null) && (int) ($row['party_id'] ?? 0) === (int) $row['group']);

            return ['name' => $name($party ?? reset($group)), 'capacity' => $capacity($party ?? reset($group)), 'rows' => $group];
        }, $groups));
    }

    /**
     * The lines to email, by their place in the list, each with its addresses: every line its own, though
     * it shares an inbox with another (a party and whoever stands for it) — the same person listed twice
     * once.
     *
     * @param  list<array<string, mixed>>  $recipients
     * @return array<int, array<string, mixed>>
     */
    private static function emailLines(array $recipients): array
    {
        $seen = [];
        $lines = [];

        foreach ($recipients as $i => $recipient) {
            $who = mb_strtolower(trim((string) ($recipient['name'] ?? '')));
            $emails = Addresses::without(Addresses::emails([...(array) ($recipient['emails'] ?? []), $recipient['email'] ?? null]), $seen[$who] ?? []);

            if (! empty($recipient['by_email']) && $emails !== []) {
                $seen[$who] = [...$seen[$who] ?? [], ...$emails];
                $lines[$i] = [...$recipient, 'emails' => $emails];
            }
        }

        return $lines;
    }

    /**
     * Whom an email is to, as its To shows them: each inbox once, under the name and capacity of whoever
     * it is theirs ("السيد/ سالم الجديد - مفوضاً عن (…)"), those sharing it together.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{email: string, name: string}>
     */
    private static function addressed(array $rows): array
    {
        return Addresses::named(array_map(fn (array $row): array => [
            'name' => trim(trim((string) ($row['name'] ?? '')).(filled($row['capacity'] ?? null) ? ' - '.trim((string) $row['capacity']) : '')),
            'emails' => (array) ($row['emails'] ?? []),
        ], $rows));
    }

    /**
     * The email, its placeholders filled: those greeted, each on a line ({{recipient.salutation}} of
     * several) — one after another in the subject.
     *
     * @param  array<string, string>  $greeting
     * @param  list<array<string, mixed>>  $files
     * @param  ?array{url: string, anyone: bool, folder: string, names: list<string>, bytes: int}  $shared  the files sent as a link instead (SharedAttachments)
     */
    private static function letterEmail(?string $subject, ?string $body, array $greeting, bool $arabic, array $files, ?array $sender = null, ?array $shared = null): LetterEmail
    {
        return new LetterEmail(
            PlaceholderRenderer::apply((string) ($subject ?: self::defaultSubject($arabic)), array_map(fn ($value) => str_replace(self::LINE, $arabic ? '، ' : '; ', strip_tags((string) $value)), $greeting)),
            // The mailbox's signature at its end, as every email sent from a mailbox — the link to the files sent by
            // link where the email puts it, else in a note before the signature.
            SenderMailer::withSignature(str_replace(self::LINE, '<br>', SharedAttachments::withNote(SharedAttachments::fill((string) ($body ?: self::defaultBody($arabic)), $greeting, $shared, $arabic), $shared, $arabic)), $sender),
            $arabic,
            [],
            $files,
            SharedAttachments::listed($shared),
        );
    }

    /**
     * The recipient's placeholders for an email (or a WhatsApp message): named as it greets, its
     * {{recipient.role}} their capacity, and {{recipient.salutation}} each it goes to by name and
     * capacity — "السيد/ سالم الجديد المحترم - مفوضاً عن (…)", those of one email each on a line.
     *
     * @param  array{name: string, capacity: string, rows: array<int, array<string, mixed>>}  $group
     * @return array<string, string>
     */
    private static function recipientValues(array $group, bool $arabic): array
    {
        $salutations = collect($group['rows'])
            ->map(fn (array $row): string => trim(trim((string) ($row['name'] ?? '')) === '' ? '' : Honorific::salutation((string) $row['name'], $arabic)
                .(filled($row['capacity'] ?? null) ? ' - '.trim((string) $row['capacity']) : '')))
            ->filter()
            ->unique()
            ->implode(self::LINE);

        return [
            ...Honorific::values($group['name'], $arabic),
            'recipient.role' => $group['capacity'],
            'recipient.salutation' => $salutations !== '' ? $salutations : Honorific::salutation($group['name'], $arabic),
        ];
    }

    /**
     * The PDF filed when the minutes were finalised; made afresh when it
     * isn't there.
     */
    private function pdf(MatterMinutes $minutes, LetterComposer $composer): string
    {
        $attachment = $minutes->attachment;

        return $attachment?->fileExists()
            ? (string) $attachment->storage()->get($attachment->path)
            : (new LetterPdf($composer))->render();
    }

    /**
     * Who to send to: the attendees marked present — and, for every main
     * party someone attended for (itself, its lawyer, an agent or an
     * employee), that party and all its representatives too, present or
     * not. Each with their capacity, all their emails (the one typed at the
     * meeting first) and their phone (typed, else their party's latest).
     *
     * @return list<array{name: string, capacity: ?string, party_id: ?int, emails: list<string>, phone: ?string, by_email: bool, by_whatsapp: bool}>
     */
    public static function recipients(MatterMinutes $minutes): array
    {
        $arabic = (($minutes->template?->locale) ?: 'ar') !== 'en';
        $candidates = LetterComposer::candidates($minutes->matter, $arabic);
        $present = collect($minutes->attendees ?? [])
            ->filter(fn ($a) => is_array($a) && ! empty($a['present']) && filled($a['name'] ?? null))
            ->values();

        // The main parties attended for.
        $mainOf = [];
        foreach ($candidates as $c) {
            if (filled($c['party_id'] ?? null)) {
                $mainOf[(int) $c['party_id']] ??= filled($c['of'] ?? null) ? (int) ($candidates[$c['of']]['party_id'] ?? 0) : (int) $c['party_id'];
            }
        }

        $attendedFor = $present
            ->map(fn (array $a): ?int => filled($a['represents'] ?? null)
                ? ($mainOf[(int) $a['represents']] ?? (int) $a['represents'])
                : ($mainOf[(int) ($a['party_id'] ?? 0)] ?? null))
            ->filter()
            ->unique()
            ->all();

        // …with everyone of theirs who wasn't there.
        $sentTo = $present->pluck('party_id')->filter()->map(fn ($id) => (int) $id)->all();
        $absent = collect($candidates)
            ->filter(fn (array $c): bool => filled($c['party_id'] ?? null)
                && in_array($mainOf[(int) $c['party_id']] ?? null, $attendedFor, true)
                && ! in_array((int) $c['party_id'], $sentTo, true))
            ->unique('party_id')
            ->map(fn (array $c): array => [
                'title' => MinutesService::isCompany((string) $c['name']) ? ($arabic ? 'السادة/' : 'Messrs.') : ($arabic ? 'الأستاذ/' : 'Mr.'),
                'name' => $c['name'],
                'capacity' => $c['role'] ?? null,
                'party_id' => $c['party_id'],
            ]);

        $rows = $present->concat($absent->values());
        $parties = Party::query()->whereIn('id', $rows->pluck('party_id')->filter())->get()->keyBy('id');

        $groupOf = fn (array $a): ?int => filled($a['represents'] ?? null)
            ? ($mainOf[(int) $a['represents']] ?? (int) $a['represents'])
            : ($mainOf[(int) ($a['party_id'] ?? 0)] ?? null);

        // Each their own contact — the one typed at the meeting first, then their party's, its latest
        // first — though a party and whoever stands for it share an inbox or a number: each line its own
        // email, addressed to them.
        return $rows
            ->values()
            ->map(function (array $a) use ($minutes, $parties, $groupOf): array {
                $party = filled($a['party_id'] ?? null) ? $parties->get($a['party_id']) : null;
                $emails = Addresses::emails([$a['email'] ?? null, ...array_reverse(Addresses::emails($party?->email ?? []))]);
                $phone = collect([$a['phone'] ?? null, ...array_reverse((array) ($party?->phone ?? []))])
                    ->filter(fn ($number): bool => filled($number))
                    ->map(fn ($number): string => trim((string) $number))
                    ->first();

                return [
                    'name' => trim(trim((string) ($a['title'] ?? '')).' '.trim((string) $a['name'])),
                    // As listed in the minutes: typed, else whom they stand for ("مفوضاً عن (…)").
                    'capacity' => trim((string) ($a['capacity'] ?? '')) ?: MinutesService::capacityFor($minutes, $a['represents'] ?? null, $a['as'] ?? null),
                    'party_id' => $party?->getKey(),
                    // The main party it goes with, sent by party.
                    'group' => $groupOf($a),
                    'emails' => $emails,
                    'phone' => $phone,
                    'by_email' => $emails !== [],
                    'by_whatsapp' => filled($phone),
                ];
            })
            ->values()
            ->all();
    }

    public static function defaultSubject(bool $arabic): string
    {
        return $arabic
            ? 'محضر اجتماع الخبرة رقم ({{minutes.number}}) — الدعوى رقم {{matter.reference}} — للتوقيع'
            : 'Minutes No. {{minutes.number}} — {{matter.reference}} — for signature';
    }

    public static function defaultBody(bool $arabic): string
    {
        return $arabic
            ? '<p>{{recipient.salutation}}،</p><p>تحية طيبة وبعد،</p>'
                .'<p>نرفق لكم محضر اجتماع الخبرة رقم ({{minutes.number}}) في الدعوى رقم {{matter.reference}}، المنعقد بتاريخ {{meeting.date}}.</p>'
                .'<p>نرجو التكرم بمراجعة المحضر وتوقيعه، ثم إعادة إرساله إلينا موقّعاً.</p><p>مع خالص الشكر والتقدير.</p>'
            : '<p>Dear {{recipient.name}},</p>'
                .'<p>Please find attached the minutes No. {{minutes.number}} of the expert meeting in case {{matter.reference}}, held on {{meeting.date}}.</p>'
                .'<p>Kindly review and sign them, and send them back to us signed.</p><p>Kind regards.</p>';
    }
}
