<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\JournalVoucherStatus;
use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Models\JournalVoucher;
use App\Models\MoneyEntry;
use App\Models\PendingEntry;
use App\Models\TradeDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What waits on its way into the books, of every kind together: what a manager is to approve, and what the accountant
 * is to post. Each is moved by its own service, so its rules hold here as on its own page.
 */
class PendingEntries
{
    public function __construct(private readonly TradeDocuments $documents, private readonly MoneyEntries $money, private readonly JournalVouchers $vouchers) {}

    /** Payments and vouchers sent for approval, of the kinds the reader may approve. @return Builder<PendingEntry> */
    public static function toApprove(User $reader): Builder
    {
        return self::together([
            $reader->can('Approve:MoneyEntry') ? self::money(fn (Builder $query) => $query->where('status', BookEntryStatus::AWAITING_APPROVAL->value)) : null,
            $reader->can('Approve:JournalVoucher') ? self::vouchers(JournalVoucherStatus::AWAITING_APPROVAL) : null,
        ]);
    }

    /** What nothing but the posting is left of: drafts of invoices, bills and receipts; payments and vouchers approved. @return Builder<PendingEntry> */
    public static function toPost(User $reader): Builder
    {
        return self::together([
            $reader->can('Post:TradeDocument') ? self::documents() : null,
            $reader->can('Post:MoneyEntry') ? self::money(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('kind', MoneyEntryKind::RECEIPT->value)->where('status', BookEntryStatus::DRAFT->value))
                ->orWhere(fn (Builder $query) => $query->where('kind', MoneyEntryKind::PAYMENT->value)->where('status', BookEntryStatus::APPROVED->value))) : null,
            $reader->can('Post:JournalVoucher') ? self::vouchers(JournalVoucherStatus::APPROVED) : null,
        ]);
    }

    /** @return array<string, string> */
    public static function types(bool $toPost): array
    {
        return [
            ...($toPost ? self::labels(TradeDocumentKind::cases()) : []),
            ...self::labels($toPost ? MoneyEntryKind::cases() : [MoneyEntryKind::PAYMENT]),
            'voucher' => __('Journal voucher'),
        ];
    }

    /**
     * @param  Collection<int, PendingEntry>  $entries
     * @return array{done: int, refused: list<string>}
     */
    public function approve(Collection $entries, User $by): array
    {
        return $this->each($entries, $by, 'approve', fn (MoneyEntry|JournalVoucher $entry) => $entry instanceof MoneyEntry
            ? $this->money->approve($entry, $by)
            : $this->vouchers->approve($entry, $by));
    }

    /**
     * In the order they belong in the books: what is owed before the money that settles it, then by date, so that the
     * numbers given follow the dates.
     *
     * @param  Collection<int, PendingEntry>  $entries
     * @return array{done: int, refused: list<string>}
     */
    public function post(Collection $entries, User $by): array
    {
        $order = array_flip(array_keys(self::types(true)));

        return $this->each(
            $entries->sortBy([
                fn (PendingEntry $a, PendingEntry $b): int => self::settles($a) <=> self::settles($b),
                fn (PendingEntry $a, PendingEntry $b): int => $a->date <=> $b->date,
                fn (PendingEntry $a, PendingEntry $b): int => $order[$a->type] <=> $order[$b->type],
                fn (PendingEntry $a, PendingEntry $b): int => $a->source_id <=> $b->source_id,
            ]),
            $by,
            'post',
            fn (TradeDocument|MoneyEntry|JournalVoucher $entry) => match (true) {
                $entry instanceof TradeDocument => $this->documents->post($entry, $by),
                $entry instanceof MoneyEntry => $this->money->post($entry, $by),
                default => $this->vouchers->post($entry, $by),
            },
        );
    }

    /**
     * Back to who prepared them, to be corrected.
     *
     * @param  Collection<int, PendingEntry>  $entries
     * @return array{done: int, refused: list<string>}
     */
    public function returnToDraft(Collection $entries, User $by): array
    {
        return $this->each($entries, $by, null, fn (MoneyEntry|JournalVoucher $entry) => $entry instanceof MoneyEntry
            ? $this->money->returnToDraft($entry)
            : $this->vouchers->returnToDraft($entry));
    }

    /** Its preparer takes it back; its approver sends it back. */
    public static function mayReturn(User $user, PendingEntry $entry): bool
    {
        $of = match ($entry->type) {
            'voucher' => 'JournalVoucher',
            MoneyEntryKind::PAYMENT->value => 'MoneyEntry',
            default => null,
        };

        return $of !== null && ($user->can('Update:'.$of) || $user->can('Approve:'.$of));
    }

    /** One by one, each whole or not at all: one that is refused does not hold up the rest. @return array{done: int, refused: list<string>} */
    private function each(Collection $entries, User $by, ?string $ability, callable $step): array
    {
        $done = 0;
        $refused = [];

        foreach ($entries as $pending) {
            try {
                $entry = $pending->entry() ?? throw new RuntimeException(__('It was deleted.'));

                if (! ($ability === null ? self::mayReturn($by, $pending) : $by->can($ability, $entry))) {
                    throw new RuntimeException(__('You do not have the permission for it.'));
                }

                $step($entry);
                $done++;
            } catch (RuntimeException $refusal) {
                $refused[] = self::types(true)[$pending->type].' '.$pending->displayNumber().': '.$refusal->getMessage();
            }
        }

        return ['done' => $done, 'refused' => $refused];
    }

    private static function settles(PendingEntry $entry): int
    {
        return TradeDocumentKind::tryFrom($entry->type) === null ? 1 : 0;
    }

    /** @param list<Builder|null> $lists @return Builder<PendingEntry> */
    private static function together(array $lists): Builder
    {
        $lists = array_values(array_filter($lists));
        // Of no kind: a list with nothing in it.
        $first = array_shift($lists) ?? self::documents()->whereRaw('1 = 0');

        foreach ($lists as $list) {
            $first->unionAll($list->toBase());
        }

        return PendingEntry::query()->fromSub($first->toBase(), 'pending_entries');
    }

    private static function documents(): Builder
    {
        return TradeDocument::query()->where('status', BookEntryStatus::DRAFT->value)
            ->selectRaw(self::id('document').', kind as type, id as source_id, company_id, party_id, created_by, number, date, reference, description, currency, total as amount, base_total as base_amount');
    }

    /** @param callable(Builder): mixed $which */
    private static function money(callable $which): Builder
    {
        return MoneyEntry::query()->where(fn (Builder $query) => $which($query))
            ->selectRaw(self::id('money').', kind as type, id as source_id, company_id, party_id, created_by, null as number, date, reference, description, currency, amount, base_amount');
    }

    private static function vouchers(JournalVoucherStatus $status): Builder
    {
        $debits = '(select coalesce(sum(debit), 0) from journal_lines where journal_lines.journal_voucher_id = journal_vouchers.id)';

        return JournalVoucher::query()->where('status', $status->value)
            ->selectRaw(self::id('voucher').", 'voucher' as type, id as source_id, company_id, null as party_id, created_by, null as number, date, reference, description, 'AED' as currency, {$debits} as amount, {$debits} as base_amount");
    }

    private static function id(string $of): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "'{$of}-' || id as id" : "concat('{$of}-', id) as id";
    }

    /** @param list<TradeDocumentKind|MoneyEntryKind> $kinds @return array<string, string> */
    private static function labels(array $kinds): array
    {
        return collect($kinds)->mapWithKeys(fn (TradeDocumentKind|MoneyEntryKind $kind): array => [$kind->value => (string) $kind->getLabel()])->all();
    }
}
