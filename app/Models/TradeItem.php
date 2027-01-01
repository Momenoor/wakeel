<?php

namespace App\Models;

use App\Enums\VatCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** What the office sells, or buys: chosen on a line of an invoice or a bill, it fills the line's account, description, VAT and price. */
class TradeItem extends Model
{
    use LogsActivity;

    protected $fillable = [
        'is_sale',
        'name',
        'description',
        'ledger_account_id',
        'vat_code',
        'vat_recoverable',
        'unit_price',
        'is_active',
    ];

    protected $attributes = [
        'vat_recoverable' => true,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_sale' => 'boolean',
            'vat_code' => VatCode::class,
            'vat_recoverable' => 'boolean',
            'unit_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll();
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    /** @param Builder<TradeItem> $query */
    public function scopeOfSide(Builder $query, bool $sale): void
    {
        $query->where('is_sale', $sale);
    }

    /** What a line of it starts with. */
    public function lineDescription(): string
    {
        return filled($this->description) ? (string) $this->description : (string) $this->name;
    }

    /** Those to choose from, and the one chosen already, in use or not: id => name. @return array<int, string> */
    public static function options(bool $sale, mixed $chosen = null): array
    {
        return self::query()->ofSide($sale)
            ->where(fn (Builder $query) => $query->where('is_active', true)->orWhere('id', $chosen))
            ->orderBy('name')->pluck('name', 'id')->all();
    }
}
