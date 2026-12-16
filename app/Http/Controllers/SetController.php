<?php

namespace App\Http\Controllers;

use App\Models\Set;
use App\Models\Chapter;
use App\Models\User;
use App\Notifications\ClassmateClaimReminder;
use App\Support\EmailJourneys;
use App\Support\MemberMail;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\Celebrations;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SetController extends Controller
{
    public function index()
    {
        return Inertia::render('Sets/Index', [
            'sets' => Set::withCount('members')->orderBy('year', 'desc')->get(),
        ]);
    }

    public function show(Request $request, Set $set)
    {
        $set->loadCount('members');
        $set->load('rep');

        $viewer = $request->user();
        // Only classmates may nudge classmates.
        $mayRemind = $viewer->graduating_set_id === $set->id;

        $members = $set->members()
            ->where('status', 'approved')
            ->with(['graduatingSet', 'chapter', 'profilePrivacy', 'serviceListing', 'badges'])
            ->orderByDesc('account_claimed')
            ->orderBy('name')
            ->paginate(24)
            ->through(fn (User $member) => $member->publicProfile() + [
                'can_remind' => $mayRemind && $this->remindable($member),
            ]);

        return Inertia::render('Sets/Show', [
            'set' => $set,
            'members' => $members,
            'progress' => EmailJourneys::setProgress($set->id),
            'mayRemind' => $mayRemind,
            'celebrations' => Celebrations::upcoming(30, setId: $set->id),
        ]);
    }

    /** Ask us to email an unclaimed classmate. One reminder per person every 30 days, whoever asks. */
    public function remind(Request $request, Set $set, User $member)
    {
        $viewer = $request->user();

        abort_unless($viewer->graduating_set_id === $set->id && $member->graduating_set_id === $set->id, 403);

        if (! $this->remindable($member)) {
            return back()->with('error', $member->name.' cannot be reminded right now.');
        }

        $daily = 'peer-remind:'.$viewer->id;
        if (RateLimiter::tooManyAttempts($daily, self::REMINDERS_PER_DAY)) {
            return back()->with('error', 'You have sent today\'s reminders. Please try again tomorrow.');
        }
        RateLimiter::hit($daily, 86400);

        $member->forceFill(['peer_reminded_at' => now()])->saveQuietly();
        $member->notify(new ClassmateClaimReminder($viewer));

        return back()->with('success', 'We have emailed '.$member->name.' on your behalf.');
    }

    private const REMINDERS_PER_DAY = 10;

    private function remindable(User $member): bool
    {
        return MemberMail::canReceive($member, 'claim')
            && ($member->peer_reminded_at === null || $member->peer_reminded_at->lt(now()->subDays(30)));
    }
}
