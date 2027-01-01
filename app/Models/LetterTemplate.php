<?php

namespace App\Models;

use App\Enums\LetterTemplateCategories;
use App\Enums\MatterCommissiong;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A letter's wording, with {{placeholders}}, and the form to fill when
 * issuing it (`inputs`): [{key, label, type, required, options, group,
 * heading}] — type is text | textarea | date | time | url | number |
 * select | items (a numbered list ticked from the item library's group).
 */
#[Fillable('name', 'slug', 'subject', 'body', 'placeholders', 'locale', 'is_active', 'is_default', 'category', 'commissioning', 'letterhead_id', 'inputs', 'minutes_opening', 'minutes_closing', 'email_template_id', 'sms_template', 'minutes_attendees', 'recipients_layout', 'recipients_format', 'letter_font_id', 'arabic_font_id', 'company_id', 'bank_details')]
class LetterTemplate extends Model
{
    public const INPUT_TYPES = ['text', 'textarea', 'date', 'time', 'url', 'number', 'select', 'items'];

    public function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'placeholders' => 'array',
            'inputs' => 'array',
            'minutes_attendees' => 'array',
            'recipients_format' => 'array',
            'category' => LetterTemplateCategories::class,
            // None: for committee and individual matters both.
            'commissioning' => MatterCommissiong::class,
        ];
    }

    protected static function booted(): void
    {
        // Of a company's designs of its invoices (or of every company's) one is the usual.
        static::saved(function (LetterTemplate $template): void {
            if ($template->is_default && LetterTemplateCategories::bookDesign($template->category) !== null) {
                static::query()->whereKeyNot($template->getKey())
                    ->where('category', $template->category->value)->where('company_id', $template->company_id)->where('is_default', true)
                    ->update(['is_default' => false]);
            }
        });
    }

    /** The bank details on what is printed in it: its own, or the company's. */
    public function bankDetailsFor(Company $company): ?string
    {
        return filled($this->bank_details) ? $this->bank_details : $company->invoice_payment_details;
    }

    /**
     * Made a copy of another (its replica, not saved yet): "<name> (copy)",
     * a slug of its own, never the default.
     */
    public function prepareAsCopy(): void
    {
        $this->name = __(':name (copy)', ['name' => $this->name]);
        $this->is_default = false;

        $base = Str::limit((string) ($this->slug ?: Str::slug((string) $this->name) ?: Str::random(8)), 240, '').'-copy';
        $slug = $base;
        for ($i = 2; static::query()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }
        $this->slug = $slug;
    }

    /** Whose invoices or receipts it is the design of; none: every company's. @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** The copy is for the same matter types (and those left out), courts and entities. */
    public function copyLinksFrom(self $original): void
    {
        $this->types()->sync($original->types()->get()->mapWithKeys(fn (Type $type) => [$type->getKey() => ['excluded' => (bool) $type->pivot->excluded]])->all());
        $this->courts()->sync($original->courts()->pluck('courts.id')->all());
        $this->entities()->sync($original->entities()->pluck('parties.id')->all());
    }

    public function matterLetters(): HasMany
    {
        return $this->hasMany(MatterLetter::class);
    }

    public function letterhead(): BelongsTo
    {
        return $this->belongsTo(Letterhead::class);
    }

    /**
     * The matter types this template is for — none means every type.
     */
    /** The font its English text is written in; none: the standard one. */
    public function font(): BelongsTo
    {
        return $this->belongsTo(LetterFont::class, 'letter_font_id');
    }

    /** The font its Arabic text is written in; none: as the English font, or the standard one. */
    public function arabicFont(): BelongsTo
    {
        return $this->belongsTo(LetterFont::class, 'arabic_font_id');
    }

    /** The covering email it is sent with, unless another is chosen. */
    public function emailTemplate(): BelongsTo
    {
        return $this->belongsTo(EmailTemplate::class);
    }

    public function types(): BelongsToMany
    {
        // Set from the matter type; `excluded`: the template is NOT offered for that type.
        return $this->belongsToMany(Type::class, 'letter_template_type')->withPivot('excluded');
    }

    /** The courts it is for; none: every court. */
    public function courts(): BelongsToMany
    {
        return $this->belongsToMany(Court::class, 'letter_template_court');
    }

    /**
     * The external entities this template is written to.
     */
    public function entities(): BelongsToMany
    {
        return $this->belongsToMany(Party::class, 'letter_template_party');
    }

    /**
     * The template to start a letter to this entity from: an active one,
     * for the matter's type and court, written to it.
     */
    public static function forEntity(int $partyId, ?int $typeId, ?int $courtId = null, ?MatterCommissiong $commissioning = null): ?self
    {
        return static::query()
            ->forMatterType($typeId)
            ->forCourt($courtId)
            ->forCommissioning($commissioning)
            ->letters()
            ->whereHas('entities', fn (Builder $q) => $q->whereKey($partyId))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->first();
    }

    /**
     * Active templates usable for a matter of this type: those linked to
     * it, those for every type except others, and those linked to no type
     * at all.
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeForMatterType(Builder $query, ?int $typeId): void
    {
        $query->where('is_active', true)->offeredForType($typeId);
    }

    /**
     * Those offered for this type. Linked to no type: every type. Linked to
     * types: those only (the type is among them). Linked only as excluded
     * from types ("all except"): every type but those. A matter with no type
     * gets those linked to no type, and the "all except" ones.
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeOfferedForType(Builder $query, ?int $typeId): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('types')
            ->when($typeId, fn (Builder $q) => $q->orWhereHas('types', fn (Builder $t) => $t->whereKey($typeId)->where('letter_template_type.excluded', false)))
            ->orWhere(fn (Builder $q) => $q
                // Only exclusions: every type but the excluded.
                ->whereDoesntHave('types', fn (Builder $t) => $t->where('letter_template_type.excluded', false))
                ->whereHas('types')
                ->when($typeId, fn (Builder $q) => $q->whereDoesntHave('types', fn (Builder $t) => $t->whereKey($typeId)))));
    }

    /**
     * Those usable at this court: linked to it, or to no court at all.
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeForCourt(Builder $query, ?int $courtId): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('courts')
            ->when($courtId, fn (Builder $q) => $q->orWhereHas('courts', fn (Builder $c) => $c->whereKey($courtId))));
    }

    /**
     * Those for a matter given to a committee, or to one expert: the ones
     * set for it, and those set for neither (both). A matter not marked
     * either way is offered them all.
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeForCommissioning(Builder $query, ?MatterCommissiong $commissioning): void
    {
        $query->when($commissioning, fn (Builder $q) => $q->where(fn (Builder $q) => $q
            ->whereNull('commissioning')
            ->orWhere('commissioning', $commissioning->value)));
    }

    /**
     * Active templates for this matter: its type's, its court's and its
     * committee / individual's (or for every type, every court, both).
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeForMatter(Builder $query, Matter $matter): void
    {
        $query->forMatterType($matter->type_id)->forCourt($matter->court_id)->forCommissioning($matter->commissioning);
    }

    /**
     * Those issued as a matter's letter: not minutes, not employee certificates.
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeLetters(Builder $query): void
    {
        $query->whereNotIn('category', LetterTemplateCategories::notLetters());
    }

    /**
     * The active employee certificates (Employee requests).
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeCertificates(Builder $query): void
    {
        $query->where('is_active', true)->where('category', LetterTemplateCategories::CERTIFICATES->value);
    }

    /**
     * Minutes templates for this matter: active, for its type and court.
     *
     * @param  Builder<LetterTemplate>  $query
     */
    public function scopeMinutesFor(Builder $query, Matter $matter): void
    {
        $query->forMatter($matter)->where('category', LetterTemplateCategories::MINUTES->value);
    }
}
