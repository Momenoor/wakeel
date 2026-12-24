<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** Dirhams for one of a currency, from a day until the next rate (App\Services\Accounting\ExchangeRates). */
class ExchangeRate extends Model
{
    use LogsActivity;

    protected $fillable = [
        'currency',
        'date',
        'rate',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'rate' => 'decimal:8',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll();
    }

    protected static function booted(): void
    {
        static::creating(function (ExchangeRate $rate): void {
            $rate->created_by ??= auth()->id();
        });
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
