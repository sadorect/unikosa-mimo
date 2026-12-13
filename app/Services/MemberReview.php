<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\MemberApprovedNotification;
use App\Notifications\MemberRejectedNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Approving and rejecting signups, shared by the member dashboard and the admin
 * panel so both record the reviewer and tell the member in the same way.
 */
class MemberReview
{
    /** Super admins and set coordinators are the people who can decide a signup. */
    public function isReviewer(User $user): bool
    {
        return $user->hasRole('super_admin') || $user->coordinatedSets()->exists();
    }

    /** The signups this person may decide, oldest first so nobody is left waiting. */
    public function pendingFor(User $reviewer): Builder
    {
        $query = User::query()->where('status', 'pending')->oldest()->orderBy('id');

        if ($reviewer->hasRole('super_admin')) {
            return $query;
        }

        return $query->whereIn('graduating_set_id', $reviewer->coordinatedSets()->pluck('sets.id'));
    }

    /** False when somebody else decided it first. */
    public function approve(User $member, User $reviewer): bool
    {
        if (! $this->decide($member, $reviewer, 'approved')) {
            return false;
        }

        if (! $member->hasRole('member')) {
            $member->assignRole('member');
        }

        $member->notify(new MemberApprovedNotification());

        return true;
    }

    /** False when somebody else decided it first. */
    public function reject(User $member, User $reviewer): bool
    {
        if (! $this->decide($member, $reviewer, 'rejected')) {
            return false;
        }

        $member->notify(new MemberRejectedNotification());

        return true;
    }

    /**
     * Record the decision only if the signup is still pending, so a double click
     * or two coordinators acting at once cannot email the member twice.
     */
    private function decide(User $member, User $reviewer, string $status): bool
    {
        return DB::transaction(function () use ($member, $reviewer, $status): bool {
            $current = User::whereKey($member->getKey())->lockForUpdate()->first();

            if ($current?->status !== 'pending') {
                return false;
            }

            $member->update([
                'status' => $status,
                'reviewed_by_id' => $reviewer->id,
                'reviewed_at' => now(),
            ]);

            return true;
        });
    }
}
