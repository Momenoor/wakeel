<?php

namespace App\Models;

use App\Support\PartyNames;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Court extends Model
{
    use HasFactory;
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll();
    }

    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'emirate',
        'is_invoiced',
        'party_id',
    ];

    protected $attributes = [
        'is_invoiced' => true,
    ];

    protected function casts(): array
    {
        return ['is_invoiced' => 'boolean'];
    }

    /**
     * @return HasMany<Matter, $this>
     */
    public function matters(): HasMany
    {
        return $this->hasMany(Matter::class);
    }

    /** The customer it is in the accounting. @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** Whom its matters' fees are invoiced to: the customer of its name, made the first time; null when it is not invoiced. */
    public function customer(): ?Party
    {
        if (! $this->is_invoiced) {
            return null;
        }
        if ($this->party !== null) {
            return $this->party;
        }

        $party = Party::query()->whereNull('parent_id')->where('name_key', PartyNames::key($this->name))->orderBy('id')->first()
            ?? Party::create(['name' => $this->name, 'address' => $this->address, 'role' => ['role' => ['customer']]]);

        // A party there already by the name becomes a customer too.
        if (! in_array('customer', $party->role['role'] ?? [], true)) {
            $party->update(['role' => [...$party->role, 'role' => [...($party->role['role'] ?? []), 'customer']]]);
        }
        $this->party()->associate($party)->save();

        return $party;
    }
}
