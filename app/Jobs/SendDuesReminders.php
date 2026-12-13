<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\DuesReminderNotification;
use App\Services\DuesLedger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendDuesReminders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * Reminders go out in waves rather than all at once: the local mail server
     * refuses a client that sends too many messages a minute ("450 4.7.1 too
     * much mail"), which is how the October and November runs lost nearly every
     * email. Each wave of BATCH_SIZE emails is held BATCH_INTERVAL seconds behind
     * the previous one. The in-app notification is not delayed.
     */
    public const BATCH_SIZE = 20;

    public const BATCH_INTERVAL = 90;

    /**
     * One reminder per member who owes annual dues, for their balance. Only
     * accounts the member has actually opened (claimed, or signed up
     * themselves): imported, unclaimed records are invited by the email
     * journeys instead, not chased for money.
     */
    public function handle(DuesLedger $ledger): void
    {
        $ledger->syncAll();
        $sent = 0;

        User::where('status', 'approved')
            ->where(fn ($q) => $q->where('account_claimed', true)->orWhere('imported', false))
            ->whereHas('duesEntries')
            ->withSum('duesEntries as dues_balance', 'amount')
            ->chunkById(200, function ($users) use (&$sent) {
                foreach ($users as $user) {
                    if ((int) $user->dues_balance <= 0) {
                        continue;
                    }
                    $wave = intdiv($sent++, self::BATCH_SIZE);

                    $user->notify(
                        (new DuesReminderNotification('Annual dues balance', (int) $user->dues_balance, 'NGN'))
                            ->delay(['mail' => now()->addSeconds($wave * self::BATCH_INTERVAL)])
                    );
                }
            });
    }
}
