<?php

namespace App\Models;

use App\Enums\BookEntryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** A company's VAT return for a period, as it was filed (App\Services\Accounting\VatReturns). */
class VatReturn extends Model
{
    use LogsActivity;

    protected $fillable = [
        'company_id',
        'starts_on',
        'ends_on',
        'boxes',
        'payable',
        'filed_on',
        'reference',
        'filed_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'filed_on' => 'date',
            'boxes' => 'array',
            'payable' => 'decimal:2',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll();
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /** @return HasMany<VatEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(VatEntry::class);
    }

    /** What was paid of it, a draft too. @return HasMany<MoneyEntry, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(MoneyEntry::class)->where('status', '!=', BookEntryStatus::CANCELLED->value);
    }

    /** @return BelongsTo<JournalVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'journal_voucher_id');
    }
}
