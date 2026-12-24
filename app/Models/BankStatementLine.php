<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One movement as the bank shows it: money in above zero, out below. */
class BankStatementLine extends Model
{
    protected $fillable = [
        'bank_statement_id',
        'date',
        'description',
        'reference',
        'amount',
        'matter_id',
        'from_before',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'decimal:2',
            'from_before' => 'boolean',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<BankStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    /** The matter it is of, as whoever keeps the books said. @return BelongsTo<Matter, $this> */
    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class)->withTrashed();
    }

    /** The entries of the books it is. @return BelongsTo<BankMatch, $this> */
    public function match(): BelongsTo
    {
        return $this->belongsTo(BankMatch::class, 'bank_match_id');
    }

    /** Nothing in the books was found for it yet. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('bank_match_id')->where('from_before', false);
    }

    public function isOpen(): bool
    {
        return $this->bank_match_id === null && ! $this->from_before;
    }
}
