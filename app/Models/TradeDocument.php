<?php

namespace App\Models;

use App\Enums\BookEntryStatus;
use App\Enums\TradeDocumentKind;
use App\Models\Concerns\EntersTheBooks;
use App\Models\Contracts\AttachmentOwner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A tax invoice or a supplier's bill, or a note that reduces one (App\Services\Accounting\TradeDocuments). One owed
 * before the books started (is_opening) has no voucher: its amount is in the opening balances.
 */
class TradeDocument extends Model implements AttachmentOwner
{
    use EntersTheBooks;

    protected $fillable = [
        'company_id',
        'kind',
        'party_id',
        'matter_id',
        'number',
        'date',
        'supply_date',
        'due_date',
        'reference',
        'description',
        'credits_id',
    ];

    protected $attributes = [
        'status' => 'draft',
        'is_opening' => false,
        'net' => 0,
        'vat' => 0,
        'total' => 0,
    ];

    protected function casts(): array
    {
        return [
            'kind' => TradeDocumentKind::class,
            'status' => BookEntryStatus::class,
            'is_opening' => 'boolean',
            'date' => 'date',
            'supply_date' => 'date',
            'due_date' => 'date',
            'net' => 'decimal:2',
            'vat' => 'decimal:2',
            'total' => 'decimal:2',
            'snapshot' => 'array',
            'posted_at' => 'datetime',
        ];
    }

    /** @return HasMany<TradeDocumentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(TradeDocumentLine::class)->orderBy('position')->orderBy('id');
    }

    /** The invoice or bill it reduces. @return BelongsTo<TradeDocument, $this> */
    public function credits(): BelongsTo
    {
        return $this->belongsTo(self::class, 'credits_id');
    }

    /** The notes that reduce it. @return HasMany<TradeDocument, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(self::class, 'credits_id');
    }

    /** What was received or paid on it. @return HasMany<MoneyLine, $this> */
    public function moneyLines(): HasMany
    {
        return $this->hasMany(MoneyLine::class);
    }

    /** @return BelongsTo<FeeCreditNote, $this> */
    public function feeCreditNote(): BelongsTo
    {
        return $this->belongsTo(FeeCreditNote::class);
    }

    /** @param Builder<TradeDocument> $query */
    public function scopeOfSide(Builder $query, bool $sale): void
    {
        $query->whereIn('trade_documents.kind', array_map(fn (TradeDocumentKind $kind): string => $kind->value, TradeDocumentKind::ofSide($sale)));
    }

    /**
     * SQL: what is still owed on an invoice or a bill — its total less the notes on it and what was received or paid
     * — as it stood at the end of a day, or now.
     */
    public static function openSql(?string $asOf = null): string
    {
        $until = fn (string $table): string => $asOf === null ? '' : " AND {$table}.date < '".Carbon::parse($asOf)->addDay()->toDateString()."'";
        $posted = BookEntryStatus::POSTED->value;

        return '(trade_documents.total'
            ." - COALESCE((SELECT SUM(notes.total) FROM trade_documents AS notes WHERE notes.credits_id = trade_documents.id AND notes.status = '{$posted}'{$until('notes')}), 0)"
            ." - COALESCE((SELECT SUM(money_lines.net) FROM money_lines JOIN money_entries ON money_entries.id = money_lines.money_entry_id WHERE money_lines.trade_document_id = trade_documents.id AND money_entries.status = '{$posted}'{$until('money_entries')}), 0))";
    }

    /** Each with what is still owed on it ($document->open). @param Builder<TradeDocument> $query */
    public function scopeWithOpen(Builder $query): void
    {
        $query->addSelect('trade_documents.*')->selectRaw('ROUND('.self::openSql().', 2) as open');
    }

    /** Invoices or bills with something still owed on them. @param Builder<TradeDocument> $query */
    public function scopeOutstanding(Builder $query, TradeDocumentKind $kind): void
    {
        $query->posted()->where('trade_documents.kind', $kind->value)->whereRaw('ROUND('.self::openSql().', 2) > 0');
    }

    /** What is still owed on it, asked of the database. */
    public function openAmount(): float
    {
        return $this->kind->reduces() || ! $this->isPosted()
            ? 0.0
            : round((float) self::query()->whereKey($this->getKey())->selectRaw(self::openSql().' as still_open')->value('still_open'), 2);
    }

    /** Its number: ours, or its supplier's; before it is issued, that it is a draft. */
    public function displayNumber(): string
    {
        return $this->number ?: __('Draft').' #'.$this->getKey();
    }

    /** "JP27-001 — Client — 1,050.00", to choose one by. */
    public function optionLabel(float $open): string
    {
        return $this->displayNumber().' — '.$this->party?->name.' — '.number_format($open, 2);
    }
}
