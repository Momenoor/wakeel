<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\Sales;
use App\Filament\Mms\Concerns\AgesOpenDocuments;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Contracts\HasTable;

/** Accounting → What customers owe: by party, and by how long it is overdue. */
class Receivables extends Page implements HasTable
{
    use AgesOpenDocuments;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $cluster = Sales::class;

    protected static ?int $navigationSort = 5;

    protected static function sale(): bool
    {
        return true;
    }

    public static function getNavigationLabel(): string
    {
        return __('What customers owe');
    }

    public function getTitle(): string
    {
        return __('What customers owe');
    }
}
