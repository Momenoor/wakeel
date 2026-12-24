<?php

namespace App\Models\Concerns;

use App\Enums\VatCode;
use App\Models\LedgerAccount;
use App\Models\Matter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/** A line of an invoice, bill, receipt or payment: changed only while what it is on is a draft. */
trait IsBookLine
{
    /** @return array{class-string<Model>, string} what it is a line of, and by which column */
    abstract protected static function headOf(): array;

    protected static function bootIsBookLine(): void
    {
        $onlyInDraft = function (self $line): void {
            [$model, $key] = static::headOf();

            // As it is kept, not as some copy in memory has it.
            if (! $model::query()->find($line->getAttribute($key))?->isDraft()) {
                throw new RuntimeException(__('Only a draft can be changed.'));
            }
        };

        static::saving($onlyInDraft);
        static::deleting($onlyInDraft);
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

    /** What it adds to what is paid: under the reverse charge the VAT is not the supplier's to collect. */
    public function total(): float
    {
        return round((float) $this->net + ($this->vat_code === VatCode::REVERSE_CHARGE ? 0.0 : (float) $this->vat), 2);
    }
}
