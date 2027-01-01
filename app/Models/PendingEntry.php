<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A row of the approval and posting lists: an invoice, bill, receipt, payment or journal voucher, whichever it is,
 * read with the others in one list (Services\Accounting\PendingEntries). It has no table and is never saved.
 *
 * @property string $id "document-12", "money-3" or "voucher-7"
 * @property string $type a kind of TradeDocumentKind or MoneyEntryKind, or "voucher"
 * @property int $source_id
 */
class PendingEntry extends Model
{
    protected $table = 'pending_entries';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:2', 'base_amount' => 'decimal:2', 'source_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(fn () => throw new LogicException('A pending entry is changed through the document it stands for.'));
        static::deleting(fn () => throw new LogicException('A pending entry is deleted through the document it stands for.'));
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

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** What it stands for, as it is now; null once deleted. */
    public function entry(): TradeDocument|MoneyEntry|JournalVoucher|null
    {
        return match (strtok((string) $this->id, '-')) {
            'document' => TradeDocument::query()->find($this->source_id),
            'money' => MoneyEntry::query()->find($this->source_id),
            default => JournalVoucher::query()->find($this->source_id),
        };
    }

    public function displayNumber(): string
    {
        return filled($this->number) ? (string) $this->number : __('Draft').' #'.$this->source_id;
    }
}
