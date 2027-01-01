<?php

namespace App\Models;

use App\Enums\VatCode;
use App\Models\Concerns\IsBookLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of an invoice or a bill: what was sold or bought, the account it goes to and its VAT. */
class TradeDocumentLine extends Model
{
    use IsBookLine;

    protected $fillable = [
        'trade_document_id',
        'ledger_account_id',
        'trade_item_id',
        'matter_id',
        'fee_id',
        'description',
        'quantity',
        'unit_price',
        'net',
        'vat_code',
        'vat',
        'vat_recoverable',
        'position',
    ];

    protected $attributes = [
        'quantity' => 1,
        'vat_code' => 'standard',
        'vat' => 0,
        'vat_recoverable' => true,
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'net' => 'decimal:2',
            'vat_code' => VatCode::class,
            'vat' => 'decimal:2',
            'vat_recoverable' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (TradeDocumentLine $line): void {
            $line->net = round((float) $line->quantity * (float) $line->unit_price, 2);
            $line->vat = $line->vat_code->hasVat() ? ($line->vat ?: 0) : 0;
        });
    }

    /** @return BelongsTo<TradeDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(TradeDocument::class, 'trade_document_id');
    }

    /** What was chosen to fill it with. @return BelongsTo<TradeItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(TradeItem::class, 'trade_item_id');
    }

    /** @return BelongsTo<Fee, $this> */
    public function fee(): BelongsTo
    {
        return $this->belongsTo(Fee::class);
    }

    protected static function headOf(): array
    {
        return [TradeDocument::class, 'trade_document_id'];
    }
}
