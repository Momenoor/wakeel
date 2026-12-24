<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Lines of a bank statement and entries of the books that are the same money. With no line: entries that cancel each other. */
class BankMatch extends Model
{
    protected $fillable = ['bank_statement_id', 'created_by'];

    /** @return BelongsTo<BankStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }

    /** @return BelongsToMany<JournalLine, $this> */
    public function entries(): BelongsToMany
    {
        return $this->belongsToMany(JournalLine::class, 'bank_match_entries');
    }
}
