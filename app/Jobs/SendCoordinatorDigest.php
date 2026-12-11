<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\PendingApprovalsDigestNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Weekly: tell each set coordinator how many sign-ups in their sets still need a decision. */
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

                if ($pending->isEmpty()) {
                    return;
                }

                $coordinator->notify(new PendingApprovalsDigestNotification($pending, $pending->count()));
            });
    }
}
