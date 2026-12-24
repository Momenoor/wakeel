<?php

namespace App\Filament\Mms\Clusters\Accounting;

use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;

/**
 * One item of the Accounting menu, its screens tabs across the top of each other: Sales, Purchases, Banking, Books,
 * Reports and VAT. A screen names it (`$cluster`) and has no navigation group; its sort number is its place among the tabs.
 */
abstract class AccountingCluster extends Cluster
{
    public static function getNavigationGroup(): ?string
    {
        return __('Accounting');
    }

    public static function getClusterBreadcrumb(): ?string
    {
        return (string) static::getNavigationLabel();
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }

    /** Its screens keep the addresses they had in the menu: favourites, bookmarks and links sent stay good. */
    public static function prependClusterSlug(Panel $panel, string $slug): string
    {
        return $slug;
    }
}
