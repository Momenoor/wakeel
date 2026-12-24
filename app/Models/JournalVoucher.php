<?php

namespace App\Models;

use App\Enums\AttachmentCategory;
use App\Enums\JournalVoucherKind;
use App\Enums\JournalVoucherStatus;
use App\Models\Concerns\HasAttachments;
use App\Models\Contracts\AttachmentOwner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An entry in a company's books: its debits equal to its credits. It moves on only through
 * App\Services\Accounting\JournalVouchers; its lines are changed only while it is a draft, and once posted
 * nothing of it is — whatever the code that tries (booted() here and in JournalLine).
 */
class JournalVoucher extends Model implements AttachmentOwner
{
    use HasAttachments;
    use LogsActivity;

    protected $fillable = [
        'company_id',
        'kind',
        'date',
        'reference',
        'description',
    ];

    protected $attributes = [
        'kind' => 'manual',
        'status' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'kind' => JournalVoucherKind::class,
            'status' => JournalVoucherStatus::class,
            'date' => 'date',
            'year' => 'integer',
            'sequence' => 'integer',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll();
    }

    protected static function booted(): void
    {
        static::creating(function (JournalVoucher $voucher): void {
            $voucher->created_by ??= auth()->id();
        });

        static::updating(function (JournalVoucher $voucher): void {
            $was = JournalVoucherStatus::from($voucher->getRawOriginal('status'));

            if ($was === JournalVoucherStatus::POSTED) {
                throw new RuntimeException(__('A posted voucher cannot be changed. Reverse it instead.'));
            }
            // Approved or awaiting it: the figures seen are the figures posted.
            if ($was !== JournalVoucherStatus::DRAFT && $voucher->isDirty(['company_id', 'kind', 'date', 'reference', 'description'])) {
                throw new RuntimeException(__('Only a draft can be changed. Return the voucher to draft first.'));
            }
        });

        static::deleting(function (JournalVoucher $voucher): void {
            if (! $voucher->isDraft()) {
                throw new RuntimeException(__('Only a draft can be deleted.'));
            }
        });
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('position')->orderBy('id');
    }

    /** The invoice, bill, receipt, payment or VAT return that wrote it; none for a voucher prepared by hand. @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<VatEntry, $this> */
    public function vatEntries(): HasMany
    {
        return $this->hasMany(VatEntry::class);
    }

    /** The voucher it takes back. @return BelongsTo<JournalVoucher, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    /** The voucher that took it back. @return HasOne<JournalVoucher, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function scopePosted(Builder $query): void
    {
        $query->where('status', JournalVoucherStatus::POSTED->value);
    }

    public function isDraft(): bool
    {
        return $this->status === JournalVoucherStatus::DRAFT;
    }

    public function isPosted(): bool
    {
        return $this->status === JournalVoucherStatus::POSTED;
    }

    /** "JV-2027-0001", given when it is posted; before that, that it is a draft. */
    public function number(): string
    {
        return $this->sequence === null
            ? __('Draft').' #'.$this->getKey()
            : sprintf('JV-%d-%04d', $this->year, $this->sequence);
    }

    public function totalDebit(): float
    {
        return round((float) $this->lines->sum('debit'), 2);
    }

    public function totalCredit(): float
    {
        return round((float) $this->lines->sum('credit'), 2);
    }

    /** An amount in whole fils: sums of floats are never compared. */
    public static function fils(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public function attachmentMatterId(): ?int
    {
        return null;
    }

    /** @return list<AttachmentCategory> */
    public function attachmentCategories(): array
    {
        return [AttachmentCategory::GENERAL, AttachmentCategory::TAX_INVOICE, AttachmentCategory::PAYMENT_RECEIPT, AttachmentCategory::BANK_TRANSFER, AttachmentCategory::CHEQUE, AttachmentCategory::CONTRACT, AttachmentCategory::OTHER];
    }

    /** Its papers are seen by whoever may see it, and kept by whoever prepares vouchers — a posted one's too. */
    public function allowsAttachment(User $user, string $ability): bool
    {
        return $ability === 'view' ? $user->can('view', $this) : $user->can('Update:JournalVoucher');
    }
}
