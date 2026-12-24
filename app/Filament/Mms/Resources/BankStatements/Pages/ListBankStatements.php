<?php

namespace App\Filament\Mms\Resources\BankStatements\Pages;

use App\Filament\Forms\Components\StatementPdf;
use App\Filament\Mms\Resources\BankStatements\BankStatementResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookFields;
use App\Models\BankStatement;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Services\Accounting\BankReconciliation;
use App\Services\Accounting\BankStatementFile;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ListBankStatements extends ListRecords
{
    protected static string $resource = BankStatementResource::class;

    protected function getHeaderActions(): array
    {
        return [$this->bringInAction(), BookActions::transfer()];
    }

    public function bringInAction(): Action
    {
        $currency = fn (Get $get): string => BookFields::currencyOf($get('ledger_account_id'));

        return Action::make('bringIn')
            ->label(__('Bring in a statement'))
            ->icon('heroicon-o-arrow-up-on-square')
            ->schema([
                BookFields::company(),
                BookFields::moneyAccount(__('Bank or cash account'))->required()->live(),
                FileUpload::make('file')
                    ->label(__('The statement, as Excel or CSV'))
                    ->helperText(__('As the bank\'s website exports it.'))
                    ->storeFiles(false)
                    ->rules(['extensions:xlsx,csv,txt'])
                    // PDF chosen: that is the statement.
                    ->hidden(fn (Get $get): bool => filled($get('pdf'))),
                StatementPdf::make('pdf')
                    ->label(__('Or as PDF'))
                    ->helperText(__('The one the bank sends each month, not a scan. It is read on your computer; a locked one asks for its password here. Without any file, the transactions are added one by one on the next page.')),
                Grid::make(2)->schema([
                    DatePicker::make('starts_on')->label(__('From'))->helperText(__('Empty: its first movement.')),
                    DatePicker::make('ends_on')->label(__('Until'))->helperText(__('Empty: its last movement.')),
                    BookFields::in(BookFields::amount('opening_balance', __('Starts with')), $currency)->helperText(__('Empty: as in the file.')),
                    BookFields::in(BookFields::amount('closing_balance', __('Ends with')), $currency)->helperText(__('Empty: as in the file.')),
                ]),
            ])
            ->authorize(fn (): bool => auth()->user()->can('create', BankStatement::class))
            ->action(function (array $data): void {
                $statement = null;

                if (BookFields::attempt(function () use ($data, &$statement): void {
                    $file = is_array($data['file'] ?? null) ? reset($data['file']) : ($data['file'] ?? null);
                    $read = match (true) {
                        filled($data['pdf'] ?? null) => app(BankStatementFile::class)->readPdf($data['pdf']),
                        $file instanceof TemporaryUploadedFile => app(BankStatementFile::class)->read($file->getRealPath(), strtolower($file->getClientOriginalExtension()) !== 'xlsx'),
                        default => ['lines' => collect(), 'opening' => null, 'closing' => null],
                    };

                    $statement = app(BankReconciliation::class)->bringIn(
                        Company::query()->findOrFail($data['company_id']),
                        LedgerAccount::query()->findOrFail($data['ledger_account_id']),
                        $read['lines'],
                        filled($data['starts_on'] ?? null) ? Carbon::parse($data['starts_on']) : null,
                        filled($data['ends_on'] ?? null) ? Carbon::parse($data['ends_on']) : null,
                        filled($data['opening_balance'] ?? null) ? (float) $data['opening_balance'] : $read['opening'],
                        filled($data['closing_balance'] ?? null) ? (float) $data['closing_balance'] : $read['closing'],
                        auth()->user(),
                    );
                })) {
                    $this->redirect(BankStatementResource::getUrl('view', ['record' => $statement]));
                }
            });
    }
}
