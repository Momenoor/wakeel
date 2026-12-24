<?php

namespace App\Filament\Mms\Resources\Companies\Schemas;

use App\Enums\SignatureStampKind;
use App\Filament\Support\BookFields;
use App\Filament\Support\EInvoiceFields;
use App\Models\Company;
use App\Models\PayrollRun;
use App\Models\SignatureStamp;
use App\Services\Accounting\VatReturns;
use App\Support\Currency;
use App\Support\ScreenPermissions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class CompanyForm
{
    /**
     * Its names, in English and Arabic — the company's own form, and a company added from an employee's sponsor.
     *
     * @return list<TextInput>
     */
    public static function nameFields(): array
    {
        return [
            TextInput::make('name')
                ->label(__('Name in English'))
                ->required()
                ->maxLength(255),
            TextInput::make('name_ar')
                ->label(__('Name in Arabic'))
                ->extraInputAttributes(['dir' => 'rtl'])
                ->maxLength(255),
        ];
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Company'))
                    ->schema(self::nameFields())
                    ->columns(2),

                Section::make(__('Trade licence'))
                    ->schema([
                        TextInput::make('trade_license_no')
                            ->label(__('Licence number'))
                            ->maxLength(255),
                        TextInput::make('license_authority')
                            ->label(__('Issued by'))
                            ->placeholder(__('Department of Economy, a free zone …'))
                            ->maxLength(255),
                        DatePicker::make('trade_license_start')
                            ->label(__('Start date')),
                        DatePicker::make('trade_license_expiry')
                            ->label(__('Expiry date'))
                            ->afterOrEqual('trade_license_start'),
                    ])->columns(2),

                Section::make(__('Establishment card'))
                    ->description(__('The company\'s immigration file, under which its employees\' visas are issued.'))
                    ->schema([
                        TextInput::make('establishment_card_no')
                            ->label(__('Establishment card number'))
                            ->maxLength(255),
                        DatePicker::make('establishment_card_issue')
                            ->label(__('Issue date')),
                        DatePicker::make('establishment_card_expiry')
                            ->label(__('Expiry date'))
                            ->afterOrEqual('establishment_card_issue'),
                    ])->columns(3),

                // What its payroll runs carry on the Salary Authorization Form (WPS) and the journal voucher.
                Section::make(__('Payroll'))
                    ->description(__('Printed on the Salary Authorization Form of its payroll runs, with its name and trade licence number; its transfer fee goes on their journal voucher.'))
                    ->schema([
                        TextInput::make('wps_employer_id')
                            ->label(__('WPS Employer ID'))
                            ->maxLength(255),
                        TextInput::make('wps_gl_number')
                            ->label(__('GL Number'))
                            ->helperText(__('The company\'s own account number at the exchange house.'))
                            ->maxLength(255),
                        TextInput::make('wps_exchange_house')
                            ->label(__('Exchange house'))
                            ->placeholder(PayrollRun::DEFAULT_EXCHANGE_HOUSE)
                            ->maxLength(255),
                        TextInput::make('payroll_bank_fee_amount')
                            ->label(Currency::label(__('Bank Transfer Fee (AED)')))
                            ->suffix(Currency::symbol())
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->helperText(__('Including VAT. Empty: the one in Financial Settings → Payroll.')),
                    ])
                    ->columns(2)
                    ->collapsible(),

                // On its tax invoices and its VAT return (Accounting).
                Section::make(__('Invoices and VAT'))
                    ->description(__('Printed on its tax invoices, and used for its VAT return.'))
                    ->visible(fn (): bool => (bool) config('modules.mms_accounting', true))
                    ->schema([
                        BookFields::trn(),
                        Select::make('emirate')
                            ->label(__('Emirate'))
                            ->options(array_map(fn (string $name): string => __($name), Company::EMIRATES))
                            ->default('dubai')
                            ->helperText(__('Where its supplies are reported on the VAT return.')),
                        TextInput::make('invoice_prefix')
                            ->label(__('Invoice number prefix'))
                            ->placeholder('INV')
                            ->alphaNum()
                            ->maxLength(10)
                            ->helperText(__('"JP" numbers its invoices JP27-001, JP27-002 …')),
                        BookFields::partner()
                            ->helperText(__('Office shares on matters are credited to this partner\'s current account.')),
                        ...array_map(fn (Select $field): Select => $field
                            ->disabled(fn (?Company $record): bool => $record !== null && app(VatReturns::class)->periodsAreSet($record)), self::vatPeriods()),
                        FileUpload::make('invoice_logo')
                            ->label(__('Logo on invoices and receipts'))
                            ->helperText(__('PNG, JPG or WEBP, up to 2 MB.'))
                            ->disk(Company::LOGO_DISK)
                            ->directory(Company::LOGO_DIRECTORY)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                            ->rule('extensions:png,jpg,jpeg,webp')
                            ->maxSize(2048),
                        Select::make('invoice_stamp_id')
                            ->label(__('Stamp on invoices and receipts'))
                            ->options(fn (): array => SignatureStamp::query()->where('is_shared', true)->where('kind', SignatureStampKind::STAMP->value)->orderBy('name')->pluck('name', 'id')->all())
                            ->placeholder(__('None: stamped by hand'))
                            ->helperText(__('One of the office\'s shared stamps. It is printed once the invoice or receipt is posted.'))
                            // Set by whoever may use the office's stamps.
                            ->disabled(fn (): bool => ! auth()->user()->can(ScreenPermissions::SHARED_SIGNATURES)),
                        TextInput::make('invoice_phone')
                            ->label(__('Telephone on receipts'))
                            ->placeholder('T +971 4 000 0000 - F +971 4 000 0000')
                            ->maxLength(255),
                        TextInput::make('invoice_email')
                            ->label(__('Email on invoices and receipts'))
                            ->email()
                            ->maxLength(255),
                        Textarea::make('invoice_address')
                            ->label(__('Address on invoices'))
                            ->rows(3)
                            ->maxLength(1000),
                        Textarea::make('invoice_payment_details')
                            ->label(__('Payment details on invoices'))
                            ->placeholder(__('Bank, account name, IBAN …'))
                            ->rows(3)
                            ->maxLength(1000),
                    ])
                    ->columns(2)
                    ->collapsible(),

                EInvoiceFields::company(),

                Section::make(__('Notes'))
                    ->schema([
                        Textarea::make('notes')
                            ->hiddenLabel()
                            ->rows(3)
                            ->maxLength(2000),
                    ])
                    ->collapsible(),
            ]);
    }

    /** How often a company files its VAT return, and from which month. @return list<Select> */
    public static function vatPeriods(): array
    {
        return [
            Select::make('vat_period_months')
                ->label(__('VAT return'))
                ->options([3 => __('Every three months'), 1 => __('Every month')])
                ->default(3)
                ->selectablePlaceholder(false)
                ->live()
                ->required(),
            Select::make('vat_first_month')
                ->label(__('Its periods'))
                ->options([
                    1 => __('Jan–Mar, Apr–Jun, Jul–Sep, Oct–Dec'),
                    2 => __('Feb–Apr, May–Jul, Aug–Oct, Nov–Jan'),
                    3 => __('Mar–May, Jun–Aug, Sep–Nov, Dec–Feb'),
                ])
                ->default(1)
                ->selectablePlaceholder(false)
                ->visible(fn (Get $get): bool => (int) $get('vat_period_months') !== 1)
                ->required(),
        ];
    }
}
