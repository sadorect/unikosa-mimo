<?php

namespace App\Services;

use App\Models\MemberBadge;
use App\Models\User;
use App\Notifications\BadgeEarnedNotification;
use App\Support\Badges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Hands out badges and answers "how many have they brought in". */
class BadgeAwards
{
    /** Invitees who were approved: the only ones that count. */
    public function approvedInvitees(User $inviter): Builder
    {
        return User::query()->where('invited_by_id', $inviter->id)->where('status', 'approved');
    }

    public function approvedInviteCount(User $inviter): int
    {
        return $this->approvedInvitees($inviter)->count();
    }

    /**
     * Give the inviter every recruiter tier they have reached and do not hold
     * yet. Badges are never taken away here: a member keeps what they earned
     * even if an invitee later leaves.
     *
     * @return array<int, string> keys of the badges newly awarded
     */
    public function syncRecruiter(User $inviter, bool $notify = true): array
    {
        if ($inviter->trashed() || $inviter->status !== 'approved') {
            return [];
        }

        $count = $this->approvedInviteCount($inviter);
        $reached = Badges::recruiterTiers()->filter(fn ($t) => $count >= $t['threshold'])->pluck('key');

        if ($reached->isEmpty()) {
            return [];
        }

        $held = MemberBadge::where('user_id', $inviter->id)->pluck('badge');
        $new = $reached->diff($held)->values()->all();

        if ($new === []) {
            return [];
        }

        DB::transaction(function () use ($inviter, $new) {
            foreach ($new as $key) {
                // firstOrCreate so two approvals at once cannot collide on the unique key.
                MemberBadge::firstOrCreate(
                    ['user_id' => $inviter->id, 'badge' => $key],
                    ['awarded_at' => now()],
                );
            }
        });

        activity('badges')
            ->performedOn($inviter)
            ->withProperties(['badges' => $new, 'approved_invitees' => $count])
            ->log('awarded');

        if ($notify) {
            // One message for the highest tier just reached, not one per tier.
            $top = Badges::recruiterTiers()->filter(fn ($t) => in_array($t['key'], $new, true))->last();
            $inviter->notify(new BadgeEarnedNotification($top['key'], $count));
        }

        return $new;
    }

    /** Run every inviter through syncRecruiter. Returns [inviter id => new keys]. */
    public function syncAll(bool $notify = true): array
    {
        $awarded = [];

        User::query()
            ->whereIn('id', User::query()->whereNotNull('invited_by_id')->where('status', 'approved')->select('invited_by_id'))
            ->each(function (User $inviter) use (&$awarded, $notify) {
                if ($new = $this->syncRecruiter($inviter, $notify)) {
                    $awarded[$inviter->id] = $new;
                }
            });

        return $awarded;
    }

    /** Badges to show for a member, highest tier per family. */
    public function displayFor(User $user): array
    {
        $keys = $user->relationLoaded('badges')
            ? $user->badges->pluck('badge')
            : $user->badges()->pluck('badge');

        return Badges::display($keys);
    }
}
