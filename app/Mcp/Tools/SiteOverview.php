<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\Event;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('A snapshot of UNIKOSA (or, for coordinators, of their sets): members by status, joined vs not joined yet, sign-ups in the last 7 and 30 days and how they came in, members active this week, and upcoming events.')]
class SiteOverview extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return Scope::canSeeMembers($user);
    }

    protected function run(Request $request, User $user): Response
    {
        $base = fn () => Scope::members($user);
        $approved = fn () => $base()->where('status', 'approved');

        return $this->json([
            'scope' => Scope::setIds($user) === null ? 'whole site' : 'your coordinated sets',
            'members' => [
                'approved' => $approved()->count(),
                'joined' => $approved()->where(fn ($w) => $w->where('imported', false)->orWhere('account_claimed', true))->count(),
                'not_joined_yet' => $approved()->where('imported', true)->where('account_claimed', false)->count(),
                'pending' => $base()->where('status', 'pending')->count(),
                'rejected' => $base()->where('status', 'rejected')->count(),
            ],
            'signups_last_7_days' => $base()->where('imported', false)->where('created_at', '>=', now()->subDays(7))->count(),
            'signups_last_30_days' => $base()->where('imported', false)->where('created_at', '>=', now()->subDays(30))->count(),
            'signups_last_30_days_by_route' => $base()->where('imported', false)->where('created_at', '>=', now()->subDays(30))
                ->selectRaw("coalesce(joined_via, 'self') as route, count(*) as c")->groupBy('route')->pluck('c', 'route'),
            'active_last_7_days' => $base()->where('last_seen_at', '>=', now()->subDays(7))->count(),
            'upcoming_events' => Event::where('status', 'approved')->where('start_at', '>=', now())->orderBy('start_at')->limit(5)
                ->get(['id', 'title', 'start_at', 'location', 'is_virtual'])
                ->map(fn ($e) => ['id' => $e->id, 'title' => $e->title, 'starts' => $e->start_at?->toIso8601String(), 'where' => $e->is_virtual ? 'online' : $e->location]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
