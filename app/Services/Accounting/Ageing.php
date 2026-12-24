<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\TradeDocumentKind;
use App\Models\Party;
use App\Models\TradeDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** What customers owe, or suppliers are owed, as it stood at the end of a day, by how long it is overdue — in dirhams, whatever its currency. */
class Ageing
{
    /** Days overdue: column => [from, until]. */
    public const BANDS = [
        'not_due' => [null, 0],
        'd30' => [1, 30],
        'd60' => [31, 60],
        'd90' => [61, 90],
        'older' => [91, null],
    ];

    /** @return Builder<Party> each party with its bands and total */
    public function byParty(int $companyId, bool $sale, string $asOf): Builder
    {
        $day = Carbon::parse($asOf)->startOfDay();
        $documents = TradeDocument::query()
            ->select('trade_documents.party_id')
            // Due on its date when no other is given.
            ->selectRaw('COALESCE(trade_documents.due_date, trade_documents.date) as due')
            ->selectRaw(TradeDocument::openSql($asOf, inDirhams: true).' as still_open')
            ->where('trade_documents.company_id', $companyId)
            ->where('trade_documents.kind', ($sale ? TradeDocumentKind::INVOICE : TradeDocumentKind::BILL)->value)
            ->where('trade_documents.status', BookEntryStatus::POSTED->value)
            ->where('trade_documents.date', '<', $day->copy()->addDay()->toDateString());

        $sums = TradeDocument::query()->toBase()->newQuery()->fromSub($documents, 'documents')->select('documents.party_id')->groupBy('documents.party_id');

        foreach (self::BANDS as $band => [$from, $until]) {
            // Due on the day itself: not overdue yet.
            $between = array_filter([
                $from === null ? null : "documents.due < '".$day->copy()->subDays($from - 1)->toDateString()."'",
                $until === null ? null : "documents.due >= '".$day->copy()->subDays($until)->toDateString()."'",
            ]);
            $sums->selectRaw('ROUND(SUM(CASE WHEN '.implode(' AND ', $between)." THEN documents.still_open ELSE 0 END), 2) as {$band}");
        }
        $sums->selectRaw('ROUND(SUM(documents.still_open), 2) as total');

        $rows = Party::query()->joinSub($sums, 'sums', 'sums.party_id', '=', 'parties.id')->where('sums.total', '!=', 0)
            ->select(['parties.*', ...array_map(fn (string $band): string => 'sums.'.$band, array_keys(self::BANDS)), 'sums.total']);

        // As a table of their own: the totals under the columns add them up by name.
        return Party::query()->fromSub($rows, 'parties')->orderByDesc('total');
    }
}
