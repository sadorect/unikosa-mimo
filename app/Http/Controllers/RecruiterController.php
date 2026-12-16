<?php

namespace App\Http\Controllers;

use App\Models\Set;
use App\Models\User;
use App\Services\BadgeAwards;
use App\Support\Badges;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Top recruiters: members who brought classmates in. Only members who chose to
 * appear (Profile > Privacy) are listed; everybody sees their own figures.
 */
class RecruiterController extends Controller
{
    public const LIMIT = 50;

    public function index(Request $request, BadgeAwards $awards)
    {
        $setId = $request->integer('set_id') ?: null;
        $user = $request->user();

        $board = User::query()
            ->where('status', 'approved')
            ->whereHas('profilePrivacy', fn ($q) => $q->where('show_on_leaderboard', true))
            ->whereHas('invitees', fn ($q) => $q->where('status', 'approved'))
            ->when($setId, fn ($q) => $q->where('graduating_set_id', $setId))
            ->withCount(['invitees as brought_in' => fn ($q) => $q->where('status', 'approved')])
            ->with(['graduatingSet:id,name', 'badges'])
            ->orderByDesc('brought_in')
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get();

        $rank = 0;
        $previous = null;
        $rows = $board->values()->map(function (User $member, int $i) use (&$rank, &$previous, $awards) {
            // Equal counts share a place.
            if ($member->brought_in !== $previous) {
                $rank = $i + 1;
                $previous = $member->brought_in;
            }

            return [
                'rank' => $rank,
                'id' => $member->id,
                'name' => $member->name,
                'avatar' => $member->avatar,
                'set' => $member->graduatingSet?->name,
                'brought_in' => $member->brought_in,
                'badges' => $awards->displayFor($member),
            ];
        });

        $mine = $awards->approvedInviteCount($user);
        $next = Badges::nextRecruiterTier($mine);

        return Inertia::render('Recruiters/Index', [
            'rows' => $rows,
            'filters' => ['set_id' => $setId],
            'sets' => Set::orderBy('year', 'desc')->get(['id', 'name']),
            'tiers' => Badges::recruiterTiers()->map(fn ($t) => collect($t)->only('key', 'name', 'icon', 'threshold', 'description'))->values(),
            'me' => [
                'brought_in' => $mine,
                'on_board' => (bool) $user->profilePrivacy?->show_on_leaderboard,
                'badges' => $awards->displayFor($user),
                'next' => $next ? ['name' => $next['name'], 'icon' => $next['icon'], 'needed' => $next['threshold'] - $mine] : null,
            ],
        ]);
    }
}
