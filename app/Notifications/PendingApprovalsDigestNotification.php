<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * The Monday reminder to a set coordinator: who is still waiting for approval
 * in the sets they coordinate. Never sent when nobody is waiting.
 */
class PendingApprovalsDigestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private const LISTED = 10;

    /** @param Collection<int, \App\Models\User> $pending newest first, already limited to this coordinator's sets */
    public function __construct(public Collection $pending, public int $total, public ?Collection $unclaimed = null, public ?Collection $badges = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $unclaimed = $this->unclaimed ?? new Collection;
        $mail = (new MailMessage)->greeting('Hello '.$notifiable->name.',');

        if ($this->total > 0) {
            $mail->subject($this->total === 1 ? '1 member is waiting for your approval' : "{$this->total} members are waiting for your approval")
                ->line('These sign-ups are still waiting for a decision in the sets you coordinate:');

            foreach ($this->pending->take(self::LISTED) as $member) {
                $mail->line('• '.$member->name.' ('.($member->graduatingSet?->name ?? 'no set').'), signed up '.$member->created_at->diffForHumans());
            }

            if ($this->total > self::LISTED) {
                $mail->line('…and '.($this->total - self::LISTED).' more.');
            }

            $mail->action('Review sign-ups', url('/admin/users?tableFilters[status][value]=pending'))
                ->line('If you do not recognise someone as a member of your set, please reject the request.');
        } else {
            $mail->subject($unclaimed->count() === 1 ? '1 classmate has not claimed their profile yet' : $unclaimed->count().' classmates have not claimed their profile yet');
        }

        if ($unclaimed->isNotEmpty()) {
            $mail->line('**Not joined yet.** These classmates have a profile waiting from the registration form:');

            foreach ($unclaimed->take(self::LISTED) as $member) {
                $mail->line('• '.$member->name.' ('.($member->graduatingSet?->name ?? 'no set').')');
            }

            if ($unclaimed->count() > self::LISTED) {
                $mail->line('…and '.($unclaimed->count() - self::LISTED).' more. Your set page lists them all, with a Remind button beside each.');
            }

            $mail->line('A message you can forward to your set\'s WhatsApp group:')
                ->line('> If you filled in the alumni registration form, your profile on '.config('app.name').' is already waiting. Claim it in two minutes: '.route('claim-profile.show'));
        }

        // Recruiter badges members of these sets earned this week, so the
        // coordinator can thank them.
        if ($this->badges?->isNotEmpty()) {
            $mail->line('**Recruiters to thank.** These members earned a badge this week for bringing classmates in:');

            foreach ($this->badges->take(self::LISTED) as $award) {
                $badge = $award->definition();
                $mail->line('• '.$award->user->name.': '.($badge ? $badge['icon'].' '.$badge['name'] : $award->badge));
            }
        }

        return $mail;
    }
}
