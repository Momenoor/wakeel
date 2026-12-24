<?php

namespace App\Models;

use App\Services\MMS\MatterOneDriveFolders;
use App\Support\RequestMemo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Type extends Model
{
    /** Whether any type has phases — the matters list's phase filter asks on every row: once a request. */
    public static function anyWithPhases(): bool
    {
        return RequestMemo::remember('types_with_phases', fn (): bool => static::query()->where('has_phases', true)->exists());
    }

    use HasFactory;
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll();
    }

    /** withoutIncentiveConfig()'s cache: cleared when a type or an incentive configuration changes. */
    public const WITHOUT_INCENTIVE_CACHE = 'types.without-incentive-config';

    protected static function booted(): void
    {
        $forget = fn () => Cache::forget(self::WITHOUT_INCENTIVE_CACHE);
        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * The active types linked to no incentive configuration — the calculation skips their matters' fees — by name:
     * read once and kept, since the admins' pop-up asks on every page.
     *
     * @return array<int, string> name by id
     */
    public static function withoutIncentiveConfig(): array
    {
        return Cache::rememberForever(self::WITHOUT_INCENTIVE_CACHE, fn (): array => static::query()
            ->where('active', true)
            ->whereNull('incentive_config_id')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all());
    }

    protected $casts = [
        'active' => 'boolean',
        'has_creditors' => 'boolean',
        'has_phases' => 'boolean',
        'phases' => 'array',
        'phase_folders' => 'array',
        'creditor_columns' => 'array',
        'allow_current_status_import' => 'boolean',
        'exclude_from_incentive_count' => 'boolean',
        'final_report_only' => 'boolean',
        'incentive_config_id' => 'integer',
        'party_capacities' => 'array',
    ];

    /** The sides of a matter, as its parties are typed. */
    public const SIDES = ['plaintiff', 'defendant', 'implicate-litigant'];

    /**
     * Common names for the two sides, to pick from — plaintiff | defendant.
     *
     * @var list<array{0: string, 1: string}>
     */
    public const CAPACITY_PRESETS = [
        ['المدعي', 'المدعى عليه'],
        ['المتنازع', 'المتنازع ضدها'],
        ['الشاكي', 'المشكو في حقه'],
        ['الطاعن', 'المطعون عليه'],
        ['طالب التنفيذ', 'المنفذ ضده'],
        ['المستأنف', 'المستأنف ضده'],
        ['المتظلم', 'المتظلم ضده'],
        ['طالب الإجراء', 'المطلوب ضده الإجراء'],
    ];

    protected $fillable = [
        'name',
        'active',
        'has_creditors',
        'has_phases',
        'phases',
        'phase_folders',
        'phase_keep_folders',
        'creditor_columns',
        'incentive_trigger_type',
        // Where its fees are income in the books; empty: Expert fees.
        'income_account_id',
        'allow_current_status_import',
        'exclude_from_incentive_count',
        // One report only: no Review Report request; Confirm Report, approved, sets all three report dates.
        'final_report_only',
        'incentive_config_id',
        'party_capacities',
        'onedrive_subfolders',
        'onedrive_received_emails',
        'onedrive_received_plaintiff',
        'onedrive_received_defendant',
        'onedrive_received_creditors',
        'received_name',
        'received_name_plaintiff',
        'received_name_defendant',
        'received_name_creditor',
        'onedrive_sent_emails',
        'onedrive_signed_minutes',
        'onedrive_minutes',
        'onedrive_periodic_reports',
        'onedrive_attachments',
        'onedrive_attachments_plaintiff',
        'onedrive_attachments_defendant',
        'onedrive_attachments_creditors',
        'onedrive_sent_creditors',
        'onedrive_first_to_creditors',
        'first_mail_name',
    ];

    /**
     * Its phases' names, in order — none for a type without phases.
     *
     * @return list<string>
     */
    public function phaseNames(): array
    {
        return $this->has_phases ? array_values(array_filter(array_map(fn ($phase): string => trim((string) $phase), (array) $this->phases), fn (string $phase): bool => $phase !== '')) : [];
    }

    /**
     * Its phases to choose from — with the one a matter is in, should it be no longer one of them (renamed).
     *
     * @return array<string, string>
     */
    public function phaseOptions(?string $current = null): array
    {
        $names = $this->phaseNames();
        $current = trim((string) $current);

        return array_combine($names, $names) + ($current !== '' ? [$current => $current] : []);
    }

    /** The phase after this one (a supplementary matter's), else this one; the first for none. */
    public function nextPhase(?string $phase): ?string
    {
        $names = $this->phaseNames();
        $at = array_search(trim((string) $phase), $names, true);

        return $at === false ? ($names[0] ?? null) : ($names[$at + 1] ?? $names[$at]);
    }

    /**
     * A phase's own folders, one per line, made inside a folder of the phase's name — none when it has no list of
     * its own (the type's structure is used) or is no longer one of the type's phases.
     *
     * @return list<string>
     */
    public function phaseFolders(?string $phase): array
    {
        $phase = trim((string) $phase);

        if ($phase === '' || ! in_array($phase, $this->phaseNames(), true)) {
            return [];
        }

        $row = collect((array) $this->phase_folders)->first(fn ($row): bool => trim((string) ($row['phase'] ?? '')) === $phase);

        return MatterOneDriveFolders::lines((string) ($row['folders'] ?? ''));
    }

    /**
     * The folders of a finished phase that stay with the matters in progress — the next phase goes on working in
     * them — one a line, as the phase's folders write them (their first folder).
     *
     * @return list<string>
     */
    public function phaseKeepFolders(): array
    {
        return MatterOneDriveFolders::lines((string) $this->phase_keep_folders);
    }

    /**
     * The columns its matters' creditors have of their own, besides the usual (name, number, licence, claim,
     * phones, addresses): their names, as typed.
     *
     * @return list<string>
     */
    public function creditorColumns(): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($column): string => trim((string) $column), (array) $this->creditor_columns))));
    }

    /**
     * What a side is called in this type's matters (in Arabic), or null
     * for the usual name.
     */
    public function capacity(?string $side): ?string
    {
        $name = trim((string) (($this->party_capacities ?? [])[$side] ?? ''));

        return $name !== '' ? $name : null;
    }

    /**
     * A side's name on screen: the matter type's own, otherwise the usual
     * one in the interface's language.
     */
    public static function sideLabel(?self $type, ?string $side): string
    {
        return $type?->capacity($side) ?? match ($side) {
            'plaintiff' => __('Plaintiff'),
            'defendant' => __('Defendant'),
            'implicate-litigant' => __('Implicate Litigant'),
            'creditor' => __('Creditor'),
            default => __(ucfirst(str_replace('-', ' ', (string) $side))),
        };
    }

    /**
     * The sides to choose from for a party of a matter of this type.
     *
     * @return array<string, string>
     */
    /**
     * A type by id, read once a request — the matter form asks for it for
     * every party row and again on each save (eleven queries for one).
     */
    public static function remembered(mixed $id): ?self
    {
        if (blank($id)) {
            return null;
        }

        $key = 'type_remembered_'.$id;
        $request = request();

        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, static::find($id));
        }

        return $request->attributes->get($key);
    }

    public static function sideOptions(?self $type): array
    {
        return collect(self::SIDES)->mapWithKeys(fn (string $side) => [$side => self::sideLabel($type, $side)])->all();
    }

    /**
     * @return HasMany<Matter, $this>
     */
    public function matters(): HasMany
    {
        return $this->hasMany(Matter::class);
    }

    public function incentiveConfig(): BelongsTo
    {
        return $this->belongsTo(MatterTypeIncentiveConfig::class, 'incentive_config_id');
    }

    public function fieldDefinitions(): BelongsToMany
    {
        return $this->belongsToMany(MatterFieldDefinition::class, 'matter_field_definition_type');
    }

    /** Its procedures (shared with the other types linked to them), offered when a step is added to its matters' progress. */
    public function procedures(): BelongsToMany
    {
        return $this->belongsToMany(Procedure::class, 'procedure_type');
    }

    /** Its own OneDrive folders (Settings → OneDrive Folders): empty — the default one. */
    /**
     * Where its emails go in OneDrive and what they are named: changed, the existing matters' emails can be put in
     * their place (EditType, RefileTypeEmails).
     */
    public const EMAIL_FILING_FIELDS = ['onedrive_received_emails', 'onedrive_received_plaintiff', 'onedrive_received_defendant', 'onedrive_received_creditors', 'received_name', 'received_name_plaintiff', 'received_name_defendant', 'received_name_creditor', 'onedrive_sent_emails', 'onedrive_attachments', 'onedrive_attachments_plaintiff', 'onedrive_attachments_defendant', 'onedrive_attachments_creditors', 'onedrive_first_to_creditors', 'first_mail_name'];

    public const FOLDER_FIELDS = ['onedrive_subfolders', 'phase_keep_folders', 'onedrive_received_emails', 'onedrive_received_plaintiff', 'onedrive_received_defendant', 'onedrive_received_creditors', 'received_name', 'received_name_plaintiff', 'received_name_defendant', 'received_name_creditor', 'onedrive_sent_emails', 'onedrive_signed_minutes', 'onedrive_minutes', 'onedrive_periodic_reports', 'onedrive_attachments', 'onedrive_attachments_plaintiff', 'onedrive_attachments_defendant', 'onedrive_attachments_creditors', 'onedrive_sent_creditors', 'onedrive_first_to_creditors', 'first_mail_name'];

    /**
     * Its OneDrive folders as one value, to compare: types alike in all of them are a group.
     *
     * @param  array<string, mixed>|null  $values  as given, else as it is
     */
    public function folderKey(?array $values = null): ?string
    {
        $folders = array_map(fn (string $field): string => trim((string) (($values ?? $this->getAttributes())[$field] ?? '')), self::FOLDER_FIELDS);

        return implode('', $folders) === '' ? null : md5(implode("\0", $folders));
    }

    /**
     * The types with OneDrive folders of their own, in groups of those alike — read at once.
     *
     * @return \Illuminate\Support\Collection<string, Collection<int, Type>>
     */
    public static function folderGroups(): \Illuminate\Support\Collection
    {
        return static::query()->orderBy('name')->get(['id', 'name', ...self::FOLDER_FIELDS])
            ->filter(fn (Type $type): bool => $type->folderKey() !== null)
            ->groupBy(fn (Type $type): string => (string) $type->folderKey());
    }

    /**
     * The other types whose OneDrive folders are the same as this one's (as saved): its group.
     *
     * @return Collection<int, Type>
     */
    public function folderGroupmates(): Collection
    {
        // Read once a request (a form asks for it more than once), from what was saved.
        return once(function (): Collection {
            $key = $this->folderKey($this->getOriginal());

            return $key === null ? new Collection : static::query()->whereKeyNot($this->getKey())->get(['id', 'name', ...self::FOLDER_FIELDS])
                ->filter(fn (Type $type): bool => $type->folderKey() === $key)
                ->values();
        });
    }

    /** The letter templates linked to this type — offered for it, or (`excluded`) left out for it. */
    public function letterTemplates(): BelongsToMany
    {
        return $this->belongsToMany(LetterTemplate::class, 'letter_template_type')->withPivot('excluded');
    }

    /** The letter templates offered for this type's matters (linked to it). */
    public function offeredLetterTemplates(): BelongsToMany
    {
        return $this->letterTemplates()->wherePivot('excluded', false);
    }

    /** The letter templates that are for every type except this one (and others). */
    public function excludedLetterTemplates(): BelongsToMany
    {
        return $this->letterTemplates()->wherePivot('excluded', true);
    }

    /**
     * Sets which letter templates are offered for this type and which are
     * left out for it. Without $detach the others stay as they are.
     *
     * @param  list<int|string>  $offered
     * @param  list<int|string>  $excluded
     */
    public function assignLetterTemplates(array $offered, array $excluded = [], bool $detach = true): void
    {
        $offered = array_map('intval', $offered);
        // Offered wins when a template is in both.
        $excluded = array_values(array_diff(array_map('intval', $excluded), $offered));

        $this->letterTemplates()->{$detach ? 'sync' : 'syncWithoutDetaching'}(
            array_fill_keys($offered, ['excluded' => false]) + array_fill_keys($excluded, ['excluded' => true]),
        );
    }

    /**
     * Letter templates assigned to several types at once (the types list's bulk action): added as offered, made
     * the only ones offered (the excluded kept), or removed — a statement or two for all the types, not one a row.
     *
     * @param  list<int>  $typeIds
     * @param  list<int>  $templateIds
     * @param  'add'|'replace'|'remove'  $mode
     */
    public static function assignLetterTemplatesInBulk(array $typeIds, array $templateIds, string $mode): void
    {
        $typeIds = array_values(array_unique(array_map('intval', $typeIds)));
        $templateIds = array_values(array_unique(array_map('intval', $templateIds)));

        if ($typeIds === [] || $templateIds === []) {
            return;
        }

        $pivot = DB::table('letter_template_type');

        if ($mode === 'remove') {
            $pivot->whereIn('type_id', $typeIds)->whereIn('letter_template_id', $templateIds)->delete();

            return;
        }

        if ($mode === 'replace') {
            $pivot->whereIn('type_id', $typeIds)->where('excluded', false)->whereNotIn('letter_template_id', $templateIds)->delete();
        }

        $rows = [];
        foreach ($typeIds as $typeId) {
            foreach ($templateIds as $templateId) {
                $rows[] = ['type_id' => $typeId, 'letter_template_id' => $templateId, 'excluded' => false];
            }
        }
        // Offered now, whether new to the type or excluded from it before.
        $pivot->upsert($rows, ['letter_template_id', 'type_id'], ['excluded']);
    }

    /**
     * This type merged into another — the same type written another way: its matters (deleted ones too), its custom
     * fields, its procedures and the letters and letter items offered for it go to that one (offered for either, still offered),
     * then it is deleted. The other keeps its own name, folders, capacities and incentive settings. How many
     * matters moved.
     */
    public function mergeInto(self $into): int
    {
        abort_if($into->is($this), 422);

        $moved = DB::transaction(function () use ($into): int {
            // As one change, not one a matter: the activity log says it once (below).
            $moved = Matter::withTrashed()->where('type_id', $this->getKey())->toBase()->update(['type_id' => $into->getKey()]);

            $into->fieldDefinitions()->syncWithoutDetaching($this->fieldDefinitions()->pluck('matter_field_definitions.id')->all());
            $into->assignLetterTemplates(
                [...$into->offeredLetterTemplates()->pluck('letter_templates.id')->all(), ...$this->offeredLetterTemplates()->pluck('letter_templates.id')->all()],
                $into->excludedLetterTemplates()->pluck('letter_templates.id')->all(),
            );
            $into->procedures()->syncWithoutDetaching($this->procedures()->pluck('procedures.id')->all());
            DB::table('letter_item_type')->insertOrIgnore(
                DB::table('letter_item_type')->where('type_id', $this->getKey())->pluck('letter_item_id')
                    ->map(fn ($item): array => ['letter_item_id' => $item, 'type_id' => $into->getKey()])->all(),
            );

            $this->delete();

            return $moved;
        });

        activity()->performedOn($into)
            ->withProperties(['merged' => ['id' => $this->getKey(), 'name' => $this->name], 'matters' => $moved])
            ->log('Matter type merged into this one');

        return $moved;
    }
}
