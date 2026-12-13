<?php

namespace App\Jobs;

use App\Models\Event;
use App\Models\User;
use App\Notifications\EventDigestNotification;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendEventDigest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function handle(): void
    {
        // The monthly update carries events once it is switched on.
        if (\App\Models\Setting::get('monthly_update_enabled') === '1') {
            return;
        }

        $upcomingEvents = Event::where('status', 'approved')
            ->where('start_at', '>=', now())
            ->where('start_at', '<=', now()->addWeek())
            ->with('chapter')
            ->get();

        if ($upcomingEvents->isEmpty()) return;

        $i = 0;
        MemberMail::activeRecipients()->with('profilePrivacy')->each(function (User $member) use ($upcomingEvents, &$i) {
            $events = $upcomingEvents->filter(fn ($e) => is_null($e->chapter_id) || $e->chapter_id === $member->chapter_id);

            if ($events->isNotEmpty() && MemberMail::canReceive($member, 'digest')) {
                $member->notify((new EventDigestNotification($events->values()))->delay(MemberMail::pace($i++)));
            }
        });
    }
}
