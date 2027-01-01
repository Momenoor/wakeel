<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Schemas;

use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Support\EntryTable;
use App\Filament\Support\StatusStamp;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Support\Currency;
use App\Support\MatterSearch;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class JournalVoucherInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                StatusStamp::on(Section::make(fn (JournalVoucher $record): string => $record->kind->getLabel().' '.$record->number())
                    ->schema([
                        TextEntry::make('company')
                            ->label(__('Company'))
                            ->state(fn (JournalVoucher $record): string => $record->company->displayName()),
                        TextEntry::make('date')
                            ->label(__('Date'))
                            ->date(),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge(),
                        TextEntry::make('reference')
                            ->label(__('Reference'))
                            ->placeholder('—'),
                        TextEntry::make('description')
                            ->label(__('Description'))
                            ->columnSpanFull(),
                        self::by('creator', __('Prepared by'), 'created_at'),
                        self::by('approver', __('Approved by'), 'approved_at'),
                        self::by('poster', __('Posted by'), 'posted_at'),
                        self::other('reverses', __('Reverses')),
                        self::other('reversal', __('Reversed by')),
                    ])
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->columnSpanFull()),

                Section::make(__('Lines'))
                    ->schema([
                        EntryTable::make('rows', [
                            TextEntry::make('account')->label(__('Account'))->weight(EntryTable::totalWeight(...)),
                            TextEntry::make('description')->label(__('Description'))->placeholder('—'),
                            TextEntry::make('matter')->label(__('Matter'))->placeholder('—'),
                            TextEntry::make('party')->label(__('Party'))->placeholder('—'),
                            EntryTable::amount('debit', __('Debit')),
                            EntryTable::amount('credit', __('Credit')),
                            TextEntry::make('foreign')->label(__('In its currency'))->placeholder('')->alignEnd()->extraAttributes(['class' => 'tabular-nums']),
                        ], ['debit' => '125px', 'credit' => '125px', 'foreign' => '130px'])->state(fn (JournalVoucher $record): array => self::rows($record)),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /** @return list<array<string, mixed>> */
    public static function rows(JournalVoucher $voucher): array
    {
        $voucher->load(['lines.account', 'lines.matter', 'lines.party']);

        return [
            ...$voucher->lines->map(fn (JournalLine $line): array => [
                'account' => $line->account->label(),
                'description' => $line->description,
                'matter' => $line->matter ? MatterSearch::label($line->matter, short: true) : null,
                'party' => $line->party?->name,
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'foreign' => $line->currency ? Currency::plain($line->currency_amount, $line->currency) : null,
            ])->all(),
            ['account' => __('Total'), 'debit' => $voucher->totalDebit(), 'credit' => $voucher->totalCredit(), 'total' => true],
        ];
    }

    private static function by(string $relation, string $label, string $at): TextEntry
    {
        return TextEntry::make($relation.'.name')
            ->label($label)
            ->placeholder('—')
            ->hint(fn (JournalVoucher $record): ?string => $record->{$relation} ? $record->{$at}?->diffForHumans() : null);
    }

    private static function other(string $relation, string $label): TextEntry
    {
        return TextEntry::make($relation)
            ->label($label)
            ->state(fn (JournalVoucher $record): ?string => $record->{$relation}?->number())
            ->url(fn (JournalVoucher $record): ?string => $record->{$relation} ? JournalVoucherResource::getUrl('view', ['record' => $record->{$relation}]) : null)
            ->color('primary')
            ->visible(fn (JournalVoucher $record): bool => $record->{$relation} !== null);
    }
}
