<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesChanges;
use App\Services\MMS\MatterOneDriveFolders;
use App\Support\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class MatterParty extends Model
{
    use AnnouncesChanges;
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll();
    }

    protected $table = 'matter_party';

    protected $fillable = [
        'id',
        'matter_id',
        'party_id',
        'parent_id',
        'assists_party_id',
        'type',
        'role',
        'commission_percentage',
        'marketing_rate',
        'marketing_fixed',
    ];

    protected $casts = [
        'commission_percentage' => 'decimal:2',
        'marketing_rate' => 'decimal:2',
        'marketing_fixed' => 'decimal:2',
    ];

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = false;

    protected static function booted(): void
    {
        static::deleting(function (MatterParty $matterParty) {
            $matterParty->representatives()->delete();
        });

        // What Matter::isOwnedBy() and isAdministeredBy() remembered for the request is stale once a row changes.
        static::saved(fn () => RequestMemo::forget('matter-parties.'));
        static::deleted(fn () => RequestMemo::forget('matter-parties.'));

        // A newly assigned assistant gets the matter's folder in their
        // OneDrive. Only on creation: changing who is on an existing row
        // leaves folders as they are.
        static::created(fn (MatterParty $matterParty) => MatterOneDriveFolders::queueFor($matterParty));

        static::creating(function (MatterParty $matterParty) {
            if (! $matterParty->matter_id && $matterParty->parent_id) {
                $parent = MatterParty::find($matterParty->parent_id);
                if ($parent) {
                    $matterParty->matter_id = $parent->matter_id;
                }
            }
        });
    }

    /**
     * The matter this row belongs to.
     */
    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    public function matter_fees(): HasMany
    {
        return $this->hasMany(Fee::class, 'matter_id', 'matter_id');
    }

    public function matter_allocations(): HasMany
    {
        return $this->hasMany(Allocation::class, 'matter_id', 'matter_id');
    }

    /**
     * The party this row points to.
     */
    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    /**
     * The parent matter party record (the plaintiff/defendant this representative acts for).
     * parent_id → matter_party.id
     */
    public function parentMatterParty(): BelongsTo
    {
        return $this->belongsTo(MatterParty::class, 'parent_id', 'id');
    }

    /**
     * Representatives of this party in the same matter.
     *
     * Finds matter_party rows where:
     *   parent_id = this.id  → refers back to this row
     *   role      = 'representative'
     *
     * Used by the nested Filament Repeater.
     */
    public function representatives(): HasMany
    {
        return $this->hasMany(MatterParty::class, 'parent_id', 'id')
            ->where('role', 'representative');
    }

    /**
     * The external expert (their party) an external assistant assists on this matter.
     *
     * @return BelongsTo<Party, $this>
     */
    public function assists(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'assists_party_id');
    }

    public function matter_assistants(): HasMany
    {
        return $this->hasMany(MatterParty::class, 'matter_id', 'matter_id')
            ->where('role', 'expert')
            ->where('type', 'assistant');
    }

    public function experts(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id')->whereJsonContains('role', ['role' => 'expert', 'type' => 'certified']);
    }
}
