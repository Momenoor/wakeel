<?php

namespace App\Filament\Mms\Clusters\Accounting;

use App\Filament\Mms\Pages\Accounting\EntriesToApprove;
use App\Filament\Mms\Pages\Accounting\EntriesToPost;
use BackedEnum;

/** Accounting → Approve & post: what waits for the reader, of every kind together. */
class Approvals extends AccountingCluster
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-check-badge';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'accounting/approvals';

    public static function getNavigationLabel(): string
    {
        return __('menu.approvals');
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = (int) EntriesToApprove::getNavigationBadge() + (int) EntriesToPost::getNavigationBadge();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('To approve').': '.((int) EntriesToApprove::getNavigationBadge()).' — '.__('To post').': '.((int) EntriesToPost::getNavigationBadge());
    }
}
