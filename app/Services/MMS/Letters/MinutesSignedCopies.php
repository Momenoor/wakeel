<?php

namespace App\Services\MMS\Letters;

use App\Enums\NotificationType;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Models\MinutesDelivery;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\MMS\MatterOneDriveFolders;
use App\Services\MMS\MatterPeople;
use App\Services\Notifications\Notifier;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Services\WhatsAppCloud;
use App\Services\WhatsAppService;
use App\Support\Documents;
use App\Support\Honorific;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A file sent on WhatsApp in reply to minutes sent for signature: taken as
 * the signed copy — filed with the matter's attachments, put in the
 * matter's OneDrive folder, the attendee marked as signed, and thanked.
 *
 * The reply is matched to the message it answers; a file sent without
 * replying goes with the latest minutes sent to that number. A text sent
 * instead of the file is kept, told to the sender, and answered once.
 */
class MinutesSignedCopies
{
    /** How long after sending a file without a reply is still matched. */
    private const DAYS = 60;

    private const EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
    ];

    public function __construct(
        private readonly WhatsAppCloud $whatsapp,
        private readonly MatterOneDriveFolders $folders,
    ) {}

    /**
     * One incoming WhatsApp message (as the webhook gives it). True when it
     * was a signed copy taken in.
     *
     * @param  array<string, mixed>  $message
     */
    public function receive(array $message): bool
    {
        $type = $message['type'] ?? null;

        if ($type === 'text') {
            return $this->text($message);
        }

        $media = in_array($type, ['document', 'image'], true) ? ($message[$type] ?? null) : null;
        if (! is_array($media) || blank($media['id'] ?? null)) {
            return false;
        }

        $delivery = $this->delivery((string) ($message['from'] ?? ''), $message['context']['id'] ?? null);
        if (! $delivery) {
            Log::info('WhatsApp file not matched to minutes sent for signature', ['from' => $message['from'] ?? null]);

            return false;
        }

        // Meta sends a message again when it isn't sure it arrived.
        $messageId = (string) ($message['id'] ?? '');
        if ($messageId !== '' && in_array($messageId, $delivery->received_message_ids ?? [], true)) {
            return false;
        }

        $minutes = $delivery->minutes()->with('matter')->first();
        $file = $this->whatsapp->download((string) $media['id']);
        $mime = strtolower(trim(explode(';', $file['mime'] ?: (string) ($media['mime_type'] ?? ''))[0]));
        $extension = self::EXTENSIONS[$mime] ?? (pathinfo((string) ($media['filename'] ?? ''), PATHINFO_EXTENSION) ?: 'bin');

        $copies = count($delivery->signed_attachments ?? []);
        $name = MinutesService::fileName($minutes).' — '.__('signed by :name', ['name' => $delivery->name]).($copies ? ' ('.($copies + 1).')' : '').'.'.$extension;
        $path = 'attachments/minutes/'.$minutes->matter_id.'/signed/'.$minutes->number.'-'.Str::random(8).'.'.$extension;
        $disk = Documents::put($path, $file['data']);

        $attachment = $minutes->matter->attachments()->create([
            'user_id' => $delivery->sent_by,
            'type' => 'minutes_signed',
            'path' => $path,
            'disk' => $disk,
            'name' => $name,
            'size' => strlen($file['data']),
            'extension' => $extension,
        ]);

        $first = $delivery->status !== MinutesDelivery::SIGNED;
        $delivery->update([
            'status' => MinutesDelivery::SIGNED,
            'signed_at' => $delivery->signed_at ?? now(),
            'signed_attachments' => [...($delivery->signed_attachments ?? []), $attachment->getKey()],
            'received_message_ids' => array_values(array_filter([...($delivery->received_message_ids ?? []), $messageId])),
        ]);

        $this->toOneDrive($delivery, $name, $file['data'], $mime ?: 'application/octet-stream');

        if ($first) {
            $this->thank($delivery);
            $this->tell($delivery, $minutes->number, $minutes->matter?->reference);
        }

        return true;
    }

    /**
     * A text sent back instead of the signed copy ("I'll send it tomorrow",
     * "I disagree with item 3"): kept with the delivery, told to whoever
     * sent the minutes, and answered once with how to send the signed copy
     * and how to reach the office. True when it was taken in.
     *
     * @param  array<string, mixed>  $message
     */
    private function text(array $message): bool
    {
        $body = trim((string) ($message['text']['body'] ?? ''));
        if ($body === '') {
            return false;
        }

        $delivery = $this->delivery((string) ($message['from'] ?? ''), $message['context']['id'] ?? null);
        if (! $delivery) {
            Log::info('WhatsApp text not matched to minutes sent for signature', ['from' => $message['from'] ?? null]);

            return false;
        }

        $messageId = (string) ($message['id'] ?? '');
        if ($messageId !== '' && in_array($messageId, $delivery->received_message_ids ?? [], true)) {
            return false;
        }

        $at = isset($message['timestamp']) && is_numeric($message['timestamp'])
            ? now()->setTimestamp((int) $message['timestamp'])
            : now();

        $delivery->update([
            'replies' => [...($delivery->replies ?? []), ['text' => Str::limit($body, 4000), 'at' => $at->toIso8601String()]],
            'received_message_ids' => array_values(array_filter([...($delivery->received_message_ids ?? []), $messageId])),
        ]);

        $minutes = $delivery->minutes()->with('matter')->first();

        // Once for these minutes — not again for every text they send.
        if ($delivery->status !== MinutesDelivery::SIGNED && $delivery->text_reply_sent_at === null) {
            $template = WhatsAppTemplate::default(WhatsAppTemplate::MINUTES_SIGNATURE)?->text_reply;

            if (filled($template) && $this->reply($delivery, (string) $template)) {
                $delivery->update(['text_reply_sent_at' => now()]);
            }
        }

        $this->tellText($delivery, $minutes?->number, $minutes?->matter?->reference, $body);

        return true;
    }

    /**
     * A plain WhatsApp reply (allowed as they just wrote) with the minutes'
     * placeholders filled — {{minutes.number}}, {{matter.reference}},
     * {{recipient.name}}, {{company.phone}} …
     */
    private function reply(MinutesDelivery $delivery, string $text): bool
    {
        try {
            $minutes = $delivery->minutes;
            $composer = MinutesService::composer($minutes);
            $values = [...$composer->values(), ...Honorific::values($delivery->name, $composer->isArabic())];
            $values = array_map(fn ($value) => trim(html_entity_decode(strip_tags((string) $value))), $values);

            $this->whatsapp->sendText($delivery->address, PlaceholderRenderer::apply($text, $values));

            return true;
        } catch (\Throwable $e) {
            Log::warning('WhatsApp reply not sent', ['delivery' => $delivery->getKey(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Whoever sent the minutes, and those who handle the matter's assistants' matters with them.
     *
     * @return Collection<int, User>
     */
    private function toTell(MinutesDelivery $delivery): Collection
    {
        return collect([$delivery->sent_by ? User::find($delivery->sent_by) : null])
            ->filter()
            ->merge($delivery->minutes?->matter_id ? MatterPeople::administrators([(int) $delivery->minutes->matter_id]) : [])
            ->unique('id')
            ->values();
    }

    /**
     * Whoever sent the minutes hears what was written back.
     */
    private function tellText(MinutesDelivery $delivery, int|string|null $number, ?string $reference, string $text): void
    {
        $users = $this->toTell($delivery);
        if ($users->isEmpty()) {
            return;
        }

        try {
            Notifier::send(
                NotificationType::MINUTES_REPLY,
                $users,
                __(':name replied to minutes (:number) of :matter', ['name' => $delivery->name, 'number' => $number, 'matter' => $reference]),
                '«'.Str::limit($text, 300).'»',
                $this->minutesUrl($delivery),
                fn (Notification $notification) => $notification->info()->icon('heroicon-o-chat-bubble-left-ellipsis')->iconColor('info'),
            );
        } catch (\Throwable $e) {
            Log::info('Minutes reply notification not sent', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The minutes sent to this number that the message answers — or, not
     * answering one, the latest sent to it.
     */
    private function delivery(string $from, ?string $context): ?MinutesDelivery
    {
        $sent = MinutesDelivery::query()->where('channel', MinutesDelivery::WHATSAPP)->where('status', '!=', MinutesDelivery::FAILED);

        if (filled($context) && ($answered = (clone $sent)->where('message_id', $context)->first())) {
            return $answered;
        }

        $phone = WhatsAppService::formatWhatsAppNumber($from);

        return $phone === null ? null : $sent
            ->where('address', $phone)
            ->where('sent_at', '>=', now()->subDays(self::DAYS))
            ->latest('sent_at')
            ->latest('id')
            ->first();
    }

    private function toOneDrive(MinutesDelivery $delivery, string $name, string $data, string $mime): void
    {
        try {
            $url = $this->folders->uploadSignedMinutes($delivery->minutes->matter, $name, $data, $mime);
            $delivery->update(['onedrive_url' => $url ?? $delivery->onedrive_url, 'onedrive_error' => $url ? null : __('The matter has no OneDrive folder.')]);
        } catch (\Throwable $e) {
            $delivery->update(['onedrive_error' => Str::limit($e->getMessage(), 1000)]);
            Log::warning('Signed minutes not put in OneDrive', ['delivery' => $delivery->getKey(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * Thanks them — a plain reply, allowed as they just wrote.
     */
    private function thank(MinutesDelivery $delivery): void
    {
        $text = WhatsAppTemplate::default(WhatsAppTemplate::MINUTES_SIGNATURE)?->acknowledgement;
        if (blank($text)) {
            return;
        }

        $this->reply($delivery, (string) $text);
    }

    /** The matter, on its minutes tab (none when the minutes have no matter). */
    private function minutesUrl(MinutesDelivery $delivery): ?string
    {
        $matterId = $delivery->minutes?->matter_id;

        return $matterId ? MatterResource::getUrl('view', ['record' => $matterId, 'tab' => 'minutes'], panel: 'mms') : null;
    }

    /**
     * Whoever sent the minutes hears that a signed copy came back.
     */
    private function tell(MinutesDelivery $delivery, int|string $number, ?string $reference): void
    {
        $users = $this->toTell($delivery);
        if ($users->isEmpty()) {
            return;
        }

        try {
            Notifier::send(
                NotificationType::MINUTES_REPLY,
                $users,
                __('Signed minutes received'),
                __(':name sent back minutes (:number) of :matter signed.', ['name' => $delivery->name, 'number' => $number, 'matter' => $reference]),
                $this->minutesUrl($delivery),
                fn (Notification $notification) => $notification->success()->icon('heroicon-o-check-circle')->iconColor('success'),
            );
        } catch (\Throwable $e) {
            Log::info('Signed minutes notification not sent', ['error' => $e->getMessage()]);
        }
    }
}
