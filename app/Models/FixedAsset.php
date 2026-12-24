<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** Something the office owns and uses for years: its cost is spread evenly over them (App\Services\Accounting\FixedAssets). */
class FixedAsset extends Model
{
    use LogsActivity;

    protected $fillable = [
        'company_id',
        'ledger_account_id',
        'accumulated_account_id',
        'expense_account_id',
        'party_id',
        'journal_line_id',
        'name',
        'serial_number',
        'bought_on',
        'in_service_on',
        'cost',
        'residual',
        'life_months',
        'opening_depreciation',
        'notes',
    ];

    protected $attributes = [
        'residual' => 0,
        'opening_depreciation' => 0,
    ];

    protected function casts(): array
    {
        return [
            'bought_on' => 'date',
            'in_service_on' => 'date',
            'disposed_on' => 'date',
            'cost' => 'decimal:2',
            'residual' => 'decimal:2',
            'opening_depreciation' => 'decimal:2',
            'life_months' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected static function booted(): void
    {
        static::creating(function (FixedAsset $asset): void {
            $asset->created_by ??= auth()->id();
        });
        static::saving(function (FixedAsset $asset): void {
            $asset->residual ??= 0;
            $asset->opening_depreciation ??= 0;

            if ((float) $asset->residual + (float) $asset->opening_depreciation > (float) $asset->cost) {
                throw new RuntimeException(__('What it is worth at the end and what is depreciated already are more than it cost.'));
            }
            if ($asset->exists && $asset->getOriginal('disposed_on') !== null && $asset->isDirty('disposed_on') === false) {
                throw new RuntimeException(__('This asset is out of the books: it no longer changes.'));
            }
            if ($asset->exists && $asset->isDirty(['company_id', 'ledger_account_id', 'accumulated_account_id', 'expense_account_id', 'opening_depreciation']) && $asset->depreciations()->exists()) {
                throw new RuntimeException(__('Its depreciation is in the books: its accounts and what was depreciated before them no longer change.'));
            }
        });
        static::deleting(function (FixedAsset $asset): void {
            if ($asset->disposed_on !== null || $asset->depreciations()->exists()) {
                throw new RuntimeException(__('Its depreciation is in the books: dispose of it instead.'));
            }
        });
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<JournalLine, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(JournalLine::class, 'journal_line_id');
    }

    /** @return HasMany<FixedAssetDepreciation, $this> */
    public function depreciations(): HasMany
    {
        return $this->hasMany(FixedAssetDepreciation::class);
    }

    /** @return BelongsTo<JournalVoucher, $this> */
    public function disposalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'disposal_voucher_id');
    }

    /** "FA-0012". */
    public function number(): string
    {
        return sprintf('FA-%04d', $this->getKey());
    }

    public function accumulatedAccountId(): int
    {
        return (int) ($this->accumulated_account_id ?? LedgerAccount::system('accumulated_depreciation')->getKey());
    }

    public function expenseAccountId(): int
    {
        return (int) ($this->expense_account_id ?? LedgerAccount::system('depreciation')->getKey());
    }

    /** Depreciated so far, before the books and in them; 'recorded' is loaded with a list (withSum). */
    public function accumulated(): float
    {
        return round((float) $this->opening_depreciation + (float) ($this->getAttribute('recorded') ?? $this->depreciations()->sum('amount')), 2);
    }

    /** What it still counts for in the books. */
    public function bookValue(): float
    {
        return $this->disposed_on !== null ? 0.0 : round((float) $this->cost - $this->accumulated(), 2);
    }

    /**
     * What is to be depreciated in the books until a month's end: evenly over the months of its life; one that had
     * started before the books, what was left of it over the months left.
     */
    public function scheduledUntil(Carbon $month, Carbon $booksStart): float
    {
        $service = $this->in_service_on->copy()->startOfMonth();
        $from = $booksStart->copy()->startOfMonth()->max($service);
        $left = max(1, (int) $this->life_months - (int) $service->diffInMonths($from));
        $passed = (int) $from->diffInMonths($month->copy()->startOfMonth(), false) + 1;
        $all = (float) $this->cost - (float) $this->residual - (float) $this->opening_depreciation;

        return $passed <= 0 ? 0.0 : round($all * min($passed, $left) / $left, 2);
    }
}
