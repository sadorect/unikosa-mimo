<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopedDashboardData;
use App\Models\Chapter;
use Filament\Widgets\ChartWidget;

class MembersByChapterChart extends ChartWidget
{
    use ScopedDashboardData;

    protected static ?string $heading = 'Members by chapter';

    protected static ?int $sort = 4;

    protected static ?string $maxHeight = '300px';

    public static function canView(): bool
    {
        return static::canSeeMembers();
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getData(): array
    {
        $counts = static::members()
            ->where('status', 'approved')
            ->selectRaw('chapter_id, count(*) as total')
            ->groupBy('chapter_id')
            ->orderByDesc('total')
            ->pluck('total', 'chapter_id');

        $names = Chapter::whereIn('id', $counts->keys()->filter())->pluck('name', 'id');

        // Keep the ring readable: top 7 chapters, everything else together.
        $top = $counts->take(7);
        $rest = (int) $counts->slice(7)->sum();
        $labels = $top->keys()->map(fn ($id) => $id ? ($names[$id] ?? "Chapter {$id}") : 'No chapter yet')->all();
        $data = $top->values()->map(fn ($n) => (int) $n)->all();
        if ($rest > 0) {
            $labels[] = 'Other chapters';
            $data[] = $rest;
        }

        return [
            'datasets' => [[
                'data' => $data,
                'backgroundColor' => ['#F59E0B', '#10B981', '#3B82F6', '#8B5CF6', '#EC4899', '#14B8A6', '#EF4444', '#9CA3AF'],
            ]],
            'labels' => $labels,
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['position' => 'right']],
            'scales' => ['x' => ['display' => false, 'grid' => ['display' => false]], 'y' => ['display' => false, 'grid' => ['display' => false]]],
        ];
    }
}
