<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Concerns\AgesOpenDocuments;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Contracts\HasTable;

/** Accounting → What is owed to suppliers: by party, and by how long it is overdue. */
class Payables extends Page implements HasTable
{
    use AgesOpenDocuments;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-stack';

    protected static ?int $navigationSort = 7;

    protected static function sale(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('What is owed to suppliers');
    }

    public function getTitle(): string
    {
        return __('What is owed to suppliers');
    }
}
