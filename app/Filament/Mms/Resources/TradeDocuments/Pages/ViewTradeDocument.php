<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Pages;

use App\Enums\CreditReason;
use App\Enums\MoneyMethod;
use App\Enums\TradeDocumentKind;
use App\Filament\Concerns\RendersFreshContent;
use App\Filament\Mms\Resources\MoneyEntries\MoneyEntryResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookFields;
use App\Filament\Support\InvoiceTemplateField;
use App\Models\LedgerAccount;
use App\Models\LetterTemplate;
use App\Models\MoneyEntry;
use App\Models\TradeDocument;
use App\Services\Accounting\EInvoice;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\MoneyEntries;
use App\Services\Accounting\TradeDocuments;
use App\Support\Currency;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
                    BookFields::in(BookFields::amount('amount', __('Settled of it')), fn (): string => $record()->currency)->default(fn (): float => $record()->openAmount())->minValue(0.01)->required()
                        ->live(onBlur: true)->afterStateUpdated(fn (Get $get, Set $set) => $this->fillMoney($get, $set)),
                    DatePicker::make('date')->label(__('Date'))->default(now())->required()
                        ->live(onBlur: true)->afterStateUpdated(fn (Get $get, Set $set) => $this->fillMoney($get, $set)),
                    BookFields::moneyAccount($sale ? __('Received in') : __('Paid from'))->required()
                        ->live()->afterStateUpdated(fn (Get $get, Set $set) => $this->fillMoney($get, $set)),
                    // The account is in another currency than the document: what the bank shows.
                    BookFields::in(BookFields::amount('moved', $sale ? __('Arrived in the account') : __('Left the account')), fn (Get $get): string => BookFields::currencyOf($get('ledger_account_id')))
                        ->minValue(0.01)
                        ->visible(fn (Get $get): bool => filled($get('ledger_account_id')) && BookFields::currencyOf($get('ledger_account_id')) !== $record()->currency)
                        ->required(),
                    BookFields::rate(fn (Get $get): string => BookFields::currencyOf($get('ledger_account_id')))
                        ->helperText(__('What the money was worth the day it moved.')),
                    BookFields::method(),
                    TextInput::make('reference')->label(__('Cheque or transfer number'))->maxLength(255),
                ])
                ->authorize(fn (): bool => auth()->user()->can('Create:MoneyEntry') && (! $sale || auth()->user()->can('Post:MoneyEntry')))
                ->visible($owed)
                ->action(function (array $data) use ($sale, $record): void {
                    $entry = null;

                    if (BookFields::attempt(function () use ($data, $sale, $record, &$entry): void {
                        $entry = DB::transaction(function () use ($data, $sale, $record): MoneyEntry {
                            $entry = app(MoneyEntries::class)->draftOn(
                                $record(),
                                LedgerAccount::query()->findOrFail($data['ledger_account_id']),
                                (float) $data['amount'],
                                isset($data['moved']) ? (float) $data['moved'] : null,
                                isset($data['rate']) ? (float) $data['rate'] : null,
                                $data['method'] instanceof MoneyMethod ? $data['method'] : MoneyMethod::from($data['method']),
                                Carbon::parse($data['date']),
                                $data['reference'] ?? null,
                            );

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
                    BookFields::in(BookFields::amount('amount', __('Amount')), fn (): string => $record()->currency)->default(fn (): float => min($record()->openAmount(), $this->advance()))->minValue(0.01)->required(),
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
            BookActions::more([
                Action::make('template')
                    ->label(__('Choose the template'))
                    ->icon('heroicon-o-paint-brush')
                    ->modalDescription(__('The design and the bank details it is printed with. Its number and figures stay as they are.'))
                    ->schema([InvoiceTemplateField::make($record)])
                    ->fillForm(fn (): array => ['letter_template_id' => $record()->letter_template_id])
                    ->authorize(fn (): bool => auth()->user()->can('Update:TradeDocument'))
                    ->visible(fn (): bool => $sale && ! $record()->is_opening)
                    ->action(fn (array $data) => $this->attempt(fn () => app(TradeDocuments::class)->useTemplate($record(), LetterTemplate::query()->find($data['letter_template_id'] ?? null)), __('Saved.'))),
                $this->eInvoiceAction()->visible(fn (): bool => $sale && $record()->isPosted() && ! $record()->is_opening),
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
                        BookFields::in(BookFields::amount('amount', __('Amount')), fn (): string => $record()->currency)->default(fn (): float => $record()->openAmount())->minValue(0.01)->required(),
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

    /** The electronic invoice: what it still needs, or its file. */
    private function eInvoiceAction(): Action
    {
        $problems = fn (): array => app(EInvoice::class)->problems($this->getRecord());

        return Action::make('e_invoice')
            ->label(__('Electronic invoice'))
            ->icon('heroicon-o-code-bracket-square')
            ->color('gray')
            ->modalDescription(__('The file an accredited provider sends to the customer and reports to the tax authority. Wakeel sends it nowhere: the office has no provider yet.'))
            ->schema(fn (): array => [
                Select::make('credit_reason')
                    ->label(__('Why it is credited, by the VAT law'))
                    ->options(CreditReason::class)
                    ->visible(fn (): bool => $this->getRecord()->kind === TradeDocumentKind::CREDIT_NOTE && $this->getRecord()->credit_reason === null && auth()->user()->can('Create:TradeDocument'))
                    ->required(),
                ...array_map(fn (string $problem): Text => Text::make($problem)->color('warning'), $problems()),
            ])
            ->modalSubmitActionLabel(__('Download the file'))
            ->action(function (array $data): ?StreamedResponse {
                $document = $this->getRecord();

                if (filled($data['credit_reason'] ?? null)) {
                    $document->credit_reason = $data['credit_reason'];
                    $document->saveQuietly();
                }

                $xml = null;
                BookFields::attempt(function () use ($document, &$xml): void {
                    $xml = app(EInvoice::class)->xml($document);
                });

                return $xml === null ? null : response()->streamDownload(fn () => print ($xml), app(EInvoice::class)->fileName($document), ['Content-Type' => 'application/xml']);
            });
    }

    private function advance(): float
    {
        return app(MoneyEntries::class)->advanceOf((int) $this->getRecord()->company_id, (int) $this->getRecord()->party_id, $this->getRecord()->currency);
    }

    /** The rate of the day, and what the amount is in the account's currency at it. */
    private function fillMoney(Get $get, Set $set): void
    {
        $rates = app(ExchangeRates::class);
        $day = BookFields::day($get('date'));
        $currency = BookFields::currencyOf($get('ledger_account_id'));
        $rate = $rates->on($currency, $day);
        $set('rate', $rate === null ? null : Currency::rate($rate));
        $set('moved', $currency === $this->getRecord()->currency ? null : $rates->convert((float) $get('amount'), $this->getRecord()->currency, $currency, $day));
    }

    private function attempt(callable $step, string $done): void
    {
        if (BookFields::attempt($step, $done)) {
            $this->getRecord()->refresh();
        }
    }
}
