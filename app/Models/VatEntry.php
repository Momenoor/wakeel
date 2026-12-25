<?php

namespace App\Models;

use App\Enums\VatCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The VAT of a posted invoice, bill, receipt or payment, until it is on a return and as it was on it. Taken back
 * with its voucher by one of the same figures below zero.
 */
class VatEntry extends Model
{
    public const OUTPUT = 'output';

    public const INPUT = 'input';

    protected $fillable = [
        'company_id',
        'journal_voucher_id',
        'date',
        'side',
        'code',
        'net',
        'vat',
        'emirate',
        'party_id',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'code' => VatCode::class,
            'net' => 'decimal:2',
            'vat' => 'decimal:2',
        ];
    }

    /** Whether the return tells its emirate: a standard rated sale. */
    public function byEmirate(): bool
    {
        return $this->side === self::OUTPUT && $this->code === VatCode::STANDARD;
    }

    /** @return BelongsTo<JournalVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'journal_voucher_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
