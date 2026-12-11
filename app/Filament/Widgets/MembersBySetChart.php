<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopedDashboardData;
use App\Models\Set;
use Filament\Widgets\ChartWidget;

class MembersBySetChart extends ChartWidget
{
    use ScopedDashboardData;

    protected static ?string $heading = 'Largest graduating sets';

    protected static ?int $sort = 3;

    protected static ?string $maxHeight = '300px';

    public static function canView(): bool
    {
        return static::canSeeMembers();
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $counts = static::members()
            ->where('status', 'approved')
            ->whereNotNull('graduating_set_id')
            ->selectRaw('graduating_set_id, count(*) as total')
            ->groupBy('graduating_set_id')
            ->orderByDesc('total')
            ->limit(10)
            ->pluck('total', 'graduating_set_id');

        $names = Set::whereIn('id', $counts->keys())->pluck('name', 'id');

        return [
            'datasets' => [[
                'label' => 'Members',
                'data' => $counts->values()->map(fn ($n) => (int) $n)->all(),
                'backgroundColor' => '#F59E0B',
                'borderRadius' => 4,
            ]],
            'labels' => $counts->keys()->map(fn ($id) => $names[$id] ?? "Set {$id}")->all(),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'indexAxis' => 'y',
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['x' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
        ];
    }
}
