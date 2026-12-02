<?php

namespace App\Models;

use App\Enums\AttachmentCategory;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\Concerns\AnnouncesChanges;
use App\Models\Concerns\HasAttachments;
use App\Models\Contracts\AttachmentOwner;
use App\Support\RequestMemo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class MatterRequest extends Model implements AttachmentOwner
{
    use AnnouncesChanges;
    use HasAttachments;
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll();
    }

    protected $fillable = [
        'matter_id',
        'request_by',
        'type',
        'status',
        'comment',
        'approved_by',
        'approved_at',
        'approved_comment',
        'email_action',
        'extra',
    ];

    protected $casts = [
        'extra' => 'array',
        'approved_at' => 'datetime',
        'type' => RequestType::class,
        'status' => RequestStatus::class,
    ];

    protected static function booted(): void
    {
        // The types a matter can be asked for now (CreateRequestAction) read again.
        static::saved(fn () => RequestMemo::forget('matter-request-types.'));
        static::deleted(fn () => RequestMemo::forget('matter-request-types.'));

        static::deleting(function (MatterRequest $request) {
            // The review it was (a Review Report) and each time a reviewer asked for changes to it.
            $counted = ($request->type == RequestType::REVIEW_REPORT ? 1 : 0) + (int) ($request->extra['modifications'] ?? 0);
            if ($counted > 0 && $request->matter->review_count > 0) {
                $request->matter->update(['review_count' => max(0, $request->matter->review_count - $counted)]);
            }
            // Read again (a loaded relation may miss the latest files) and gone for good, file too.
            $request->attachments()->withTrashed()->get()->each->forceDelete();
        });
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function requestBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'request_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** The WhatsApp messages sent about it, and what became of each. */
    public function whatsappMessages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class);
    }

    /** Its files, however they were attached (the owner is the request; older ones were backfilled with it). */
    public function attachments(): MorphMany
    {
        return $this->ownedAttachments();
    }

    /** In extra: the id of its last file before the decision's own were added (BaseRequestService::storeDecisionFiles()). */
    public const DECISION_FILES_FROM = 'decision_files_from';

    /**
     * The files that came with the decision — attached when it was decided here, or sent by the reviewer on
     * WhatsApp — not the request's own: shown apart on its page, and returned to the assistant with the decision.
     * None while it is pending (sent again after changes), or for one decided before they were told apart.
     *
     * @return Collection<int, Attachment>
     */
    public function decisionAttachments(): Collection
    {
        $from = $this->extra[self::DECISION_FILES_FROM] ?? null;

        if ($from === null || in_array($this->status, [RequestStatus::PENDING, RequestStatus::DISPUTED], true)) {
            return new Collection;
        }

        return $this->attachments->filter(fn (Attachment $file): bool => $file->getKey() > (int) $from)->values();
    }

    public function attachmentMatterId(): ?int
    {
        return $this->matter_id;
    }

    /** @return list<AttachmentCategory> */
    public function attachmentCategories(): array
    {
        return [AttachmentCategory::REQUEST, AttachmentCategory::GENERAL];
    }
}
