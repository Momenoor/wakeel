<?php

namespace App\Filament\Shared\ActivityLog;

use AlizHarb\ActivityLog\Pages\AuditDashboard as BaseAuditDashboard;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;

/**
 * The activity-log plugin's Audit Dashboard, behind its own permission —
 * the plugin's page has no access check at all, so anyone signed in could
 * open it by URL and see everyone's activity. Registered in place of it
 * (the plugin's own dashboard is turned off in the panel providers).
 */
class AuditDashboard extends BaseAuditDashboard
{
    use HasPageShield;

    /** Short, for the menu; the page's heading keeps the full name. */
    public static function getNavigationLabel(): string
    {
        return __('menu.audit');
    }

    public function getHeading(): string
    {
        return parent::getNavigationLabel();
    }

    /**
     * Beside the Activity Log, in the Users and Roles group.
     */
    public static function getNavigationGroup(): ?string
    {
        return __('filament-shield::filament-shield.nav.group');
    }

    public static function getNavigationSort(): ?int
    {
        return 91;
    }

    /**
     * The parent ties this to the plugin's own dashboard, which is switched
     * off — this one is listed in its place (access is still per permission).
     */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    protected function getHeaderWidgets(): array
    {
        return [
            ActivityStatsWidget::class,
            ActivityChartWidget::class,
            ActivityHeatmapWidget::class,
        ];
    }
}
