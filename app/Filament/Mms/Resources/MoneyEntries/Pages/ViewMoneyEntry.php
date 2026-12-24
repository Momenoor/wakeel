<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Pages;

use App\Enums\BookEntryStatus;
use App\Enums\MoneyEntryKind;
use App\Filament\Concerns\RendersFreshContent;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookFields;
use App\Models\MoneyEntry;
use App\Services\Accounting\MoneyEntries;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Carbon;

/** @method MoneyEntry getRecord() */
abstract class ViewMoneyEntry extends ViewRecord
{
    use RendersFreshContent;

    protected function getHeaderActions(): array
    {
        $payment = static::getResource()::kind() === MoneyEntryKind::PAYMENT;
        $is = fn (BookEntryStatus ...$statuses): bool => in_array($this->getRecord()->status, $statuses, true);

        return [
            Action::make('submit_for_approval')
                ->label(__('Send for approval'))
                ->icon('heroicon-o-paper-airplane')
                ->color('warning')
                ->requiresConfirmation()
                ->authorize('update')
                ->visible(fn (): bool => $payment && $is(BookEntryStatus::DRAFT))
                ->action(fn () => $this->runStep(fn (MoneyEntries $money) => $money->submit($this->getRecord()), __('Sent for approval.'))),
            Action::make('approve')
                ->label(__('Approve'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->authorize('approve')
                ->visible(fn (): bool => $is(BookEntryStatus::AWAITING_APPROVAL))
                ->action(fn () => $this->runStep(fn (MoneyEntries $money) => $money->approve($this->getRecord(), auth()->user()), __('Payment approved.'))),
            Action::make('post')
                ->label(__('Post'))
                ->icon('heroicon-o-book-open')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription(__('It is numbered and enters the books. After that it cannot be changed, only cancelled.'))
                ->authorize('post')
                ->visible(fn (): bool => $is($payment ? BookEntryStatus::APPROVED : BookEntryStatus::DRAFT))
                ->action(fn () => $this->runStep(fn (MoneyEntries $money) => $money->post($this->getRecord(), auth()->user()), __('Posted.'))),
            Action::make('print')
                ->label(__('Print'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                // A receipt as it is given to who paid; a payment, its voucher.
                ->visible(fn (): bool => ! $payment || ($this->getRecord()->voucher !== null && auth()->user()->can('view', $this->getRecord()->voucher)))
                ->url(fn (): string => $payment
                    ? route('accounting.journal-voucher.print', ['voucher' => $this->getRecord()->journal_voucher_id])
                    : route('accounting.receipt.print', $this->getRecord()))
                ->openUrlInNewTab(),
            EditAction::make()
                ->visible(fn (): bool => $is(BookEntryStatus::DRAFT)),
            BookActions::more([
                Action::make('return_to_draft')
                    ->label(__('Return to Draft'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->requiresConfirmation()
                    // Its preparer takes it back; its approver sends it back.
                    ->authorize(fn (): bool => auth()->user()->can('Update:MoneyEntry') || auth()->user()->can('Approve:MoneyEntry'))
                    ->visible(fn (): bool => $is(BookEntryStatus::AWAITING_APPROVAL, BookEntryStatus::APPROVED))
                    ->action(fn () => $this->runStep(fn (MoneyEntries $money) => $money->returnToDraft($this->getRecord()), __('Returned to draft.'))),
                Action::make('cancel_entry')
                    ->label(__('Cancel it'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->modalDescription(__('A second voucher takes its own back. Both stay in the books, and what it settled is owed again.'))
                    ->schema([
                        DatePicker::make('date')->label(__('Date'))->default(fn (): string => max(now()->toDateString(), $this->getRecord()->date->toDateString()))->minDate(fn (): Carbon => $this->getRecord()->date)->required(),
                        TextInput::make('reason')->label(__('Reason'))->required()->maxLength(255),
                    ])
                    ->authorize('cancel')
                    ->visible(fn (): bool => $is(BookEntryStatus::POSTED))
                    ->action(fn (array $data) => $this->runStep(fn (MoneyEntries $money) => $money->cancel($this->getRecord(), auth()->user(), Carbon::parse($data['date']), $data['reason']), __('Cancelled.'))),
            ]),
        ];
    }

    private function runStep(callable $step, string $done): void
    {
        if (BookFields::attempt(fn () => $step(app(MoneyEntries::class)), $done)) {
            $this->getRecord()->refresh();
        }
    }
}
