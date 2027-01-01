<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Schemas;

use App\Enums\FeeStatus;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Mms\Resources\MoneyEntries\MoneyEntryResource;
use App\Filament\Mms\Resources\TradeDocuments\TradeDocumentResource;
use App\Filament\Support\EntryTable;
use App\Filament\Support\StatusStamp;
use App\Models\MoneyLine;
use App\Models\TradeDocument;
use App\Models\TradeDocumentLine;
use App\Services\Accounting\BookPrint;
use App\Services\Accounting\SupplyEmirate;
use App\Support\Currency;
use App\Support\MatterSearch;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;

class TradeDocumentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                StatusStamp::on(Section::make(fn (TradeDocument $record): string => $record->kind->getLabel().' '.$record->displayNumber())
                    ->schema([
                        TextEntry::make('party.name')
                            ->label(fn (TradeDocument $record): string => $record->kind->isSale() ? __('Customer') : __('Supplier'))
                            ->weight(FontWeight::SemiBold),
                        TextEntry::make('company')->label(__('Company'))->state(fn (TradeDocument $record): string => $record->company->displayName()),
                        TextEntry::make('date')->label(__('Date'))->date(),
                        TextEntry::make('due_date')->label(__('Due date'))->date()->placeholder('—'),
                        TextEntry::make('status')->label(__('Status'))->badge()
                            ->helperText(fn (TradeDocument $record): ?string => $record->is_opening ? __('Owed before the books started') : null),
                        TextEntry::make('payment')->label(__('Payment Status'))->badge()
                            ->state(fn (TradeDocument $record): ?FeeStatus => $record->payment())
                            ->visible(fn (TradeDocument $record): bool => $record->payment() !== null),
                        TextEntry::make('total')->label(__('Total'))->weight(FontWeight::Bold)
                            ->formatStateUsing(fn (TradeDocument $record, $state) => Currency::of($state, $record->currency)),
                        TextEntry::make('base_total')->label(__('In dirhams'))->aed()
                            ->helperText(fn (TradeDocument $record): string => __(':rate dirhams for one :currency', ['rate' => Currency::rate($record->rate), 'currency' => $record->currency]))
                            ->visible(fn (TradeDocument $record): bool => $record->isForeign()),
                        TextEntry::make('still_open')->label(__('Still owed'))
                            ->formatStateUsing(fn (TradeDocument $record, $state) => Currency::of($state, $record->currency))
                            ->state(fn (TradeDocument $record): float => $record->openAmount())
                            ->color(fn ($state): string => (float) $state > 0 ? 'warning' : 'success')
                            ->visible(fn (TradeDocument $record): bool => $record->isPosted() && ! $record->kind->reduces()),
                        TextEntry::make('matter')->label(__('Matter'))->placeholder('—')
                            ->state(fn (TradeDocument $record): ?string => $record->matter ? MatterSearch::label($record->matter, short: true) : null),
                        TextEntry::make('emirate')->label(__('Emirate on the VAT return'))
                            ->state(fn (TradeDocument $record): string => SupplyEmirate::label($record->emirate ?? SupplyEmirate::of($record->party, $record->matter)))
                            ->visible(fn (TradeDocument $record): bool => $record->kind->isSale()),
                        TextEntry::make('template')->label(__('Template'))
                            ->state(fn (TradeDocument $record): string => (string) BookPrint::templateOf($record)->name)
                            ->visible(fn (TradeDocument $record): bool => $record->kind->isSale() && ! $record->is_opening),
                        TextEntry::make('credits')->label(__('Reduces'))->color('primary')
                            ->state(fn (TradeDocument $record): ?string => $record->credits?->displayNumber())
                            ->url(fn (TradeDocument $record): ?string => $record->credits ? TradeDocumentResource::urlOf($record->credits) : null)
                            ->visible(fn (TradeDocument $record): bool => $record->credits !== null),
                        TextEntry::make('voucher')->label(__('Journal voucher'))->color('primary')
                            ->state(fn (TradeDocument $record): ?string => $record->voucher?->number())
                            ->url(fn (TradeDocument $record): ?string => $record->voucher && auth()->user()->can('view', $record->voucher) ? JournalVoucherResource::getUrl('view', ['record' => $record->voucher]) : null)
                            ->visible(fn (TradeDocument $record): bool => $record->voucher !== null),
                        TextEntry::make('reference')->label(__('Reference'))->placeholder('—'),
                        TextEntry::make('creator.name')->label(__('Prepared by'))->placeholder('—'),
                        TextEntry::make('description')->label(__('Description'))->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->columnSpanFull()),

                Section::make(__('Lines'))
                    ->schema([
                        EntryTable::make('rows', [
                            TextEntry::make('description')->label(__('Description'))->weight(EntryTable::totalWeight(...)),
                            TextEntry::make('account')->label(__('Account'))->placeholder(''),
                            TextEntry::make('quantity')->label(__('Quantity'))->placeholder(''),
                            EntryTable::amount('net', __('Before VAT')),
                            TextEntry::make('vat_code')->label(__('VAT'))->placeholder(''),
                            EntryTable::amount('vat', __('VAT amount')),
                            EntryTable::amount('sum', __('Total')),
                        ], ['quantity' => '80px', 'net' => '125px', 'vat_code' => '150px', 'vat' => '125px', 'sum' => '125px'])->state(fn (TradeDocument $record): array => self::rows($record)),
                    ])
                    ->visible(fn (TradeDocument $record): bool => ! $record->is_opening)
                    ->columnSpanFull(),

                Section::make(__('Received, paid and credited'))
                    ->schema([
                        EntryTable::make('settlements', [
                            TextEntry::make('date')->label(__('Date'))->date(),
                            TextEntry::make('number')->label(__('Number'))->color('primary')->url(fn (TextEntry $component): ?string => EntryTable::row($component)['url'] ?? null),
                            TextEntry::make('status')->label(__('Status'))->badge(),
                            TextEntry::make('description')->label(__('Description'))->placeholder('—'),
                            EntryTable::amount('net', __('Amount')),
                        ], ['date' => '115px', 'number' => '150px', 'status' => '140px', 'net' => '125px'])->state(fn (TradeDocument $record): array => self::settlements($record)),
                    ])
                    ->visible(fn (TradeDocument $record): bool => self::settlements($record) !== [])
                    ->columnSpanFull(),
            ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(TradeDocument $document): array
    {
        return [
            ...$document->lines()->with('account')->get()->map(fn (TradeDocumentLine $line): array => [
                'description' => $line->description,
                'account' => $line->account->label(),
                'quantity' => rtrim(rtrim((string) $line->quantity, '0'), '.'),
                'net' => (float) $line->net,
                'vat_code' => $line->vat_code->getLabel().($line->vat_code->hasVat() && ! $line->vat_recoverable ? ' — '.__('not recoverable') : ''),
                'vat' => (float) $line->vat,
                'sum' => $line->total(),
            ])->all(),
            ['description' => __('Total'), 'net' => (float) $document->net, 'vat' => (float) $document->vat, 'sum' => (float) $document->total, 'total' => true],
            ...($document->isForeign() ? [['description' => __('In dirhams'), 'net' => (float) $document->base_net, 'vat' => (float) $document->base_vat, 'sum' => (float) $document->base_total, 'total' => true]] : []),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function settlements(TradeDocument $document): array
    {
        if ($document->kind === TradeDocumentKind::CREDIT_NOTE || $document->kind === TradeDocumentKind::SUPPLIER_CREDIT) {
            return [];
        }

        return $document->moneyLines()->with('entry')->get()
            ->map(fn (MoneyLine $line): array => ['date' => $line->entry->date, 'number' => $line->entry->displayNumber(), 'status' => $line->entry->status, 'description' => $line->entry->description, 'net' => $line->settled(), 'url' => MoneyEntryResource::urlOf($line->entry)])
            ->concat($document->creditNotes()->get()->map(fn (TradeDocument $note): array => ['date' => $note->date, 'number' => $note->displayNumber(), 'status' => $note->status, 'description' => $note->description, 'net' => (float) $note->total, 'url' => TradeDocumentResource::urlOf($note)]))
            ->sortBy('date')->values()->all();
    }
}
