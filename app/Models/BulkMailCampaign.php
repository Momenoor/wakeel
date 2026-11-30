<?php

namespace App\Models;

use App\Enums\BulkMailCampaignStatus;
use App\Services\MMS\BulkMailPlaceholders;
use App\Services\MMS\BulkMailService;
use App\Services\MMS\SenderMailer;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Support\RichHtml;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class BulkMailCampaign extends Model
{
    use HasUlids, SoftDeletes;

    protected $fillable = [
        'name',
        'subject',
        'body',
        'from_sender_key',
        'matter_id',
        'first_mail',
        'cc_emails',
        'bcc_emails',
        'has_attachment',
        'attachment_path',
        'attachment_names',
        'attachment_disk',
        'daily_send_limit',
        'scheduled_at',
        'status',
        'paused_reason',
        'placeholders',
        'total_recipients',
        'sent_count',
        'failed_count',
        'created_by',
    ];

    protected $casts = [
        'cc_emails' => 'array',
        'bcc_emails' => 'array',
        'placeholders' => 'array',
        'attachment_path' => 'array',
        'attachment_names' => 'array',
        'has_attachment' => 'boolean',
        'first_mail' => 'boolean',
        'scheduled_at' => 'datetime',
        'status' => BulkMailCampaignStatus::class,
    ];

    /** Why the system paused it itself (paused_reason): its mailbox was deactivated or deleted (SendBulkMailBatch). */
    public const MAILBOX_UNAVAILABLE = 'mailbox_unavailable';

    protected static function booted(): void
    {
        // Started again, or its status set by hand: why it was paused no longer holds.
        static::saving(function (self $campaign): void {
            if ($campaign->status !== BulkMailCampaignStatus::Paused) {
                $campaign->paused_reason = null;
            }
        });
    }

    /** Why the system paused it, in words — null when a person paused it, or it is not paused. */
    public function pausedReasonLabel(): ?string
    {
        // The whole list, then the reason: a key put together here is one no check of the translations can see.
        return filled($this->paused_reason) ? (__('bulk_mail.paused_reasons')[$this->paused_reason] ?? (string) $this->paused_reason) : null;
    }

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(BulkMailRecipient::class, 'campaign_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(BulkMailLog::class, 'campaign_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function senderConfig(): Attribute
    {
        return new Attribute(
            // The sender (Mail senders) it goes from.
            get: fn () => filled($this->from_sender_key) ? (SenderMailer::all()[$this->from_sender_key] ?? null) : null
        );
    }

    public function getRemainingDailyLimit(): int
    {
        $sentToday = $this->recipients()
            ->where('status', 'sent')
            ->whereDate('sent_at', now()->toDateString())
            ->count();

        return max(0, $this->daily_send_limit - $sentToday);
    }

    /**
     * The matter this campaign is about — its details fill the {{matter.*}}
     * placeholders. Null for a general mailing.
     */
    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function renderBody(BulkMailRecipient $recipient, array $recipientPlaceholders = []): string
    {
        // Sent by hand and brought in: exactly what this recipient got
        // (signature included), not the template.
        if (filled($recipient->sent_body)) {
            return (string) $recipient->sent_body;
        }

        $body = PlaceholderRenderer::apply(
            PlaceholderRenderer::normalizeMergeTags((string) $this->body),
            [...BulkMailPlaceholders::for($this, $recipient), ...$recipientPlaceholders],
            escape: true,
        );

        // Outlook knows no start or end: the editor's alignment as left/right,
        // the way the email reads (right to left with any Arabic in it, as
        // BulkMailMessage lays it out).
        $body = RichHtml::forOutput($body, BulkMailService::containsArabic($body));

        return SenderMailer::withSignature($body, $this->sender_config ?: null, '<br><br>');
    }

    /**
     * The attachments a recipient gets (paths on the public disk) — the
     * campaign's, when it has them switched on.
     *
     * @return list<string>
     */
    public function attachmentsFor(BulkMailRecipient $recipient): array
    {
        if (! $this->has_attachment || empty($this->attachment_path)) {
            return [];
        }

        $paths = is_array($this->attachment_path) ? $this->attachment_path : (json_decode((string) $this->attachment_path, true) ?? []);

        return array_values(array_filter($paths));
    }

    /** A file's name as it was uploaded (attachment_names) — else as it is kept (an imported one keeps its own). */
    public function attachmentName(string $path): string
    {
        $name = ((array) ($this->attachment_names ?? []))[$path] ?? null;

        return filled($name) ? (string) $name : basename($path);
    }

    /**
     * The files a recipient gets, by their own names and sizes — as the email's PDF lists them.
     *
     * @return list<array{name: string, size: ?int}>
     */
    public function attachmentFilesFor(BulkMailRecipient $recipient): array
    {
        $disk = Storage::disk('public');

        return array_map(fn (string $path): array => [
            'name' => $this->attachmentName($path),
            'size' => $disk->exists($path) ? $disk->size($path) : null,
        ], $this->attachmentsFor($recipient));
    }

    public function renderSubject(BulkMailRecipient $recipient, array $recipientPlaceholders = []): string
    {
        if (filled($recipient->sent_subject)) {
            return (string) $recipient->sent_subject;
        }

        return PlaceholderRenderer::apply(
            (string) $this->subject,
            [...BulkMailPlaceholders::for($this, $recipient), ...$recipientPlaceholders],
        );
    }
}
