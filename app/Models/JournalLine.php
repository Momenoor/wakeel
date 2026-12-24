<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/** A line of a voucher: one account debited or credited, for a matter and a party when it is about one. */
class JournalLine extends Model
{
    protected $fillable = [
        'journal_voucher_id',
        'ledger_account_id',
        'matter_id',
        'party_id',
        'description',
        'debit',
        'credit',
        'currency',
        'currency_amount',
        'position',
    ];

    protected $attributes = [
        'debit' => 0,
        'credit' => 0,
    ];

    protected function casts(): array
    {
        return [
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
            'currency_amount' => 'decimal:2',
            'position' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $onlyInDraft = function (JournalLine $line): void {
            // As it is kept, not as some copy in memory has it.
            if (! JournalVoucher::query()->find($line->journal_voucher_id)?->isDraft()) {
                throw new RuntimeException(__('The lines of a voucher are changed only while it is a draft.'));
            }
        };

        static::saving(function (JournalLine $line) use ($onlyInDraft): void {
            $onlyInDraft($line);
            // Left empty on the form: nothing on that side.
            $line->debit = $line->debit ?: 0;
            $line->credit = $line->credit ?: 0;

            // Of an account in another currency, in that currency; on the side of its dirhams, whichever way it was entered.
            if (filled($line->currency_amount)) {
                $line->currency ??= $line->account?->currency;
                $line->currency_amount = abs((float) $line->currency_amount) * ((float) $line->credit > 0 ? -1 : 1);
            }
            if ($line->currency === null) {
                $line->currency_amount = null;
            }
        });
        static::deleting($onlyInDraft);
    }

    /** @return BelongsTo<JournalVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'journal_voucher_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    /** @return BelongsTo<Matter, $this> */
    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class)->withTrashed();
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
