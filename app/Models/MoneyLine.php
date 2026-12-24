<?php

namespace App\Models;

use App\Enums\VatCode;
use App\Models\Concerns\IsBookLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a receipt or a payment: an invoice or a bill it settles, or an account it goes straight to — with its
 * VAT, when it had no invoice. Below zero, it is taken off the money: a penalty the court kept back.
 */
class MoneyLine extends Model
{
    use IsBookLine;

    protected $fillable = [
        'money_entry_id',
        'trade_document_id',
        'ledger_account_id',
        'party_id',
        'matter_id',
        'fee_id',
        'allocation_id',
        'allocation_amount',
        'description',
        'net',
        'counter_amount',
        'vat_code',
        'vat',
        'vat_recoverable',
        'position',
    ];

    protected $attributes = [
        'vat_code' => 'out_of_scope',
        'vat' => 0,
        'vat_recoverable' => true,
    ];

    protected function casts(): array
    {
        return [
            'net' => 'decimal:2',
            'counter_amount' => 'decimal:2',
            'base_settled' => 'decimal:2',
            'vat_code' => VatCode::class,
            'vat' => 'decimal:2',
            'vat_recoverable' => 'boolean',
            'allocation_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (MoneyLine $line): void {
            if ($line->trade_document_id !== null) {
                // The VAT was on the invoice.
                $line->ledger_account_id = null;
                $line->vat_code = VatCode::OUT_OF_SCOPE;
            }
            $line->vat = $line->vat_code->hasVat() ? ($line->vat ?: 0) : 0;
        });
    }

    /** @return BelongsTo<MoneyEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(MoneyEntry::class, 'money_entry_id');
    }

    /** @return BelongsTo<TradeDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(TradeDocument::class, 'trade_document_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** What it settles of its invoice or bill, in that one's currency. */
    public function settled(): float
    {
        return (float) ($this->counter_amount ?? $this->net);
    }

    protected static function headOf(): array
    {
        return [MoneyEntry::class, 'money_entry_id'];
    }
}
