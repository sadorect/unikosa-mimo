<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\RetriesMailDeferrals;
use App\Support\EmailJourneys;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A classmate asked us to remind an unclaimed member. The member's address is never shown to the classmate. */
class ClassmateClaimReminder extends Notification implements ShouldQueue
{
    use Queueable, RetriesMailDeferrals;

    public function __construct(public User $inviter)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $fresh = $notifiable->fresh();

        return $fresh !== null && MemberMail::canReceive($fresh, 'claim');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $content = EmailJourneys::render('claim_peer_reminder', [
            'name' => $notifiable->name,
            'set_name' => $notifiable->graduatingSet?->name ?? 'your',
            'inviter_name' => $this->inviter->name,
        ]);

        $mail = EmailJourneys::fill((new MailMessage)->subject($content['subject']), $content['lines'], (string) $notifiable->name);

        return MemberMail::decorate($mail->action('Claim my profile', route('claim-profile.show')), $notifiable, 'claim');
    }
}
