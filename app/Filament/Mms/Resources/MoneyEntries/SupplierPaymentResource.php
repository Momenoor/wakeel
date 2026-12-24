<?php

namespace App\Filament\Mms\Resources\MoneyEntries;

use App\Enums\MoneyEntryKind;
use App\Filament\Mms\Clusters\Accounting\Purchases;
use App\Filament\Mms\Resources\MoneyEntries\Pages\CreateSupplierPayment;
use App\Filament\Mms\Resources\MoneyEntries\Pages\EditSupplierPayment;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListSupplierPayments;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ViewSupplierPayment;
use BackedEnum;

/** Accounting → Payments and expenses: money paid, on bills or straight to an expense, once approved. */
class SupplierPaymentResource extends MoneyEntryResource
{
    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-arrow-up-tray';

    protected static ?string $cluster = Purchases::class;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'payments';

    public static function kind(): MoneyEntryKind
    {
        return MoneyEntryKind::PAYMENT;
    }

    public static function getModelLabel(): string
    {
        return __('Payment voucher');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Payments and expenses');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupplierPayments::route('/'),
            'create' => CreateSupplierPayment::route('/create'),
            'view' => ViewSupplierPayment::route('/{record}'),
            'edit' => EditSupplierPayment::route('/{record}/edit'),
        ];
    }
}
