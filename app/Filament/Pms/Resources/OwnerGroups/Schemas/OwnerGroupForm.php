<?php

namespace App\Filament\Pms\Resources\OwnerGroups\Schemas;

use App\Filament\Support\ContactFields;
use App\Filament\Support\IbanField;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * `name` is the group's own field. `phone`/`email` belong to a Party created
 * alongside it purely to supply the estate's own contact details — the page
 * classes (Create/EditOwnerGroup) split these back apart on save.
 */
class OwnerGroupForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Owner Group'))
                    ->schema([
                        TextInput::make('name')
                            ->label(__('Group Name'))
                            ->placeholder(__('e.g. Legal Heirs of Mahmoud Kalbat'))
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        ContactFields::phone(),
                        ContactFields::email(),
                        TextInput::make('trn')
                            ->label(__('TRN'))
                            ->maxLength(255),
                    ])->columns(2),

                Section::make(__('Bank Accounts'))
                    ->description(__('The estate\'s own accounts — where its share of the rent is paid, distinct from any individual heir\'s account. Each property in the group is linked to one of them.'))
                    ->schema([
                        Repeater::make('bankAccounts')
                            ->relationship()
                            ->label(__('Bank Accounts'))
                            ->schema([
                                TextInput::make('bank_name')
                                    ->label(__('Bank Name'))
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('account_no')
                                    ->label(__('Account No'))
                                    ->maxLength(255),
                                IbanField::make(),
                                Toggle::make('is_default')
                                    ->label(__('Default')),
                            ])
                            ->table([
                                TableColumn::make(__('Bank Name'))->width('27%'),
                                TableColumn::make(__('Account No'))->width('25%'),
                                TableColumn::make(__('IBAN'))->width('38%'),
                                TableColumn::make(__('Default'))->width('10%'),
                            ])
                            ->addActionLabel(__('Add Bank Account'))
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
