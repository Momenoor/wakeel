<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\Ledger;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Support\BookFields;
use App\Models\Company;
use App\Services\Accounting\BooksReset;
use App\Services\Accounting\QuickBooksFolder;
use App\Services\Accounting\QuickBooksImport as Import;
use App\Services\Backup\BackupStore;
use App\Support\Currency;
use App\Support\PartyNames;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/** Accounting → From QuickBooks: its account list, contacts and trial balance, each exported to Excel, into the books (App\Services\Accounting\QuickBooksImport). */
class QuickBooksImport extends Page
{
    use HasPageShield {
        HasPageShield::canAccess as private shieldCanAccess;
        HasPageShield::shouldRegisterNavigation as private shieldShouldRegisterNavigation;
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-up-on-square-stack';

    protected static ?string $cluster = Ledger::class;

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'quickbooks-import';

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
        return __('From QuickBooks');
    }

    public function getTitle(): string
    {
        return __('From QuickBooks');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('All at once'))
                ->description(__('The account list, both contact lists and the trial balance together: the chart, the parties and a draft of the opening balances, all of it or nothing. Where there are balances in another currency, their list too (other-currencies.csv: name, currency, dirhams).'))
                ->visible(fn (): bool => BackupStore::mayUse())
                ->schema([Actions::make([$this->fillBooksAction])]),
            Section::make('1. '.__('Chart of accounts'))
                ->description(__('QuickBooks: Lists → Chart of Accounts → Account Listing, exported to Excel. The chart takes its numbers and names. Only before anything is entered in the books.'))
                ->schema([Actions::make([$this->importChartAction])]),
            Section::make('2. '.__('Customers and suppliers'))
                ->description(__('The Customer and the Supplier List, with all their columns: the name, address, phone, email, tax registration number and balance are read, any other column is passed over. A party of the same name is used and given what it lacks; the others are added.'))
                ->schema([Actions::make([$this->importContactsAction])]),
            Section::make('3. '.__('Opening balances'))
                ->description(__('The Trial Balance as of the day before the books start, with both contact lists of the same day. A draft voucher is made, to be checked, approved and posted; brought in again, it replaces that draft.'))
                ->schema([Actions::make([$this->importOpeningAction])]),
        ]);
    }

    /** Everything from the files at once, on books emptied first where they are in use. A super admin's, as a backup is. */
    public function fillBooksAction(): Action
    {
        $entries = fn (): int => array_sum(app(BooksReset::class)->rows());

        return Action::make('fillBooks')
            ->label(__('Fill the books'))
            ->icon('heroicon-o-arrow-down-on-square-stack')
            ->authorize(fn (): bool => BackupStore::mayUse())
            ->schema([
                self::file('files', __('QuickBooks files'), 'xlsx,xlsm,csv')
                    ->multiple()
                    ->maxFiles(5),
                Checkbox::make('reset')
                    ->label(__('Empty the books first'))
                    ->helperText(fn (): string => __('Deletes everything entered in the accounting of every company (:count rows): vouchers, invoices, bills, receipts, payments, bank statements, assets, VAT. The chart of accounts, matters with their fees and collections, payroll, customers and suppliers stay. Only a backup made in the last hour brings it back: Settings → System updates.', ['count' => $entries()]))
                    ->visible(fn (): bool => $entries() > 0),
            ])
            ->action(function (array $data): void {
                $done = BookFields::attempt(function () use ($data): void {
                    $reset = app(BooksReset::class);
                    $empty = (bool) ($data['reset'] ?? false);

                    if ($empty) {
                        app(BackupStore::class)->assertRecent();
                    }

                    QuickBooksFolder::put(array_values($data['files']));
                    $empty ? $reset->run($reset->fill(...)) : $reset->fill();
                }, __('The books are filled. Check the draft of the opening balances, then approve and post it.'));

                if ($done) {
                    $this->redirect(JournalVoucherResource::getUrl());
                }
            });
    }

    public function importChartAction(): Action
    {
        return Action::make('importChart')
            ->label(__('Bring in the accounts'))
            ->icon('heroicon-o-list-bullet')
            ->disabled(fn (): bool => ! app(Import::class)->chartIsFree())
            ->tooltip(fn (): ?string => app(Import::class)->chartIsFree() ? null : __('The chart is in use already: accounts are added to it by hand.'))
            ->schema([
                self::file('accounts', __('Account Listing'))
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        BookFields::attempt(function () use ($get, $set): void {
                            $accounts = self::path($get('accounts')) ? app(Import::class)->accounts(self::path($get('accounts'))) : collect();

                            foreach (Import::matchable() as $key => $name) {
                                $set('matches.'.$key, app(Import::class)->suggest($accounts)[$key] ?? null);
                            }
                        });
                    }),
                Section::make(__('Accounts Wakeel posts to by itself'))
                    ->description(__('Each with the QuickBooks account it is. One left empty stays an account of its own.'))
                    ->visible(fn (Get $get): bool => self::path($get('accounts')) !== null)
                    ->schema([
                        Grid::make(2)->schema(fn (): array => collect(Import::matchable())
                            ->map(fn (string $name, string $key): Select => Select::make('matches.'.$key)
                                ->label($name)
                                ->options(fn (Get $get): array => self::choices(self::path($get('accounts'))))
                                ->searchable())
                            ->values()->all()),
                    ]),
            ])
            ->action(fn (array $data) => BookFields::attempt(function () use ($data): void {
                $import = app(Import::class);
                $count = $import->importChart($import->accounts(self::path($data['accounts'])), $data['matches'] ?? []);
                Notification::make()->success()->title(__(':count accounts brought in.', ['count' => $count]))->send();
            }));
    }

    public function importContactsAction(): Action
    {
        return Action::make('importContacts')
            ->label(__('Bring in customers and suppliers'))
            ->icon('heroicon-o-users')
            ->schema([
                self::file('customers', __('Customer Contact List'))->required(false),
                self::file('suppliers', __('Supplier Contact List'))->required(false),
            ])
            ->action(fn (array $data) => BookFields::attempt(function () use ($data): void {
                $import = app(Import::class);
                $added = $used = 0;
                $notes = [];

                foreach (['customers' => true, 'suppliers' => false] as $list => $customers) {
                    if ($path = self::path($data[$list] ?? null)) {
                        $done = $import->importContacts($import->contacts($path, $customers), $customers);
                        $added += $done['added'];
                        $used += count($done['ids']) - $done['added'];
                        $notes = [...$notes, ...$done['notes']];
                    }
                }

                Notification::make()->success()->title(__(':added added, :used already here.', ['added' => $added, 'used' => $used]))->send();
                self::say($notes);
            }));
    }

    public function importOpeningAction(): Action
    {
        return Action::make('importOpening')
            ->label(__('Bring in the opening balances'))
            ->icon('heroicon-o-scale')
            ->schema([
                BookFields::company(),
                self::file('trial', __('Trial balance')),
                self::file('customers', __('Customer Contact List')),
                self::file('suppliers', __('Supplier Contact List')),
                Repeater::make('others')
                    ->label(__('Balances in another currency'))
                    ->helperText(__('Only where the lists have no "Currency" column. Give each name as in the list, and what the trial balance has for it in dirhams.'))
                    ->table([
                        TableColumn::make(__('Name')),
                        TableColumn::make(__('Currency'))->width('30%'),
                        TableColumn::make(__('In dirhams'))->width('25%'),
                    ])
                    ->schema([
                        TextInput::make('name')->label(__('Name'))->required(),
                        Select::make('currency')->label(__('Currency'))->options(Currency::options(foreignOnly: true))->searchable()->required(),
                        TextInput::make('dirhams')->label(__('In dirhams'))->numeric()->minValue(0.01)->required(),
                    ])
                    ->defaultItems(0)
                    ->compact(),
            ])
            ->action(function (array $data): void {
                $done = null;

                if (! BookFields::attempt(function () use ($data, &$done): void {
                    $import = app(Import::class);
                    $trial = $import->trialBalance(self::path($data['trial']));
                    $lists = [$import->contacts(self::path($data['customers']), true), $import->contacts(self::path($data['suppliers']), false)];
                    $given = collect($data['others'] ?? [])->mapWithKeys(fn (array $other): array => [PartyNames::tidy($other['name']) => ['currency' => $other['currency'], 'dirhams' => (string) $other['dirhams']]]);
                    $done = $import->importOpening(Company::query()->findOrFail($data['company_id']), $trial, ...$lists, by: auth()->user(), inOthers: $import->inOthers($trial, $given, ...$lists));
                })) {
                    return;
                }

                self::say($done['notes']);
                $this->redirect(JournalVoucherResource::getUrl('view', ['record' => $done['voucher']]));
            });
    }

    /** @param  list<string>  $notes */
    private static function say(array $notes): void
    {
        foreach ($notes as $note) {
            Notification::make()->warning()->title($note)->persistent()->send();
        }
    }

    private static function file(string $name, string $label, string $extensions = 'xlsx,xlsm'): FileUpload
    {
        return FileUpload::make($name)
            ->label($label)
            // Read, and not kept.
            ->storeFiles(false)
            ->rules(['extensions:'.$extensions])
            ->required();
    }

    private static function path(mixed $state): ?string
    {
        $file = is_array($state) ? reset($state) : $state;

        return $file instanceof TemporaryUploadedFile ? $file->getRealPath() : null;
    }

    /** @return array<string, string> */
    private static function choices(?string $path): array
    {
        static $read = [];

        if ($path === null) {
            return [];
        }

        try {
            return $read[$path] ??= app(Import::class)->accounts($path)
                ->reject(fn (array $account): bool => $account['group'])
                ->map(fn (array $account): string => $account['code'].' — '.$account['name'])->all();
        } catch (RuntimeException) {
            return [];
        }
    }
}
