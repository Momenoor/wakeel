<?php

namespace App\Filament\Mms\Resources\MoneyEntries;

use App\Enums\MoneyEntryKind;
use App\Filament\Mms\Clusters\Accounting\Sales;
use App\Filament\Mms\Resources\MoneyEntries\Pages\CreateReceipt;
use App\Filament\Mms\Resources\MoneyEntries\Pages\EditReceipt;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ListReceipts;
use App\Filament\Mms\Resources\MoneyEntries\Pages\ViewReceipt;
use BackedEnum;

/** Accounting → Receipts: money received, and the invoices it settles. */
class ReceiptResource extends MoneyEntryResource
{
    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-arrow-down-tray';

    protected static ?string $cluster = Sales::class;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'receipts';

    public static function kind(): MoneyEntryKind
    {
        return MoneyEntryKind::RECEIPT;
    }

    public static function getModelLabel(): string
    {
        return __('Receipt voucher');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Receipt vouchers');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReceipts::route('/'),
            'create' => CreateReceipt::route('/create'),
            'view' => ViewReceipt::route('/{record}'),
            'edit' => EditReceipt::route('/{record}/edit'),
        ];
    }
}
