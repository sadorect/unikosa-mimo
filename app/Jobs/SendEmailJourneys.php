<?php

namespace App\Jobs;

use App\Models\EmailJourneyLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\JourneyEmail;
use App\Support\EmailJourneys;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Daily: send each member the one journey step that is due for them, if any.
 * Does nothing until an admin switches the journeys on.
 */
class SendEmailJourneys implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 300;

    public function handle(): void
    {
        if (! EmailJourneys::enabled()) {
            return;
        }

        // The first day the journeys run starts a 60-day comparison window.
        if (! Setting::get('email_holdout_until')) {
            Setting::set('email_holdout_until', now()->addDays(60)->toDateString(), 'email');
        }

        $enabled = array_filter(array_keys(EmailJourneys::STEPS), fn ($key) => EmailJourneys::stepEnabled($key));
        $sent = 0;

        User::query()
            ->where('status', 'approved')
            ->whereNull('email_opt_out_at')
            ->whereNull('email_bounced_at')
            ->with(['profilePrivacy', 'graduatingSet', 'serviceListing'])
            ->chunkById(200, function ($users) use ($enabled, &$sent) {
                foreach ($users as $user) {
                    $this->sendDueStep($user, $enabled, $sent);
                }
            });
    }

    private function sendDueStep(User $user, array $enabled, int &$sent): void
    {
        foreach ($enabled as $key) {
            $anchor = EmailJourneys::dueAnchor($user, $key);
            if ($anchor === null) {
                continue;
            }

            $def = EmailJourneys::STEPS[$key];

            if (! MemberMail::canReceive($user, $def['category'])) {
                return;
            }

            $recent = EmailJourneyLog::where('user_id', $user->id)
                ->where('journey', '!=', 'monthly')
                // Calendar days, so a daily run is never a few minutes short of the gap.
                ->where('sent_at', '>=', today()->subDays(EmailJourneys::MIN_GAP_DAYS - 1))
                ->exists();
            if ($recent) {
                return;
            }

            $log = EmailJourneyLog::createOrFirst(
                ['user_id' => $user->id, 'journey' => $def['journey'], 'step' => $def['step'], 'anchor' => $anchor->toDateString()],
                ['target_url' => EmailJourneys::targetPath($user, $key), 'sent_at' => now()],
            );
            if (! $log->wasRecentlyCreated) {
                continue;
            }

            $user->notify((new JourneyEmail($key, $log->id, $anchor->toDateString()))->delay(MemberMail::pace($sent++)));

            return;
        }
    }
}
