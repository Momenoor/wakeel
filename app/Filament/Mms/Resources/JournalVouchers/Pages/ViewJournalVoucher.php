<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Pages;

use App\Enums\JournalVoucherKind;
use App\Enums\JournalVoucherStatus;
use App\Filament\Concerns\RendersFreshContent;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Support\BookActions;
use App\Models\JournalVoucher;
use App\Services\Accounting\JournalVouchers;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Carbon;
use RuntimeException;

/** @method JournalVoucher getRecord() */
class ViewJournalVoucher extends ViewRecord
{
    use RendersFreshContent;

    protected static string $resource = JournalVoucherResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('submit_for_approval')
                ->label(__('Send for approval'))
                ->icon('heroicon-o-paper-airplane')
                ->color('warning')
                ->requiresConfirmation()
                ->authorize('update')
                ->visible(fn (): bool => $this->getRecord()->isDraft())
                ->action(fn () => $this->runStep(fn (JournalVouchers $vouchers) => $vouchers->submit($this->getRecord()), __('Sent for approval.'))),
            Action::make('approve')
                ->label(__('Approve'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->authorize('approve')
                ->visible(fn (): bool => $this->getRecord()->status === JournalVoucherStatus::AWAITING_APPROVAL)
                ->action(fn () => $this->runStep(fn (JournalVouchers $vouchers) => $vouchers->approve($this->getRecord(), auth()->user()), __('Voucher approved.'))),
            Action::make('post')
                ->label(__('Post'))
                ->icon('heroicon-o-book-open')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription(__('The voucher is numbered and enters the books. After that it cannot be changed or deleted, only reversed.'))
                ->authorize('post')
                ->visible(fn (): bool => $this->getRecord()->status === JournalVoucherStatus::APPROVED)
                ->action(fn () => $this->runStep(fn (JournalVouchers $vouchers) => $vouchers->post($this->getRecord(), auth()->user()), __('Voucher posted.'))),
            Action::make('print')
                ->label(__('Print'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn (): string => route('accounting.journal-voucher.print', $this->getRecord()))
                ->openUrlInNewTab(),
            EditAction::make()
                ->visible(fn (): bool => $this->getRecord()->isDraft()),
            BookActions::more([
                Action::make('return_to_draft')
                    ->label(__('Return to Draft'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->requiresConfirmation()
                    // Its preparer takes it back; its approver sends it back.
                    ->authorize(fn (): bool => auth()->user()->can('Update:JournalVoucher') || auth()->user()->can('Approve:JournalVoucher'))
                    ->visible(fn (): bool => in_array($this->getRecord()->status, [JournalVoucherStatus::AWAITING_APPROVAL, JournalVoucherStatus::APPROVED], true))
                    ->action(fn () => $this->runStep(fn (JournalVouchers $vouchers) => $vouchers->returnToDraft($this->getRecord()), __('Returned to draft.'))),
                Action::make('reverse')
                    ->label(__('Reverse'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->modalDescription(__('A second voucher is posted at once with the debits and credits changed over. Both stay in the books.'))
                    ->schema([
                        DatePicker::make('date')
                            ->label(__('Date'))
                            ->default(fn (): string => max(now()->toDateString(), $this->getRecord()->date->toDateString()))
                            ->minDate(fn (): Carbon => $this->getRecord()->date)
                            ->required()
                            // Opening balances are taken back on their own date.
                            ->hidden(fn (): bool => $this->getRecord()->kind === JournalVoucherKind::OPENING),
                        TextInput::make('reason')
                            ->label(__('Reason'))
                            ->required()
                            ->maxLength(255),
                    ])
                    ->authorize('reverse')
                    ->visible(fn (): bool => $this->getRecord()->isPosted()
                        && $this->getRecord()->kind !== JournalVoucherKind::REVERSAL
                        // An invoice's, a payment's … is taken back from it.
                        && $this->getRecord()->source_type === null
                        && ! $this->getRecord()->reversal()->exists())
                    ->action(fn (array $data) => $this->runStep(
                        fn (JournalVouchers $vouchers) => $vouchers->reverse($this->getRecord(), auth()->user(), Carbon::parse($data['date'] ?? $this->getRecord()->date), $data['reason']),
                        __('Voucher reversed.'),
                    )),
            ]),
        ];
    }

    /** A step of the voucher; what refuses it is told, in its own words. */
    private function runStep(callable $step, string $done): void
    {
        try {
            $step(app(JournalVouchers::class));
        } catch (RuntimeException $refusal) {
            Notification::make()->danger()->title(__('Could not continue'))->body($refusal->getMessage())->persistent()->send();

            return;
        }

        $this->getRecord()->refresh();
        Notification::make()->success()->title($done)->send();
    }
}
