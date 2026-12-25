<?php

namespace App\Filament\Support;

use App\Models\Company;
use App\Support\EInvoiceParty;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

/** What an electronic invoice needs of a company or a customer (App\Support\EInvoiceParty). */
class EInvoiceFields
{
    public static function party(): Section
    {
        $foreign = fn (Get $get): bool => filled($get('country')) && $get('country') !== 'AE';
        $business = fn (Get $get): bool => ! $get('not_in_business');

        return self::section()
            ->description(__('For the electronic invoices to this customer; its emirate is also where its sales are on the VAT return. A supplier\'s bills need none of it.'))
            ->collapsed()
            ->schema([
                Toggle::make('not_in_business')->label(__('A private individual, not in business'))->helperText(__('No electronic invoice is needed for one.'))->live()->columnSpanFull(),
                Select::make('country')->label(__('Country'))->options(fn (): array => EInvoiceParty::countries())->placeholder(EInvoiceParty::countries()['AE'])->searchable()->live()->visible($business),
                Select::make('region')->label(__('Emirate'))->options(fn (): array => self::emirates())->visible(fn (Get $get): bool => ! $business($get) || ! $foreign($get)),
                TextInput::make('region')->label(__('State or province'))->maxLength(100)->visible(fn (Get $get): bool => $business($get) && $foreign($get)),
                self::street()->visible($business),
                self::city()->visible($business),
                self::tin()->visible(fn (Get $get): bool => $business($get) && ! $foreign($get)),
                TextInput::make('legal_id')->label(__('Licence or identity number'))->maxLength(100)->visible($business),
                Select::make('legal_id_type')->label(__('What the number is'))->options(array_map(fn (string $name): string => __($name), EInvoiceParty::LEGAL_IDS))->live()->visible(fn (Get $get): bool => $business($get) && ! $foreign($get)),
                TextInput::make('legal_id_authority')->label(__('Issued by'))->helperText(__('For a passport, its country in two letters, such as IN.'))->maxLength(100)->visible(fn (Get $get): bool => $business($get) && ! $foreign($get)),
                self::freeZone()->visible(fn (Get $get): bool => $business($get) && ! $foreign($get)),
            ]);
    }

    public static function company(): Section
    {
        return self::section()
            ->description(__('With the TRN, the emirate and the trade licence above.'))
            ->schema([self::tin(), self::street(), self::city(), self::freeZone()]);
    }

    private static function section(): Section
    {
        return Section::make(__('Electronic invoice'))
            ->statePath('e_invoice')
            ->visible(fn (): bool => (bool) config('modules.mms_accounting', true))
            ->columns(2)
            ->collapsible();
    }

    private static function tin(): TextInput
    {
        return TextInput::make('tin')
            ->label(__('Tax identification number (TIN)'))
            ->helperText(__('The first 10 digits of the corporate tax number. Empty: those of the TRN.'))
            ->regex('/^1\d{9}$/')
            ->validationMessages(['regex' => __('A tax identification number is 10 digits and starts with 1.')])
            ->maxLength(10);
    }

    private static function street(): TextInput
    {
        return TextInput::make('street')->label(__('Building and street'))->maxLength(255);
    }

    private static function city(): TextInput
    {
        return TextInput::make('city')->label(__('City'))->maxLength(100);
    }

    private static function freeZone(): Toggle
    {
        return Toggle::make('free_zone')->label(__('Established in a free zone'));
    }

    /** @return array<string, string> */
    private static function emirates(): array
    {
        return collect(EInvoiceParty::EMIRATES)->mapWithKeys(fn (string $code, string $key): array => [$code => __(Company::EMIRATES[$key])])->all();
    }
}
