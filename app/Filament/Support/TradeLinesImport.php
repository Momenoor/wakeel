<?php

namespace App\Filament\Support;

use App\Enums\VatCode;
use App\Models\LedgerAccount;
use App\Models\TradeDocument;
use App\Services\Accounting\TradeLinesFile;
use App\Support\Currency;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** The lines of an invoice or a bill brought in from Excel, onto the form: they are looked over there, then saved. */
final class TradeLinesImport
{
    public static function action(bool $sale): Action
    {
        return Action::make('importLines')
            ->label(__('Lines from Excel'))
            ->icon('heroicon-o-arrow-up-on-square')
            ->color('gray')
            // A credit note has the lines of its invoice.
            ->hidden(fn (?TradeDocument $record): bool => (bool) $record?->kind->reduces())
            ->modalDescription(__('The columns are known by their headings, in any order: item, description, account, quantity, unit price, VAT. Nothing is saved until you save the document.'))
            ->modalSubmitActionLabel(__('Bring in the lines'))
            ->schema([
                FileUpload::make('file')
                    ->label(__('Excel or CSV file'))
                    ->storeFiles(false)
                    ->rules(['extensions:xlsx,csv,txt'])
                    ->required(),
                BookFields::account(__('Account of lines without one'))
                    ->default(fn (): ?int => $sale ? LedgerAccount::query()->where('system_key', 'fee_income')->value('id') : null)
                    ->helperText(__('An item brings its own. Empty: chosen on each line.')),
                Select::make('vat_code')
                    ->label(__('VAT of lines that do not say'))
                    ->options(VatCode::optionsFor($sale))
                    ->default(VatCode::STANDARD->value)
                    ->selectablePlaceholder(false)
                    ->required(),
                Toggle::make('replace')
                    ->label(__('In place of the lines there are now')),
            ])
            ->extraModalFooterActions([
                Action::make('sampleLines')
                    ->label(__('A file to fill'))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(fn () => response()->download(app(TradeLinesFile::class)->sample($sale), $sale ? 'invoice-lines.xlsx' : 'bill-lines.xlsx')->deleteFileAfterSend()),
            ])
            ->action(function (array $data, Action $action, Get $schemaGet, Set $schemaSet) use ($sale): void {
                $file = is_array($data['file']) ? reset($data['file']) : $data['file'];
                $read = null;

                if (! $file instanceof TemporaryUploadedFile || ! BookFields::attempt(function () use (&$read, $file, $data, $sale, $schemaGet): void {
                    $read = app(TradeLinesFile::class)->read(
                        $file->getRealPath(),
                        strtolower($file->getClientOriginalExtension()) !== 'xlsx',
                        $sale,
                        ['account' => filled($data['ledger_account_id'] ?? null) ? (int) $data['ledger_account_id'] : null, 'vat' => BookFields::code($data['vat_code'])],
                        ($schemaGet('currency') ?: Currency::CODE) === Currency::CODE,
                    );
                })) {
                    $action->halt();
                }

                // The empty line a new document starts with is not kept.
                $kept = ($data['replace'] ?? false) ? [] : array_filter(
                    $schemaGet('lines') ?? [],
                    fn (array $line): bool => filled($line['trade_item_id'] ?? null) || filled($line['description'] ?? null) || filled($line['unit_price'] ?? null),
                );
                $schemaSet('lines', [...$kept, ...collect($read['lines'])->mapWithKeys(fn (array $line): array => [(string) Str::uuid() => $line])->all()]);

                Notification::make()
                    ->title(__('Lines brought in: :count', ['count' => count($read['lines'])]))
                    ->body($read['notes'] === [] ? null : new HtmlString(implode('<br>', array_map(e(...), $read['notes']))))
                    ->status($read['notes'] === [] ? 'success' : 'warning')
                    ->duration($read['notes'] === [] ? 6000 : 'persistent')
                    ->send();
            });
    }
}
