<?php

namespace App\Models\Concerns;

use App\Enums\AttachmentCategory;
use App\Enums\BookEntryStatus;
use App\Models\Company;
use App\Models\JournalVoucher;
use App\Models\Matter;
use App\Models\Party;
use App\Models\User;
use App\Support\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An invoice, bill, receipt or payment: changed only while it is a draft, and in the books by a voucher of its own.
 * It moves on only through its service (App\Services\Accounting), whatever the code that tries.
 */
trait EntersTheBooks
{
    use HasAttachments;
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll();
    }

    protected static function bootEntersTheBooks(): void
    {
        static::creating(function (self $entry): void {
            $entry->created_by ??= auth()->id();
        });

        static::saving(function (self $entry): void {
            $entry->currency = $entry->currencyNow();

            if (! $entry->isForeign()) {
                $entry->rate = 1;
            }
        });

        static::updating(function (self $entry): void {
            if (BookEntryStatus::from($entry->getRawOriginal('status')) === BookEntryStatus::DRAFT) {
                return;
            }
            // Past a draft it only moves on: the figures seen are the figures in the books.
            if ($entry->isDirty([...$entry->getFillable(), 'amount', 'net', 'vat', 'total', 'base_amount', 'base_net', 'base_vat', 'base_total', 'snapshot'])) {
                throw new RuntimeException(__('Only a draft can be changed.'));
            }
        });

        static::deleting(function (self $entry): void {
            if (! $entry->isDraft()) {
                throw new RuntimeException(__('Only a draft can be deleted.'));
            }
        });
    }

    /** What it is in: chosen on it, unless something else decides. */
    protected function currencyNow(): string
    {
        return $this->currency ?: Currency::CODE;
    }

    /** In another currency than the dirham. */
    public function isForeign(): bool
    {
        return $this->currency !== Currency::CODE;
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<Matter, $this> */
    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class)->withTrashed();
    }

    /** Its entry in the ledger. @return BelongsTo<JournalVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'journal_voucher_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function scopePosted(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), BookEntryStatus::POSTED->value);
    }

    public function isDraft(): bool
    {
        return $this->status === BookEntryStatus::DRAFT;
    }

    public function isPosted(): bool
    {
        return $this->status === BookEntryStatus::POSTED;
    }

    public function attachmentMatterId(): ?int
    {
        return $this->matter_id;
    }

    /** @return list<AttachmentCategory> */
    public function attachmentCategories(): array
    {
        return [AttachmentCategory::TAX_INVOICE, AttachmentCategory::PAYMENT_RECEIPT, AttachmentCategory::BANK_TRANSFER, AttachmentCategory::CHEQUE, AttachmentCategory::CONTRACT, AttachmentCategory::GENERAL, AttachmentCategory::OTHER];
    }

    /** Its papers are seen by whoever may see it, and kept by whoever prepares it — once posted too. */
    public function allowsAttachment(User $user, string $ability): bool
    {
        return $ability === 'view' ? $user->can('view', $this) : $user->can('Update:'.class_basename($this));
    }
}
