<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\BirthdayNotification;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendBirthdayReminders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function handle(): void
    {
        $today = now();

        $i = 0;

        MemberMail::activeRecipients()
            ->with('profilePrivacy')
            ->whereNotNull('date_of_birth')
            ->whereRaw('EXTRACT(MONTH FROM date_of_birth) = ?', [$today->month])
            ->whereRaw('EXTRACT(DAY FROM date_of_birth) = ?', [$today->day])
            ->each(function (User $user) use (&$i) {
                if (MemberMail::canReceive($user, 'birthday')) {
                    $user->notify((new BirthdayNotification())->delay(MemberMail::pace($i++)));
                }
            });
    }
}
