<?php

namespace App\Filament\Mms\Widgets;

use App\Enums\MatterCollectionStatus;
use App\Filament\Concerns\RefreshesLive;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Models\Matter;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Support\Colors\Color;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class MatterStatsWidget extends StatsOverviewWidget
{
    use RefreshesLive;

    // Every 2 minutes — Filament's default is every 5 seconds: each open
    // dashboard kept the shared server busy all day.
    protected ?string $pollingInterval = '120s';

    // With the page, not as a request of its own after it: several at
    // once queued on the shared server, each waiting about a second.
    protected static bool $isLazy = false;

    use HasWidgetShield;

    // 'full', not a fixed 2: that number was correct only back when the
    // dashboard's own grid was 2 columns wide. This widget lays its own 4
    // stat cards out internally (getColumns() below), so it needs the whole
    // row regardless of how many columns the dashboard grid has, or its 4
    // cards get squeezed into whatever fraction a fixed span leaves it.
    protected int|string|array $columnSpan = 'full';

    public function getColumns(): int|array
    {
        // Two cards a row on a phone, four on a wide screen.
        return ['default' => 2, 'lg' => 4];
    }

    protected function getStats(): array
    {
        // Aggregates, not Matter::all(): the previous version hydrated every
        // matter (with its enum casts and activity-log trait) on every dashboard
        // load just to count three of them. `status` is a computed accessor, not
        // a column, so it is expressed here as the null-checks it derives from.
        // The matters the viewer may see: all of them, or their own or their administered assistants'.
        $user = auth()->user();
        $totalCount = Matter::query()->visibleTo($user)->count();

        $unpaidCount = Matter::query()
            ->visibleTo($user)
            ->whereIn('collection_status', [MatterCollectionStatus::UNPAID, MatterCollectionStatus::PARTIAL])
            ->whereNotNull('final_report_at')
            ->count();

        $currentCount = Matter::query()->visibleTo($user)->whereNull('initial_report_at')->count();

        $submittedCount = Matter::query()
            ->visibleTo($user)
            ->whereNotNull('initial_report_at')
            ->whereNotNull('final_report_at')
            ->count();

        return [
            Stat::make(__('Total Matters'), $totalCount)
                ->description(__('Total matters in the system'))
                ->descriptionIcon('heroicon-m-briefcase')
                ->color(Color::Indigo),
            Stat::make(__('Unpaid Matters'), $unpaidCount)
                ->description(__('Total Matters pending payment'))
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('danger')
                ->url(MatterResource::getUrl('index', [
                    'tab' => 'final_submitted',
                    'filters' => [
                        'collection_status' => ['values' => ['unpaid', 'partial']],
                    ],
                ])),
            Stat::make(__('In Progress Matters'), $currentCount)
                ->description(__('Total Ongoing matters'))
                ->descriptionIcon('heroicon-m-clock')
                ->color('info'),
            Stat::make(__('Finalized Matters'), $submittedCount)
                ->description(__('Total Finalized matters'))
                ->descriptionIcon('heroicon-m-check-circle')
                ->color(Color::Green),
        ];
    }
}
