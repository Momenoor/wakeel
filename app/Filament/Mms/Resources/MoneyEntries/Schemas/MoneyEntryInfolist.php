<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Schemas;

use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Mms\Resources\TradeDocuments\TradeDocumentResource;
use App\Filament\Support\EntryTable;
use App\Filament\Support\StatusStamp;
use App\Models\MoneyEntry;
use App\Models\MoneyLine;
use App\Support\Currency;
use App\Support\MatterSearch;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;

class MoneyEntryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                StatusStamp::on(Section::make(fn (MoneyEntry $record): string => $record->kind->getLabel().' '.$record->displayNumber())
                    ->schema([
                        TextEntry::make('amount')->label(__('Amount'))->weight(FontWeight::Bold)
                            ->formatStateUsing(fn (MoneyEntry $record, $state) => Currency::of($state, $record->currency))
                            ->helperText(fn (MoneyEntry $record): ?string => (float) $record->amount === 0.0 ? __('No money moved.') : null),
                        TextEntry::make('base_amount')->label(__('In dirhams'))->aed()
                            ->helperText(fn (MoneyEntry $record): string => __(':rate dirhams for one :currency', ['rate' => Currency::rate($record->rate), 'currency' => $record->currency]))
                            ->visible(fn (MoneyEntry $record): bool => $record->isForeign()),
                        TextEntry::make('party.name')->label(__('Party'))->placeholder('—'),
                        TextEntry::make('date')->label(__('Date'))->date(),
                        TextEntry::make('status')->label(__('Status'))->badge(),
                        TextEntry::make('account')->label(__('Bank or cash account'))->placeholder('—')
                            ->state(fn (MoneyEntry $record): ?string => $record->account?->label()),
                        TextEntry::make('method')->label(__('Method')),
                        TextEntry::make('reference')->label(__('Cheque or transfer number'))->placeholder('—'),
                        TextEntry::make('company')->label(__('Company'))->state(fn (MoneyEntry $record): string => $record->company->displayName()),
                        TextEntry::make('matter')->label(__('Matter'))->placeholder('—')
                            ->state(fn (MoneyEntry $record): ?string => $record->matter ? MatterSearch::label($record->matter, short: true) : null),
                        TextEntry::make('voucher')->label(__('Journal voucher'))->color('primary')
                            ->state(fn (MoneyEntry $record): ?string => $record->voucher?->number())
                            ->url(fn (MoneyEntry $record): ?string => $record->voucher && auth()->user()->can('view', $record->voucher) ? JournalVoucherResource::getUrl('view', ['record' => $record->voucher]) : null)
                            ->visible(fn (MoneyEntry $record): bool => $record->voucher !== null),
                        TextEntry::make('creator.name')->label(__('Prepared by'))->placeholder('—'),
                        TextEntry::make('approver.name')->label(__('Approved by'))->visible(fn (MoneyEntry $record): bool => $record->approver !== null),
                        TextEntry::make('description')->label(__('Description'))->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->columnSpanFull()),

                Section::make(__('Lines'))
                    ->schema([
                        EntryTable::make('rows', [
                            TextEntry::make('for')->label(__('For'))->weight(EntryTable::totalWeight(...))->url(fn (TextEntry $component): ?string => EntryTable::row($component)['url'] ?? null),
                            TextEntry::make('description')->label(__('Description'))->placeholder('—'),
                            TextEntry::make('party')->label(__('Party'))->placeholder('—'),
                            EntryTable::amount('net', __('Amount')),
                            TextEntry::make('vat_code')->label(__('VAT'))->placeholder(''),
                            EntryTable::amount('vat', __('VAT amount')),
                            EntryTable::amount('sum', __('Total')),
                        ], ['net' => '125px', 'vat_code' => '150px', 'vat' => '125px', 'sum' => '125px'])->state(fn (MoneyEntry $record): array => self::rows($record)),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(MoneyEntry $entry): array
    {
        $lines = $entry->lines()->with(['account', 'document.party', 'party'])->get();

        return [
            ...$lines->map(fn (MoneyLine $line): array => [
                'for' => $line->document ? $line->document->kind->getLabel().' '.$line->document->displayNumber() : $line->account?->label(),
                'url' => $line->document ? TradeDocumentResource::urlOf($line->document) : null,
                'description' => trim($line->description.($line->counter_amount !== null ? ' ('.Currency::plain($line->counter_amount, $line->document?->currency ?? $line->account?->currency).')' : '')) ?: null,
                'party' => $line->document?->party->name ?? $line->party?->name,
                'net' => (float) $line->net,
                'vat_code' => $line->document ? null : $line->vat_code->getLabel(),
                'vat' => (float) $line->vat,
                'sum' => $line->total(),
            ])->all(),
            ['for' => __('Total'), 'net' => (float) $lines->sum('net'), 'vat' => (float) $lines->sum(fn (MoneyLine $line): float => (float) $line->vat), 'sum' => (float) $entry->amount, 'total' => true],
        ];
    }
}
