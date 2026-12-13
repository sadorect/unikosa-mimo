<?php

namespace App\Jobs;

use App\Models\EmailJourneyLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\MonthlyUpdateNotification;
use App\Support\MemberMail;
use App\Support\MonthlyUpdate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** First Tuesday of the month: the monthly update, once per member, when switched on. */
class SendMonthlyUpdate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    public function handle(): void
    {
        if (Setting::get('monthly_update_enabled') !== '1') {
            return;
        }

        $update = new MonthlyUpdate;
        $shared = $update->shared();
        $theme = $shared['theme'];
        $month = now()->startOfMonth()->toDateString();
        $sent = 0;

        MemberMail::activeRecipients()
            ->with(['profilePrivacy', 'graduatingSet'])
            ->chunkById(200, function ($members) use ($update, $shared, $theme, $month, &$sent) {
                foreach ($members as $member) {
                    if (! MemberMail::canReceive($member, 'digest')) {
                        continue;
                    }

                    $content = $update->forMember($member, $shared);
                    if ($content === null) {
                        continue;
                    }

                    $log = EmailJourneyLog::createOrFirst(
                        ['user_id' => $member->id, 'journey' => 'monthly', 'step' => substr($month, 0, 7), 'anchor' => $month],
                        ['target_url' => $theme[3] ?? '/dashboard', 'sent_at' => now()],
                    );
                    if (! $log->wasRecentlyCreated) {
                        continue;
                    }

                    $member->notify((new MonthlyUpdateNotification($content, $log->id))->delay(MemberMail::pace($sent++)));
                }
            });
    }
}
