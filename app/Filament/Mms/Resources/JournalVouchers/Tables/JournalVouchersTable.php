<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Tables;

use App\Enums\JournalVoucherKind;
use App\Enums\JournalVoucherStatus;
use App\Models\Company;
use App\Models\JournalVoucher;
use App\Support\ReportDateRangeFilter;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class JournalVouchersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['company', 'creator'])->withSum('lines as total', 'debit')->withExists('reversal'))
            ->columns([
                TextColumn::make('sequence')
                    ->label(__('Number'))
                    ->state(fn (JournalVoucher $record): string => $record->number())
                    ->description(fn (JournalVoucher $record): ?string => $record->reversal_exists ? __('Reversed') : null)
                    // "JV-2027-0012", "2027-12" or the number alone.
                    ->searchable(query: function (Builder $query, string $search): void {
                        $numbers = preg_match_all('/\d+/', $search, $found) ? array_map(intval(...), $found[0]) : [];

                        match (count($numbers)) {
                            1 => $query->where('sequence', $numbers[0]),
                            2 => $query->where('year', $numbers[0])->where('sequence', $numbers[1]),
                            default => $query->whereRaw('1 = 0'),
                        };
                    }),
                TextColumn::make('date')
                    ->label(__('Date'))
                    ->date()
                    ->sortable(),
                TextColumn::make('company.name')->toggledHiddenOnPhone()
                    ->label(__('Company'))
                    ->state(fn (JournalVoucher $record): string => $record->company->displayName()),
                TextColumn::make('kind')->toggledHiddenOnPhone()
                    ->label(__('Kind')),
                TextColumn::make('description')->toggledHiddenOnPhone()
                    ->label(__('Description'))
                    ->description(fn (JournalVoucher $record): ?string => $record->reference)
                    ->searchable(['description', 'reference'])
                    ->limit(70)
                    ->wrap(),
                TextColumn::make('total')
                    ->label(__('Amount'))
                    ->aed()
                    ->alignEnd(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge(),
                TextColumn::make('creator.name')->toggledHiddenOnPhone()
                    ->label(__('Prepared by'))
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('date')->orderByDesc('id'))
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(JournalVoucherStatus::class),
                SelectFilter::make('company_id')
                    ->label(__('Company'))
                    ->options(fn (): array => Company::withBooks()),
                SelectFilter::make('kind')
                    ->label(__('Kind'))
                    ->options(JournalVoucherKind::class),
                ReportDateRangeFilter::make(column: 'journal_vouchers.date', label: __('Period'), name: 'period'),
            ])
            ->recordActions([
                ViewAction::make()->iconButton(),
                Action::make('print')
                    ->label(__('Print'))
                    ->icon('heroicon-o-printer')
                    ->iconButton()
                    ->color('gray')
                    ->url(fn (JournalVoucher $record): string => route('accounting.journal-voucher.print', $record))
                    ->openUrlInNewTab(),
                EditAction::make()->iconButton()->visible(fn (JournalVoucher $record): bool => $record->isDraft()),
                DeleteAction::make()->iconButton()->visible(fn (JournalVoucher $record): bool => $record->isDraft()),
            ])
            ->emptyStateHeading(__('No journal vouchers yet'));
    }
}
