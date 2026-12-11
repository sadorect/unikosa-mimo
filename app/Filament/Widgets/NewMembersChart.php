<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopedDashboardData;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

class NewMembersChart extends ChartWidget
{
    use ScopedDashboardData;

    protected static ?string $heading = 'Member growth, last 12 months';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $maxHeight = '260px';

    public static function canView(): bool
    {
        return static::canSeeMembers();
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $start = now()->startOfMonth()->subMonths(11);
        $months = collect(range(0, 11))->map(fn ($i) => $start->copy()->addMonths($i));

        $bucket = fn ($dates) => $months->map(
            fn (Carbon $m) => $dates->filter(fn ($d) => $d && $d->isSameMonth($m))->count()
        )->all();

        $signedUp = static::members()->where('imported', false)->where('created_at', '>=', $start)->pluck('created_at');
        $claimed = static::members()->where('imported', true)->where('claimed_at', '>=', $start)->pluck('claimed_at');

        return [
            'datasets' => [
                [
                    'label' => 'New sign-ups',
                    'data' => $bucket($signedUp),
                    'borderColor' => '#F59E0B',
                    'backgroundColor' => 'rgba(245, 158, 11, 0.15)',
                    'fill' => true,
                    'tension' => 0.3,
                ],
                [
                    'label' => 'Imported profiles claimed',
                    'data' => $bucket($claimed),
                    'borderColor' => '#10B981',
                    'backgroundColor' => 'rgba(16, 185, 129, 0.1)',
                    'tension' => 0.3,
                ],
            ],
            'labels' => $months->map->format('M Y')->all(),
        ];
    }

    protected function getOptions(): array
    {
        return ['scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]];
    }
}
