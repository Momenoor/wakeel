<?php

namespace App\Models;

use App\Enums\BookEntryStatus;
use App\Enums\MoneyEntryKind;
use App\Enums\MoneyMethod;
use App\Models\Concerns\EntersTheBooks;
use App\Models\Contracts\AttachmentOwner;
use App\Support\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money received or paid (App\Services\Accounting\MoneyEntries): what it settles — invoices, bills — and what goes
 * straight to an account, each a line. A payment is approved by a manager before it is posted.
 */
class MoneyEntry extends Model implements AttachmentOwner
{
    use EntersTheBooks;

    protected $fillable = [
        'company_id',
        'kind',
        'party_id',
        'matter_id',
        'ledger_account_id',
        'method',
        'date',
        'reference',
        'description',
        'currency',
        'rate',
        'vat_return_id',
    ];

    protected $attributes = [
        'status' => 'draft',
        'method' => 'transfer',
        'amount' => 0,
        'currency' => 'AED',
        'rate' => 1,
        'base_amount' => 0,
    ];

    protected function casts(): array
    {
        return [
            'kind' => MoneyEntryKind::class,
            'status' => BookEntryStatus::class,
            'method' => MoneyMethod::class,
            'date' => 'date',
            'amount' => 'decimal:2',
            'rate' => 'decimal:8',
            'base_amount' => 'decimal:2',
            'year' => 'integer',
            'sequence' => 'integer',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    /** That of the bank account it moves in; of the invoice, when no money moves (MoneyEntries::settle()). */
    protected function currencyNow(): string
    {
        return $this->isDraft() && $this->ledger_account_id !== null
            ? $this->account()->value('currency') ?? Currency::CODE
            : $this->currency;
    }

    /** @return HasMany<MoneyLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(MoneyLine::class)->orderBy('position')->orderBy('id');
    }

    /** The bank or cash account. @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** "RV-2027-0001" or "PV-2027-0001", given when it is posted. */
    public function displayNumber(): string
    {
        return $this->sequence === null
            ? __('Draft').' #'.$this->getKey()
            : sprintf('%s-%d-%04d', $this->kind->prefix(), $this->year, $this->sequence);
    }
}
