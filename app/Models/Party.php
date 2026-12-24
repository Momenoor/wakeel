<?php

namespace App\Models;

use App\Services\Translation\EnglishNames;
use App\Services\WhatsAppService;
use App\Support\Addresses;
use App\Support\PartyNames;
use App\Support\RequestMemo;
use App\Support\Sql;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Party extends Model
{
    /**
     * A party by its id, read once a request — a form's every row asks for its own (its name, its phone and email)
     * on each redraw, several times a row.
     */
    public static function remembered(mixed $id): ?static
    {
        return blank($id) ? null : RequestMemo::remember('party_'.$id, fn (): ?static => static::query()->find($id));
    }

    /**
     * A matter's parties, loaded with it already (its parties and their representatives): remembered, so the edit
     * form's rows find theirs here rather than one by one.
     */
    public static function rememberLoaded(Matter $matter): void
    {
        if (! $matter->relationLoaded('matterParties')) {
            return;
        }

        foreach ($matter->matterParties as $row) {
            foreach ([$row->relationLoaded('party') ? $row->party : null, ...($row->relationLoaded('representatives') ? $row->representatives->map(fn (MatterParty $rep): ?Party => $rep->relationLoaded('party') ? $rep->party : null)->all() : [])] as $party) {
                if ($party instanceof Party) {
                    RequestMemo::remember('party_'.$party->getKey(), fn (): Party => $party);
                }
            }
        }
    }

    /** A party's name by its id, read once a request (remembered()). */
    public static function rememberedName(mixed $id): ?string
    {
        return static::remembered($id)?->name;
    }

    use HasFactory;
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll();
    }

    protected $fillable = [
        'name',
        'legal_name',
        'trn',
        'e_invoice',
        'name_en',
        'title',
        'entity_kind',
        'phone',
        'fax',
        'address',
        'email',
        'role',
        'extra',
        'parent_id',
        'user_id',
        'old_id',
        'onedrive_email',
        'onedrive_path',
        'onedrive_finished_path',
    ];

    /** Saved without its name in English: given one once the answer has gone back, when Claude is set. */
    protected static function booted(): void
    {
        static::saved(fn (Party $party) => EnglishNames::later($party));
    }

    /**
     * Kept tidy (no stray spaces or tabs), with its key for finding a duplicate (PartyNames): however it is set,
     * an import's quiet save too.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): array => [
                'name' => $value === null ? null : PartyNames::tidy($value),
                'name_key' => $value === null ? null : PartyNames::key($value),
            ],
        );
    }

    /**
     * The parties there already that are likely this one: the same name however typed (PartyNames::key()), or
     * one a letter or two apart (a misspelling) — among those at the same level (under the same entity, or under
     * none). The same name first.
     *
     * @return Collection<int, Party>
     */
    public static function likelyDuplicates(?string $name, mixed $exceptId = null, mixed $parentId = null): Collection
    {
        $key = PartyNames::key($name);

        if ($key === '') {
            return new Collection;
        }

        $scope = static::query()
            ->when(filled($exceptId), fn (Builder $q) => $q->whereKeyNot($exceptId))
            ->when(filled($parentId), fn (Builder $q) => $q->where('parent_id', $parentId), fn (Builder $q) => $q->whereNull('parent_id'));
        $ids = $scope
            ->whereNotNull('name_key')
            ->pluck('name_key', 'id')
            ->filter(fn (?string $other): bool => PartyNames::close($key, (string) $other))
            ->sortBy(fn (?string $other): int => $other === $key ? 0 : 1)
            ->keys();

        return $ids->isEmpty() ? new Collection : static::query()->findMany($ids->all())->sortBy(fn (Party $p): int => $ids->search($p->getKey()))->values();
    }

    protected $casts = [
        'role' => 'array', // This tells Laravel to JSON encode/decode automatically
        'extra' => 'array',
        'e_invoice' => 'array',
        'phone' => 'array',
        'email' => 'array',
    ];

    protected function role(): Attribute
    {
        return Attribute::make(get: fn ($value): array => self::roleForForm($value));
    }

    /**
     * Its roles as the form holds them ({role: [...], type: [...], field}), from the list of objects kept.
     *
     * @return array{role: list<string>, type: list<string>, field: ?string}|array<string, mixed>
     */
    private static function roleForForm(mixed $value): array
    {
        $roles = is_array($value) ? $value : (json_decode((string) $value, true) ?? []);

        // If it's already in the form format (nested with 'role', 'type', 'field')
        if (isset($roles['role'])) {
            return $roles;
        }

        // If it's an array of objects (database format), transform it for the form
        $formRole = [
            'role' => [],
            'type' => [],
            'field' => null,
        ];

        foreach ($roles as $item) {
            if (isset($item['role'])) {
                if (! in_array($item['role'], $formRole['role'])) {
                    $formRole['role'][] = $item['role'];
                }
                if ($item['role'] === 'expert') {
                    if (isset($item['type']) && ! in_array($item['type'], $formRole['type'])) {
                        $formRole['type'][] = $item['type'];
                    }
                    if (isset($item['field'])) {
                        $formRole['field'] = $item['field'];
                    }
                }
            }
        }

        return $formRole;
    }

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($party) {
            if (isset($party->role['role']) && is_array($party->role['role'])) {
                $newRoles = [];
                $roles = $party->role['role'];
                $types = $party->role['type'] ?? [];
                $field = $party->role['field'] ?? null;

                foreach ($roles as $role) {
                    if ($role === 'expert') {
                        if (empty($types)) {
                            $newRoles[] = [
                                'role' => 'expert',
                                'field' => $field,
                            ];
                        } else {
                            foreach ($types as $type) {
                                $newRoles[] = [
                                    'role' => 'expert',
                                    'type' => $type,
                                    'field' => $field,
                                ];
                            }
                        }
                    } else {
                        $newRoles[] = ['role' => $role];
                    }
                }
                $party->role = $newRoles;
            }
        });

    }

    /**
     * The roles a party can hold.
     *
     * @return array<string, string>
     */
    public static function roleOptions(): array
    {
        return [
            'party' => __('Party'),
            'expert' => __('Expert'),
            'representative' => __('Representative'),
            'employee' => __('Employee'),
            'tenant' => __('Tenant'),
            'owner' => __('Owner'),
            // Added at a meeting's minutes (MinutesService::registerAttendees).
            'attendee' => __('Attendee'),
            // Written to from a matter — police, central bank … — with
            // letter templates of their own (LetterTemplate::entities()).
            'external' => __('External entity'),
            // Brings matters in, and earns a share of them (MarketingCommissions).
            'marketer' => __('Marketer'),
            // Invoiced by the office, and paid by it (Accounting).
            'customer' => __('Customer'),
            'supplier' => __('Supplier'),
        ];
    }

    /**
     * An expert's sub role.
     *
     * @return array<string, string>
     */
    public static function expertTypeOptions(): array
    {
        return [
            'certified' => __('Certified Expert'),
            'assistant' => __('Assistant Expert'),
            'external' => __('External Expert'),
            'external-assistant' => __('External Assistant'),
        ];
    }

    /**
     * Parties holding a given role, optionally narrowed to an expert type.
     *
     * `role` is a JSON array of objects, and every report asked about it with
     * `whereJsonContains('role', ['role' => ..., 'type' => ...])`. That is
     * MySQL-only in practice — SQLite renders the same call as a comparison
     * against each element's whole JSON text — which is why a test
     * could cover none of those pages. Sql::jsonArrayHas() states the same question
     * in whichever dialect is connected.
     *
     * @param  Builder<Party>  $query
     */
    public function scopeWithRole(Builder $query, string $role, ?string $type = null): void
    {
        $pairs = ['role' => $role];

        if ($type !== null) {
            $pairs['type'] = $type;
        }

        [$sql, $bindings] = Sql::jsonArrayHas('parties.role', $pairs);

        $query->whereRaw($sql, $bindings);
    }

    /**
     * Its roles as read: "Representative، Attendee" (an expert's type for
     * the expert).
     */
    public function roleLabel(): string
    {
        $role = (array) ($this->role ?? []);
        $types = self::expertTypeOptions();

        return collect((array) ($role['role'] ?? []))
            ->map(fn (string $r): string => $r === 'expert' && filled($role['type'] ?? null)
                ? collect((array) $role['type'])->map(fn (string $t): string => $types[$t] ?? $t)->implode('، ')
                : (self::roleOptions()[$r] ?? $r))
            ->implode('، ');
    }

    /**
     * Whom this party belongs to — the company of its employee, the party an
     * attendee came for.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'parent_id');
    }

    /** An external entity's contacts: the people and offices there (ContactMap), each a party under it. */
    public function contacts(): HasMany
    {
        return $this->hasMany(Party::class, 'parent_id');
    }

    /**
     * The kinds of external entity.
     *
     * @return array<string, string>
     */
    public static function entityKindOptions(): array
    {
        return [
            'judicial' => __('Court or judicial department'),
            'bank' => __('Bank'),
            'government' => __('Government body'),
            'company' => __('Company'),
        ];
    }

    /**
     * The external entities and their contacts to pick from: an entity by its name, a contact as
     * "name — title (entity)". Only those with an email, when asked (copying one in).
     *
     * @return array<int, string>
     */
    public static function externalOptions(bool $withEmail = false): array
    {
        return static::query()
            ->withRole('external')
            ->with('parent:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'title', 'parent_id', 'email'])
            ->when($withEmail, fn ($parties) => $parties->filter(fn (Party $p): bool => array_filter((array) $p->email) !== []))
            ->mapWithKeys(fn (Party $p): array => [$p->getKey() => $p->externalLabel()])
            ->all();
    }

    /** "name — title (entity)" for a contact; an entity's name for an entity. */
    public function externalLabel(): string
    {
        $parent = $this->parent_id ? $this->parent?->name : null;

        return $this->name
            .(filled($this->title) ? ' — '.$this->title : '')
            .(filled($parent) ? ' ('.$parent.')' : '');
    }

    /**
     * A letter's recipient for an external entity or one of its contacts picked: a contact's letter is to its
     * entity, reaching the contact's emails and phones (the entity's, when the contact has none).
     *
     * @return array{name: string, role: null, emails: list<string>, phones: list<string>, party_id: int, entity: Party}
     */
    public function asLetterRecipient(): array
    {
        $entity = $this->parent_id && $this->parent ? $this->parent : $this;
        $emails = array_values(array_filter((array) $this->email)) ?: array_values(array_filter((array) $entity->email));
        $phones = array_values(array_filter((array) $this->phone)) ?: array_values(array_filter((array) $entity->phone));

        return [
            'name' => (string) $entity->name,
            'role' => null,
            'emails' => Addresses::emails($emails),
            'phones' => $phones,
            'party_id' => (int) $entity->getKey(),
            'entity' => $entity,
        ];
    }

    public function representatives(): HasMany
    {
        return $this->hasMany(MatterParty::class, 'parent_id', 'party_id');
    }

    public function matters(): Party|HasManyThrough
    {
        return $this->hasManyThrough(Matter::class, MatterParty::class, 'party_id', 'id', 'id', 'matter_id');
    }

    public function incentiveAssistantLines(): HasMany
    {
        return $this->hasMany(IncentiveAssistantLine::class);
    }

    public function incentiveAssistantExtras(): HasMany
    {
        return $this->hasMany(IncentiveAssistantExtra::class);
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(PartyLeave::class);
    }

    public function employeeProfile(): HasOne
    {
        return $this->hasOne(EmployeeProfile::class);
    }

    public function tenant(): HasOne
    {
        return $this->hasOne(Tenant::class);
    }

    public function ownerProfile(): HasOne
    {
        return $this->hasOne(OwnerProfile::class);
    }

    public function ownerGroup(): HasOne
    {
        return $this->hasOne(OwnerGroup::class);
    }

    public function salaryComponents(): HasMany
    {
        return $this->hasMany(EmployeeSalaryComponent::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function leaveEntitlements(): HasMany
    {
        return $this->hasMany(LeaveEntitlement::class);
    }

    public function leaveBalanceEntries(): HasMany
    {
        return $this->hasMany(LeaveBalanceEntry::class);
    }

    public function flightTickets(): HasMany
    {
        return $this->hasMany(FlightTicket::class);
    }

    public function loans(): HasMany
    {
        return $this->hasMany(EmployeeLoan::class);
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }

    public function eosgAccruals(): HasMany
    {
        return $this->hasMany(EosgAccrual::class);
    }

    public function isExpert(): bool
    {
        // The accessor ensures 'role' is an array with a 'role' key.
        // We check if 'expert' exists inside that subarray.
        return isset($this->role['role']) && in_array('expert', (array) $this->role['role']);
    }

    /** A certified expert — registered with the courts (expertRegistrations). */
    public function isCertifiedExpert(): bool
    {
        return $this->isExpert() && in_array('certified', (array) ($this->role['type'] ?? []), true);
    }

    /** A certified expert's registration number at each court. */
    public function expertRegistrations(): HasMany
    {
        return $this->hasMany(ExpertRegistration::class);
    }

    /** An expert of the assistant type — whose matter folders are made in their OneDrive and whose reports are reviewed. */
    public function isAssistant(): bool
    {
        return $this->isExpert() && in_array('assistant', (array) ($this->role['type'] ?? []), true);
    }

    /**
     * Whether this party is on the payroll.
     *
     * Mirrors isExpert(): the accessor has already flattened the stored array of
     * role objects into a single array of role names.
     */
    public function isEmployee(): bool
    {
        return isset($this->role['role']) && in_array('employee', (array) $this->role['role']);
    }

    public function isTenant(): bool
    {
        return isset($this->role['role']) && in_array('tenant', (array) $this->role['role']);
    }

    public function isOwner(): bool
    {
        return isset($this->role['role']) && in_array('owner', (array) $this->role['role']);
    }

    public function isOwnerGroup(): bool
    {
        return isset($this->role['role']) && in_array('owner_group', (array) $this->role['role']);
    }

    /**
     * Properties this party holds a stake in (role 'owner'), with the pivot's
     * ownership_percentage.
     *
     * @return BelongsToMany<Property, $this>
     */
    public function ownedProperties(): BelongsToMany
    {
        return $this->belongsToMany(Property::class, 'owner_property', 'owner_party_id', 'property_id')
            ->withPivot('ownership_percentage')
            ->withTimestamps();
    }

    /**
     * The users who review this assistant's reports — on WhatsApp, when they have a number (see
     * ReportReviewWhatsApp).
     *
     * @return BelongsToMany<User, $this>
     */
    /** The matters' folders made in this assistant's OneDrive. */
    public function matterOneDriveFolders(): HasMany
    {
        return $this->hasMany(MatterOneDriveFolder::class, 'party_id');
    }

    public function reportReviewers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'party_report_reviewers', 'party_id', 'user_id')->withTimestamps();
    }

    /**
     * The users who handle this assistant's matters with them (User::administeredAssistants()).
     *
     * @return BelongsToMany<User, $this>
     */
    public function administrators(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'assistant_administrators', 'party_id', 'user_id')->withTimestamps();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** The name in a letter's language: in English its English name, when it has one. */
    public function nameIn(bool $arabic): string
    {
        return $arabic ? (string) $this->name : (trim((string) $this->name_en) ?: (string) $this->name);
    }

    /**
     * The name as it must appear in letters and templates: the legal name,
     * else the usual one.
     */
    public function legalName(): string
    {
        return trim((string) $this->legal_name) ?: (string) $this->name;
    }

    /**
     * The phone added last — the party form and the minutes both add new
     * ones at the end.
     */
    public function latestPhone(): ?string
    {
        return self::latest($this->phone);
    }

    public function latestEmail(): ?string
    {
        return self::latest($this->email);
    }

    /**
     * "0501234567 · name@example.com" — the latest of each, for showing
     * beside the party's name.
     */
    public function contactLine(): ?string
    {
        return collect([$this->latestPhone(), $this->latestEmail()])->filter()->implode(' · ') ?: null;
    }

    /**
     * A phone and/or email given for this party (at a meeting, …): added as
     * the latest. One they have already — however written — is moved to the
     * end rather than added twice. Saved only when something changed.
     */
    public function addContact(?string $phone = null, ?string $email = null): void
    {
        $changes = [];

        if (filled($phone = trim((string) $phone))) {
            $phones = self::values($this->phone);
            $key = fn (string $p): string => WhatsAppService::formatWhatsAppNumber($p) ?? (preg_replace('/\D+/', '', $p) ?? '');
            $others = array_values(array_filter($phones, fn (string $p): bool => $key($p) !== $key($phone)));
            $kept = array_values(array_filter($phones, fn (string $p): bool => $key($p) === $key($phone)));

            if (end($phones) === false || $key((string) end($phones)) !== $key($phone)) {
                $changes['phone'] = [...$others, $kept[0] ?? $phone];
            }
        }

        if (filled($email = trim((string) $email)) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $emails = self::values($this->email);
            $others = array_values(array_filter($emails, fn (string $e): bool => mb_strtolower($e) !== mb_strtolower($email)));

            if (end($emails) === false || mb_strtolower((string) end($emails)) !== mb_strtolower($email)) {
                $changes['email'] = [...$others, $email];
            }
        }

        if ($changes !== []) {
            $this->update($changes);
        }
    }

    /**
     * @return list<string>
     */
    public static function values(mixed $value): array
    {
        return collect(is_array($value) ? $value : [$value])->flatten()->map(fn ($v) => trim((string) $v))->filter()->values()->all();
    }

    private static function latest(mixed $value): ?string
    {
        return collect(self::values($value))->last();
    }
}
