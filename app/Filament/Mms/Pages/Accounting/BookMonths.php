<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\Ledger;
use App\Models\Company;
use App\Services\Accounting\Books;
use App\Services\Accounting\BooksTrial;
use App\Services\Backup\BackupStore;
use App\Support\Dates;
use App\Support\ScreenPermissions;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use RuntimeException;

/** Accounting → Months and closing: each company's books — when they start, and the months closed, in order (App\Services\Accounting\Books). */
class BookMonths extends Page implements HasTable
{
    use HasPageShield {
        HasPageShield::canAccess as private shieldCanAccess;
        HasPageShield::shouldRegisterNavigation as private shieldShouldRegisterNavigation;
    }
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-lock-closed';

    protected static ?string $cluster = Ledger::class;

    protected static ?int $navigationSort = 5;

    public static function canAccess(): bool
    {
        return config('modules.mms_accounting', true) && static::shieldCanAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return config('modules.mms_accounting', true) && static::shieldShouldRegisterNavigation();
    }

    public static function getNavigationLabel(): string
    {
        return __('Months and closing');
    }

    public function getTitle(): string
    {
        return __('Months and closing');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $books = app(Books::class);

        return $table
            ->query(fn () => Company::query()->orderBy('name'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('Company'))
                    ->state(fn (Company $record): string => $record->displayName()),
                TextColumn::make('books_start_on')
                    ->label(__('Books start on'))
                    ->date()
                    ->placeholder(__('Not open')),
                TextColumn::make('books_trial_from')
                    ->label(__('Test period'))
                    ->state(fn (Company $record): ?string => $record->books_trial_from === null ? null : __(':from until :until', ['from' => Dates::date($record->books_trial_from), 'until' => Dates::date($record->books_start_on->copy()->subDay())]))
                    ->description(fn (Company $record): ?string => $record->books_trial_from !== null && $record->booksOpenFrom()->eq($record->books_start_on) ? __('Over: clear it, its entries are still in the balances.') : null)
                    ->color('warning')
                    ->placeholder('—'),
                IconColumn::make('opening')->toggledHiddenOnPhone()
                    ->label(__('Opening balances'))
                    ->state(fn (Company $record): bool => $books->hasOpening($record))
                    ->boolean(),
                TextColumn::make('last_closed')
                    ->label(__('Closed until'))
                    ->state(fn (Company $record): ?string => $books->lastClosed($record))
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('open_books')
                    ->label(__('Open the books'))
                    ->icon('heroicon-o-book-open')
                    ->modalDescription(__('The opening balances are dated the day before. Once the company has a voucher, the date cannot be changed.'))
                    ->schema([
                        DatePicker::make('on')
                            ->label(__('Books start on'))
                            ->default('2027-01-01')
                            ->required(),
                    ])
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::CLOSE_BOOK_MONTH))
                    ->visible(fn (Company $record): bool => $record->books_start_on === null)
                    ->action(fn (Company $record, array $data) => $this->runStep(fn () => $books->start($record, Carbon::parse($data['on'])), __('The books are open.'))),
                Action::make('open_trial')
                    ->label(__('Open a test period'))
                    ->icon('heroicon-o-beaker')
                    ->color('gray')
                    ->modalDescription(fn (Company $record): string => __('Until :until, entries dated from this day on are taken, to try the accounting. Invoices are numbered TEST. Give none of it to anyone: it is cleared before the books are relied on.', ['until' => Dates::date($record->books_start_on->copy()->subDay())]))
                    ->schema([
                        DatePicker::make('from')
                            ->label(__('From'))
                            ->helperText(__('An earlier day lets a bank statement you already have be tried.'))
                            ->default(fn (): string => now()->toDateString())
                            ->maxDate(fn (): string => now()->toDateString())
                            ->required(),
                    ])
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::CLOSE_BOOK_MONTH))
                    ->visible(fn (Company $record): bool => $record->books_trial_from === null && $record->books_start_on?->isFuture() === true)
                    ->action(fn (Company $record, array $data) => $this->runStep(fn () => app(BooksTrial::class)->open($record, Carbon::parse($data['from'])), __('The test period is open.'))),
                Action::make('clear_trial')
                    ->label(__('Clear the test period'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (Company $record): string => __('Deletes the :count entries dated before :date: vouchers, invoices, bills, receipts, payments and bank statements, and closes the test period. The opening balances, the chart, the matters with their fees and collections, and what is dated from :date on stay. Only a backup made in the last hour brings it back: Settings → System updates.', ['count' => app(BooksTrial::class)->count($record), 'date' => Dates::date($record->books_start_on)]))
                    // A super admin's, as a backup is.
                    ->authorize(fn (): bool => BackupStore::mayUse())
                    ->visible(fn (Company $record): bool => $record->books_trial_from !== null)
                    ->action(fn (Company $record) => $this->runStep(function () use ($record): void {
                        $trial = app(BooksTrial::class);

                        if ($trial->count($record) > 0) {
                            app(BackupStore::class)->assertRecent();
                        }
                        $trial->clear($record);
                    }, __('The test period is cleared.'))),
                Action::make('close_month')
                    ->label(fn (Company $record): string => __('Close :month', ['month' => $books->nextToClose($record)]))
                    ->icon('heroicon-o-lock-closed')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(__('Nothing can be posted, changed or reversed in a closed month.'))
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::CLOSE_BOOK_MONTH))
                    ->visible(fn (Company $record): bool => $record->books_start_on !== null)
                    ->action(fn (Company $record) => $this->runStep(fn () => $books->closeNext($record, auth()->user()), __('Month closed.'))),
                Action::make('reopen_month')
                    ->label(fn (Company $record): string => __('Reopen :month', ['month' => $books->lastClosed($record)]))
                    ->icon('heroicon-o-lock-open')
                    ->color('danger')
                    ->schema([
                        TextInput::make('reason')
                            ->label(__('Reason'))
                            ->required()
                            ->maxLength(255),
                    ])
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::REOPEN_BOOK_MONTH))
                    ->visible(fn (Company $record): bool => $books->lastClosed($record) !== null)
                    ->action(fn (Company $record, array $data) => $this->runStep(fn () => $books->reopenLast($record, auth()->user(), $data['reason']), __('Month reopened.'))),
            ]);
    }

    private function runStep(callable $step, string $done): void
    {
        try {
            $step();
        } catch (RuntimeException $refusal) {
            Notification::make()->danger()->title(__('Could not continue'))->body($refusal->getMessage())->persistent()->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }
}
