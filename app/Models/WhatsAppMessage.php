<?php

namespace App\Models;

use App\Enums\WhatsAppMessageStatus;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * One WhatsApp message sent about a matter's request: to whom, by whom (none: sent on its own), and what
 * became of it — Meta's webhook says when it was delivered, read, or failed (WhatsAppWebhookController).
 */
#[Fillable('matter_id', 'matter_request_id', 'user_id', 'phone', 'purpose', 'template', 'message_id', 'status', 'error', 'sent_by', 'sent_at', 'delivered_at', 'read_at', 'failed_at')]
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    /** A request made (or sent again), to an admin. */
    public const NEW_REQUEST = 'new_request';

    /** A report sent to a reviewer, with its buttons (ReportReviewWhatsApp). */
    public const REPORT_REVIEW = 'report_review';

    /** The decision on a request, back to the assistant. */
    public const REQUEST_DECISION = 'request_decision';

    public function casts(): array
    {
        return [
            'status' => WhatsAppMessageStatus::class,
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(MatterRequest::class, 'matter_request_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public static function purposeLabel(?string $purpose): string
    {
        return match ($purpose) {
            self::NEW_REQUEST => __('New request'),
            self::REPORT_REVIEW => __('Report for review'),
            self::REQUEST_DECISION => __('Decision'),
            default => (string) $purpose,
        };
    }

    /**
     * A message logged as it is sent: $send sends it and gives Meta's message id. One that fails is logged as
     * failed, with why, and the error goes on to the caller as before (unless $rethrow is false). Whoever is
     * signed in sent it by hand; on the queue nobody is, and it went on its own.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Closure(): string  $send
     */
    public static function track(array $attributes, Closure $send, bool $rethrow = true): self
    {
        $message = self::create([...$attributes, 'status' => WhatsAppMessageStatus::PENDING, 'sent_by' => $attributes['sent_by'] ?? auth()->id()]);

        try {
            $id = $send();
        } catch (Throwable $e) {
            $message->fail($e->getMessage());

            if ($rethrow) {
                throw $e;
            }

            return $message;
        }

        $message->update(['message_id' => $id ?: null, 'status' => WhatsAppMessageStatus::SENT, 'sent_at' => now()]);

        return $message;
    }

    public function fail(string $error, ?Carbon $at = null): void
    {
        $this->update(['status' => WhatsAppMessageStatus::FAILED, 'error' => mb_substr($error, 0, 2000), 'failed_at' => $at ?? now()]);
    }

    /**
     * A status update from Meta's webhook (value.statuses[]): its time noted, and the status moved on — never
     * back, as they may come out of order (read before delivered). Whether it was about a message logged here.
     *
     * @param  array<string, mixed>  $update
     */
    public static function applyStatus(array $update): bool
    {
        $status = WhatsAppMessageStatus::fromMeta($update['status'] ?? null);
        $id = (string) ($update['id'] ?? '');

        if ($status === null || $id === '') {
            return false;
        }

        $messages = self::query()->where('message_id', $id)->get();
        // In the app's time zone, as every date is kept: Carbon reads a Unix time as UTC.
        $at = filled($update['timestamp'] ?? null) ? Carbon::createFromTimestamp((int) $update['timestamp'], config('app.timezone')) : now();

        foreach ($messages as $message) {
            if ($status === WhatsAppMessageStatus::FAILED) {
                $error = collect((array) ($update['errors'] ?? []))
                    ->map(fn ($e): string => trim(($e['code'] ?? '').' '.($e['title'] ?? '').' '.($e['error_data']['details'] ?? $e['message'] ?? '')))
                    ->filter()->implode('; ');
                $message->fail($error ?: __('Not delivered'), $at);

                continue;
            }

            $column = match ($status) {
                WhatsAppMessageStatus::DELIVERED => 'delivered_at',
                WhatsAppMessageStatus::READ => 'read_at',
                default => 'sent_at',
            };
            $changes = [$column => $message->{$column} ?? $at];

            // Read means delivered too, when Meta's "delivered" was missed.
            if ($status === WhatsAppMessageStatus::READ && $message->delivered_at === null) {
                $changes['delivered_at'] = $at;
            }

            if ($message->status !== WhatsAppMessageStatus::FAILED && $status->rank() > $message->status->rank()) {
                $changes['status'] = $status;
            }

            $message->update($changes);
        }

        return $messages->isNotEmpty();
    }
}
