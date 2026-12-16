<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\PendingApprovalsDigestNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Weekly: tell each set coordinator who in their sets still needs a decision, and who has not claimed a profile yet. */
class SendCoordinatorDigest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function handle(): void
    {
        User::query()
            ->whereHas('coordinatedSets')
            ->with('coordinatedSets:sets.id')
            ->each(function (User $coordinator) {
                $pending = User::query()
                    ->where('status', 'pending')
                    ->whereIn('graduating_set_id', $coordinator->coordinatedSets->pluck('id'))
                    ->with('graduatingSet:id,name')
                    ->latest()
                    ->get();

                $unclaimed = User::query()
                    ->where('status', 'approved')
                    ->where('imported', true)
                    ->where('account_claimed', false)
                    ->whereNull('email_opt_out_at')
                    ->whereIn('graduating_set_id', $coordinator->coordinatedSets->pluck('id'))
                    ->with('graduatingSet:id,name')
                    ->orderBy('name')
                    ->get();

                if ($pending->isEmpty() && $unclaimed->isEmpty()) {
                    return;
                }

                // Highest new badge per member only, since tiers can arrive together.
                $badges = \App\Models\MemberBadge::query()
                    ->where('awarded_at', '>=', now()->subWeek())
                    ->whereHas('user', fn ($q) => $q->whereIn('graduating_set_id', $coordinator->coordinatedSets->pluck('id')))
                    ->with('user:id,name')
                    ->orderByDesc('awarded_at')
                    ->get()
                    ->groupBy('user_id')
                    ->map(fn ($awards) => $awards->sortByDesc(fn ($a) => $a->definition()['threshold'] ?? 0)->first())
                    ->values();

                $coordinator->notify(new PendingApprovalsDigestNotification($pending, $pending->count(), $unclaimed, $badges));
            });
    }
}
