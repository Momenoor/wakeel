<?php

namespace App\Filament\Support;

use App\Models\Court;
use App\Models\Matter;
use App\Models\Party;
use App\Services\Accounting\FeeInvoices;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * "Invoice to" on the matter's form: its court and parties as they are on the form, saved yet or not, and who is
 * invoiced when none is chosen.
 */
class InvoiceTo
{
    /** The court, when no customer is made for it yet: made when the matter is saved (Court::customer()). */
    public const COURT = 'court';

    public static function field(): Select
    {
        return BookFields::party(__('Invoice to'), 'customer', 'invoice_party_id')
            ->options(fn (Get $get): array => self::options($get('court_id'), (array) $get('mainPartiesOnly')))
            ->getOptionLabelUsing(fn (Get $get, $value): ?string => $value === self::COURT ? Court::query()->find($get('court_id'))?->name : Party::rememberedName($value))
            ->dehydrateStateUsing(fn (Get $get, $state) => $state === self::COURT ? Court::query()->find($get('court_id'))?->customer()?->getKey() : $state)
            ->placeholder(__('Its court, or its party when it has only one'))
            ->helperText(fn (Get $get, $state, ?Matter $record): string => implode(' ', array_filter([
                blank($state) && ($name = self::unlessChosen($get('court_id'), (array) $get('mainPartiesOnly'), $record)) !== null
                    ? __('If none is chosen: :name.', ['name' => $name]) : null,
                __('For the invoices made from now on. One already made as a draft is changed on the invoice.'),
            ])))
            ->visible(fn (): bool => FeeInvoices::inUse());
    }

    /**
     * The court first, then the parties in their order, then who represents them.
     *
     * @param  array<array-key, mixed>  $rows  the parties' rows as on the form
     * @return array<int|string, string>
     */
    public static function options(mixed $courtId, array $rows): array
    {
        $court = Court::query()->find($courtId);
        $rows = collect($rows)->filter(fn ($row): bool => is_array($row));

        $parties = $rows->pluck('party_id')
            ->concat($rows->flatMap(fn (array $row): array => array_column((array) ($row['representatives'] ?? []), 'party_id')))
            ->filter()->unique()
            ->mapWithKeys(fn ($id): array => [(int) $id => Party::rememberedName($id)])->filter();

        return (($key = self::keyOf($court)) !== null ? [$key => $court->party->name ?? $court->name] : []) + $parties->all();
    }

    /** Another court chosen: invoiced to the one before, now to this one. */
    public static function courtChanged(Get $get, Set $set, mixed $old): void
    {
        $chosen = $get('invoice_party_id');

        if (filled($chosen) && filled($old) && (string) $chosen === (string) self::keyOf(Court::query()->find($old))) {
            $set('invoice_party_id', self::keyOf(Court::query()->find($get('court_id'))));
        }
    }

    /**
     * A party taken off the matter is not invoiced for it: the choice is empty again, unless another row has them.
     *
     * @param  string  $form  the way from the field asked to the form's own
     */
    public static function partyGone(Get $get, Set $set, mixed $partyId, string $form = '', ?string $exceptRow = null): void
    {
        if (blank($partyId) || (string) $get($form.'invoice_party_id') !== (string) $partyId) {
            return;
        }

        $rows = collect((array) $get($form.'mainPartiesOnly'))->except($exceptRow === null ? [] : [$exceptRow])->all();

        if (! array_key_exists((int) $partyId, self::options($get($form.'court_id'), $rows))) {
            $set($form.'invoice_party_id', null);
        }
    }

    private static function keyOf(?Court $court): int|string|null
    {
        return $court?->party_id ?? ($court?->is_invoiced ? self::COURT : null);
    }

    /** @param  array<array-key, mixed>  $rows */
    private static function unlessChosen(mixed $courtId, array $rows, ?Matter $record): ?string
    {
        $invoices = app(FeeInvoices::class);

        if ($last = $record ? $invoices->lastInvoice($record)?->party : null) {
            return $last->name;
        }

        $court = Court::query()->find($courtId);
        $whose = $invoices->whose(
            collect($rows)->filter(fn ($row): bool => is_array($row) && filled($row['party_id'] ?? null))
                ->map(fn (array $row): array => ['party_id' => (int) $row['party_id'], 'type' => $row['type'] ?? null])->values(),
            (bool) $court?->is_invoiced,
        );

        return $whose === FeeInvoices::COURT ? ($court->party->name ?? $court->name) : Party::rememberedName($whose);
    }
}
