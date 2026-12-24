<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Pages;

use App\Enums\MoneyEntryKind;
use App\Filament\Concerns\RendersFreshContent;
use App\Filament\Mms\Resources\MoneyEntries\MoneyEntryResource;
use App\Filament\Support\BookFields;
use App\Models\MoneyEntry;
use App\Models\TradeDocument;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\TradeDocuments;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** @method TradeDocument getRecord() */
abstract class ViewTradeDocument extends ViewRecord
{
    use RendersFreshContent;

    protected function getHeaderActions(): array
    {
        $sale = static::getResource()::sale();
        $record = fn (): TradeDocument => $this->getRecord();
        $owed = fn (): bool => $record()->openAmount() > 0;

        return [
            Action::make('post')
                ->label($sale ? __('Issue') : __('Post'))
                ->icon('heroicon-o-book-open')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription($sale
                    ? __('It is numbered and enters the books. After that it cannot be changed or cancelled, only reduced by a credit note.')
                    : __('It enters the books. After that it cannot be changed, only cancelled or reduced by a credit note.'))
                ->authorize('post')
                ->visible(fn (): bool => $record()->isDraft())
                ->action(fn () => $this->attempt(fn () => app(TradeDocuments::class)->post($record(), auth()->user()), $sale ? __('Issued.') : __('Posted.'))),
            Action::make('settle')
                ->label($sale ? __('Record a receipt') : __('Pay'))
                ->icon('heroicon-o-banknotes')
                ->color('success')
                ->modalDescription($sale ? null : __('The payment is sent for approval.'))
                ->schema([
                    BookFields::amount('amount', __('Amount'))->default(fn (): float => $record()->openAmount())->minValue(0.01)->required(),
                    DatePicker::make('date')->label(__('Date'))->default(now())->required(),
                    BookFields::moneyAccount($sale ? __('Received in') : __('Paid from'))->required(),
                    BookFields::method(),
                    TextInput::make('reference')->label(__('Cheque or transfer number'))->maxLength(255),
                ])
                ->authorize(fn (): bool => auth()->user()->can('Create:MoneyEntry') && (! $sale || auth()->user()->can('Post:MoneyEntry')))
                ->visible($owed)
                ->action(function (array $data) use ($sale, $record): void {
                    $entry = null;

                    if (BookFields::attempt(function () use ($data, $sale, $record, &$entry): void {
                        $entry = DB::transaction(function () use ($data, $sale, $record): MoneyEntry {
                            $entry = MoneyEntry::create([
                                ...$record()->only(['company_id', 'party_id', 'matter_id']),
                                ...collect($data)->only(['date', 'ledger_account_id', 'method', 'reference'])->all(),
                                'kind' => $sale ? MoneyEntryKind::RECEIPT : MoneyEntryKind::PAYMENT,
                                'description' => $record()->displayNumber(),
                            ]);
                            $entry->lines()->create(['trade_document_id' => $record()->getKey(), 'matter_id' => $record()->matter_id, 'net' => $data['amount']]);

                            return $sale ? app(MoneyEntries::class)->post($entry, auth()->user()) : app(MoneyEntries::class)->submit($entry);
                        });
                    }, $sale ? __('Receipt recorded.') : __('Sent for approval.'))) {
                        $this->redirect(MoneyEntryResource::urlOf($entry));
                    }
                }),
            Action::make('use_advance')
                ->label(__('Use what was paid ahead'))
                ->icon('heroicon-o-arrows-right-left')
                ->color('info')
                ->schema([
                    BookFields::amount('amount', __('Amount'))->default(fn (): float => min($record()->openAmount(), $this->advance()))->minValue(0.01)->required(),
                    DatePicker::make('date')->label(__('Date'))->default(now())->required(),
                ])
                ->authorize(fn (): bool => auth()->user()->can('Post:MoneyEntry'))
                ->visible(fn (): bool => $sale && $owed() && $this->advance() > 0)
                ->action(fn (array $data) => $this->attempt(fn () => app(MoneyEntries::class)->useAdvance($record(), (float) $data['amount'], Carbon::parse($data['date']), auth()->user()), __('Receipt recorded.'))),
            Action::make('print')
                ->label(__('Print'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(fn (): bool => $sale && ! $record()->is_opening)
                ->url(fn (): string => route('accounting.tax-invoice.print', $record()))
                ->openUrlInNewTab(),
            EditAction::make()
                ->visible(fn (): bool => $record()->isDraft()),
            ActionGroup::make([
                Action::make('credit')
                    ->label($sale ? __('Credit note') : __('Supplier credit note'))
                    ->icon('heroicon-o-receipt-refund')
                    ->requiresConfirmation()
                    ->modalDescription(__('A draft with the same lines is made: leave on it only what is credited, then post it.'))
                    ->authorize(fn (): bool => auth()->user()->can('Create:TradeDocument'))
                    ->visible(fn (): bool => $record()->isPosted() && ! $record()->kind->reduces())
                    ->action(function () use ($record): void {
                        $note = null;

                        if (BookFields::attempt(function () use ($record, &$note): void {
                            $note = app(TradeDocuments::class)->draftCredit($record());
                        })) {
                            $this->redirect(static::getResource()::getUrl('edit', ['record' => $note]));
                        }
                    }),
                Action::make('write_off')
                    ->label(__('Write off'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->modalDescription(__('What the customer will not pay becomes an expense (bad debts). Its VAT stays as invoiced.'))
                    ->schema([
                        BookFields::amount('amount', __('Amount'))->default(fn (): float => $record()->openAmount())->minValue(0.01)->required(),
                        DatePicker::make('date')->label(__('Date'))->default(now())->required(),
                        TextInput::make('reason')->label(__('Reason'))->required()->maxLength(200),
                    ])
                    // A manager's to give up.
                    ->authorize(fn (): bool => auth()->user()->can('Approve:MoneyEntry'))
                    ->visible(fn (): bool => $sale && $owed())
                    ->action(fn (array $data) => $this->attempt(fn () => app(MoneyEntries::class)->writeOff($record(), (float) $data['amount'], Carbon::parse($data['date']), $data['reason'], auth()->user()), __('Written off.'))),
                Action::make('cancel_document')
                    ->label(__('Cancel it'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->modalDescription(__('A second voucher takes its own back. Both stay in the books.'))
                    ->schema([
                        DatePicker::make('date')->label(__('Date'))->default(fn (): string => max(now()->toDateString(), $record()->date->toDateString()))->minDate(fn (): Carbon => $record()->date)->required(),
                        TextInput::make('reason')->label(__('Reason'))->required()->maxLength(255),
                    ])
                    ->authorize('cancel')
                    ->visible(fn (): bool => ! $sale && $record()->isPosted() && ! $record()->is_opening)
                    ->action(fn (array $data) => $this->attempt(fn () => app(TradeDocuments::class)->cancel($record(), auth()->user(), Carbon::parse($data['date']), $data['reason']), __('Cancelled.'))),
            ]),
        ];
    }

    private function advance(): float
    {
        return app(MoneyEntries::class)->advanceOf((int) $this->getRecord()->company_id, (int) $this->getRecord()->party_id);
    }

    private function attempt(callable $step, string $done): void
    {
        if (BookFields::attempt($step, $done)) {
            $this->getRecord()->refresh();
        }
    }
}
