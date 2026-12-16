<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\ForumPost;
use App\Models\Set;
use App\Models\User;
use App\Services\MemberReview;
use App\Support\Celebrations;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(MemberReview $review): \Inertia\Response
    {
        $upcomingEvents = Event::with('chapter')
            ->where('status', 'approved')
            ->where('start_at', '>=', now())
            ->orderBy('start_at')
            ->limit(5)
            ->get(['id', 'title', 'start_at', 'location', 'is_virtual', 'chapter_id']);

        $recentPosts = ForumPost::with('author:id,name')
            ->listedFor(auth()->user())
            ->withCount('replies')
            ->latest()
            ->limit(5)
            ->get(['id', 'title', 'user_id', 'created_at', 'views_count']);

        // Only people who can decide a signup are sent the applicants' details.
        $user = auth()->user();
        $pending = null;

        if ($review->isReviewer($user)) {
            $query = $review->pendingFor($user);
            $pending = [
                'total' => (clone $query)->count(),
                'members' => $query->with(['graduatingSet:id,name', 'chapter:id,name', 'invitedBy:id,name,graduating_set_id', 'invitedBy.graduatingSet:id,name'])->limit(50)->get()
                    ->map(fn (User $member) => [
                        'id' => $member->id,
                        'name' => $member->name,
                        'email' => $member->email,
                        'set' => $member->graduatingSet?->name,
                        'chapter' => $member->chapter?->name,
                        'registered' => $member->created_at?->diffForHumans(),
                        'invited_by' => $member->invitedBy?->name,
                        'joined' => \App\Support\JoinRoute::describe($member),
                    ]),
            ];
        }

        return Inertia::render('Dashboard/Index', [
            'review' => $pending,
            'stats' => [
                'total_members'   => User::count(),
                'total_sets'      => Set::count(),
                'total_events'    => Event::count(),
                'pending_members' => $pending['total'] ?? User::where('status', 'pending')->count(),
            ],
            'upcomingEvents' => $upcomingEvents,
            'recentPosts'    => $recentPosts,
            'celebrations'   => Celebrations::upcoming(14),
            'invite'         => [
                'url' => route('invite.join', ['code' => $user->ensureInviteCode()]),
                'brought_in' => $user->invitees()->count(),
                'recognition' => $this->recognition($user),
                'set_id' => $user->graduating_set_id,
                'set_name' => $user->graduatingSet?->name,
                'progress' => \App\Support\EmailJourneys::setProgress($user->graduating_set_id),
            ],
        ]);
    }

    /** Badges, progress to the next one and the people this member brought in. */
    private function recognition(User $user): array
    {
        $awards = app(\App\Services\BadgeAwards::class);
        $approved = $awards->approvedInviteCount($user);
        $next = \App\Support\Badges::nextRecruiterTier($approved);
        $current = \App\Support\Badges::recruiterTierFor($approved);

        return [
            'approved' => $approved,
            'badges' => $awards->displayFor($user),
            'next' => $next ? [
                'name' => $next['name'],
                'icon' => $next['icon'],
                'threshold' => $next['threshold'],
                'needed' => $next['threshold'] - $approved,
                'from' => $current['threshold'] ?? 0,
            ] : null,
            'people' => $user->invitees()->whereIn('status', ['approved', 'pending'])
                ->latest()->limit(30)->get(['id', 'name', 'status'])
                ->map(fn (User $p) => ['id' => $p->id, 'name' => $p->name, 'approved' => $p->status === 'approved']),
        ];
    }
}
