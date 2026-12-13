<?php

namespace App\Notifications;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an imported member their profile exists and how to claim it. Mail only:
 * they cannot sign in to read an in-app notification until they have claimed.
 */
class ClaimInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Claimed between the click and the queue worker reaching it: say nothing. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $fresh = $notifiable->fresh();

        return $fresh !== null && \App\Support\MemberMail::canReceive($fresh, 'claim');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $claimUrl = route('claim-profile.show');

        $template = EmailTemplate::render('claim_invitation', [
            'name' => $notifiable->name,
            'email' => $notifiable->email,
            'claim_url' => $claimUrl,
        ]);

        if ($template) {
            $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $template['body']), fn ($l) => trim($l) !== ''));
            $mail = \App\Support\EmailJourneys::fill((new MailMessage)->subject($template['subject']), $lines, (string) $notifiable->name);

            return \App\Support\MemberMail::decorate($mail->action('Claim my profile', $claimUrl), $notifiable, 'claim');
        }

        // Fallback if the template has been deleted.
        return \App\Support\MemberMail::decorate((new MailMessage)
            ->subject('Your alumni profile is waiting for you')
            ->greeting('Hello ' . $notifiable->name . ',')
            ->line('We have added your details to the alumni platform from the registration form you filled in.')
            ->line('To start using it, open the claim page, search for your email address (' . $notifiable->email . ') and confirm the 6-digit code we email you. You then choose your own password.')
            ->action('Claim my profile', $claimUrl)
            ->line('If you did not fill in the form, you can ignore this email.'), $notifiable, 'claim');
    }
}
