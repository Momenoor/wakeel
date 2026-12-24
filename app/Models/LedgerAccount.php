<?php

namespace App\Models;

use App\Enums\CashFlowClass;
use App\Enums\LedgerAccountType;
use App\Support\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An account of the chart, which the office's companies share. A group only heads others; entries go to the
 * accounts under it. One with a system_key is posted to by Wakeel itself: renamed freely, never deleted.
 */
class LedgerAccount extends Model
{
    use LogsActivity;

    /** What each partner has with the office — their office shares credited to it; every entry names the partner. */
    public const PARTNER_CURRENT = 'partner_current';

    /** Where the income and expenses of the years gone by are counted (LedgerReports). */
    public const RETAINED_EARNINGS = 'retained_earnings';

    protected $fillable = [
        'code',
        'name',
        'name_ar',
        'type',
        'parent_id',
        'is_group',
        'needs_party',
        'holds_money',
        'cash_flow',
        'currency',
        'is_active',
        'notes',
    ];

    protected $attributes = [
        'is_group' => false,
        'needs_party' => false,
        'holds_money' => false,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'type' => LedgerAccountType::class,
            'is_group' => 'boolean',
            'needs_party' => 'boolean',
            'holds_money' => 'boolean',
            'cash_flow' => CashFlowClass::class,
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll();
    }

    protected static function booted(): void
    {
        static::saving(function (LedgerAccount $account): void {
            $parent = $account->parent_id ? self::query()->find($account->parent_id) : null;

            if ($parent !== null) {
                if (! $parent->is_group) {
                    throw new RuntimeException(__('An account can only be placed under a group.'));
                }
                if ($account->exists && in_array((int) $parent->getKey(), $account->withDescendantIds(), true)) {
                    throw new RuntimeException(__('An account cannot be placed under itself.'));
                }
                // An account is what its group is.
                $account->type = $parent->type;
            }

            // Only money is kept in another currency; a dirham account is written as none.
            $account->currency = $account->holds_money && $account->currency !== Currency::CODE ? ($account->currency ?: null) : null;

            if (! $account->exists) {
                return;
            }

            if ($account->isDirty('type') && ($account->system_key !== null || $account->isUsed() || $account->children()->exists())) {
                throw new RuntimeException(__('The type of an account in use cannot be changed.'));
            }
            if ($account->isDirty('currency') && $account->isUsed()) {
                throw new RuntimeException(__('The currency of an account in use cannot be changed.'));
            }
            if ($account->isDirty('is_group') && ($account->system_key !== null || $account->isUsed() || $account->children()->exists())) {
                throw new RuntimeException(__('An account in use cannot become a group, nor a group in use an account.'));
            }
        });

        static::deleting(function (LedgerAccount $account): void {
            if ($reason = $account->deletionBlockedReason()) {
                throw new RuntimeException($reason);
            }
        });
    }

    /** Why it cannot be deleted; null when it can. */
    public function deletionBlockedReason(): ?string
    {
        return match (true) {
            $this->system_key !== null => __('Wakeel posts to this account by itself: it cannot be deleted.'),
            $this->children()->exists() => __('This group still has accounts under it.'),
            $this->isUsed() => __('This account has entries. Make it inactive instead.'),
            default => null,
        };
    }

    public function isUsed(): bool
    {
        return $this->lines()->exists();
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<LedgerAccount, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /** The accounts entries can go to. */
    public function scopePostable(Builder $query): void
    {
        $query->where('is_group', false)->where('is_active', true);
    }

    /** The bank accounts, the cash box …: where money is received and paid from. */
    public function scopeHoldingMoney(Builder $query): void
    {
        $query->postable()->where('holds_money', true);
    }

    /**
     * Itself and every account under it, however deep.
     *
     * @return list<int>
     */
    public function withDescendantIds(): array
    {
        $ids = $level = [(int) $this->getKey()];

        while ($level !== []) {
            $level = self::query()->whereIn('parent_id', $level)->whereNotIn('id', $ids)->pluck('id')->map(intval(...))->all();
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    public static function system(string $key): self
    {
        return self::query()->where('system_key', $key)->firstOrFail();
    }

    /** Its name in the user's language. */
    public function displayName(): string
    {
        return app()->getLocale() === 'ar' && filled($this->name_ar) ? (string) $this->name_ar : (string) $this->name;
    }

    /** What it is kept in. */
    public function currencyCode(): string
    {
        return $this->currency ?: Currency::CODE;
    }

    /** "1110 — Cash on hand"; one in another currency, "1121 — Dollar account (USD)". */
    public function label(): string
    {
        return $this->code.' — '.$this->displayName().($this->currency ? ' ('.$this->currency.')' : '');
    }

    /**
     * Accounts to choose from, in the order of their codes: id => label.
     *
     * @param  Builder<LedgerAccount>|null  $query
     * @return array<int, string>
     */
    public static function options(?Builder $query = null): array
    {
        return ($query ?? self::query())->orderBy('code')->get()
            ->mapWithKeys(fn (self $account): array => [$account->getKey() => $account->label()])
            ->all();
    }
}
