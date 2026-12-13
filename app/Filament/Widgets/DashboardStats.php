<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\UserResource;
use App\Filament\Widgets\Concerns\ScopedDashboardData;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Setting;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DashboardStats extends StatsOverviewWidget
{
    use ScopedDashboardData;

    protected static ?int $sort = 1;

    protected static ?string $pollingInterval = '120s';

    protected function getColumns(): int
    {
        // Fill each row evenly whichever cards this admin is allowed to see.
        $count = count($this->getCachedStats());

        return match (true) {
            $count <= 4 => max($count, 1),
            $count === 6 => 3,
            default => $count,
        };
    }

    public static function canView(): bool
    {
        return true;
    }

    protected function getStats(): array
    {
        $stats = [];

        if (static::canSeeMembers()) {
            $approved = static::members()->where('status', 'approved')->count();
            $monthStart = now()->startOfMonth();
            $newSignups = static::members()->where('imported', false)->where('created_at', '>=', $monthStart)->count();
            $pending = static::members()->where('status', 'pending')->count();
            $imported = static::members()->where('imported', true)->count();
            $claimed = static::members()->where('imported', true)->where('account_claimed', true)->count();
            $invited = static::members()->where('imported', true)->whereNotNull('claim_invited_at')->count();
            $active30 = static::members()->where('last_seen_at', '>=', now()->subDays(30))->count();
            $active7 = static::members()->where('last_seen_at', '>=', now()->subDays(7))->count();
            $usersUrl = UserResource::getUrl('index');

            $stats[] = Stat::make('Members', number_format($approved))
                ->description($newSignups > 0 ? "{$newSignups} new this month" : 'No new sign-ups this month')
                ->descriptionIcon('heroicon-m-user-plus')
                ->color('primary')
                ->url($usersUrl);

            $stats[] = Stat::make('Awaiting approval', number_format($pending))
                ->description($pending > 0 ? 'Review and approve' : 'All caught up')
                ->descriptionIcon($pending > 0 ? 'heroicon-m-clock' : 'heroicon-m-check-circle')
                ->color($pending > 0 ? 'warning' : 'success')
                ->url(UserResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'pending']]]));

            if ($imported > 0) {
                $pct = $imported > 0 ? round($claimed / $imported * 100) : 0;
                $stats[] = Stat::make('Profiles claimed', number_format($claimed).' of '.number_format($imported))
                    ->description("{$pct}% claimed · {$invited} invited")
                    ->descriptionIcon('heroicon-m-identification')
                    ->color($claimed > 0 ? 'success' : 'gray');
            }

            $stats[] = Stat::make('Active in 30 days', number_format($active30))
                ->description(number_format($active7).' in the last 7 days')
                ->descriptionIcon('heroicon-m-signal')
                ->color('info');
        }

        if (static::can('manage events')) {
            $upcoming = Event::where('status', 'approved')->where('start_at', '>=', now())->count();
            $review = Event::where('status', 'pending')->count();
            $stats[] = Stat::make('Upcoming events', number_format($upcoming))
                ->description($review > 0 ? "{$review} awaiting review" : 'Nothing waiting for review')
                ->descriptionIcon('heroicon-m-calendar-days')
                ->color($review > 0 ? 'warning' : 'primary');
        }

        if (static::can('manage payments', 'view financial reports')) {
            $totals = Payment::where('status', 'successful')
                ->selectRaw('currency, sum(amount) as total')
                ->groupBy('currency')
                ->pluck('total', 'currency');
            $default = (string) Setting::get('default_currency', 'NGN');
            $label = $totals->isEmpty()
                ? "{$default} 0"
                : $totals->map(fn ($t, $c) => $c.' '.number_format((float) $t))->implode(' · ');
            $waiting = Payment::where('status', 'pending')->count();
            $stats[] = Stat::make('Payments received', $label)
                ->description($waiting > 0 ? "{$waiting} payment(s) not yet confirmed" : 'No unconfirmed payments')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success');
        }

        return $stats;
    }
}
