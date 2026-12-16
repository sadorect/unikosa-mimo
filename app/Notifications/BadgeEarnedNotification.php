<?php

namespace App\Notifications;

use App\Support\Badges;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "You earned a badge": always in the bell, by email when the member takes invite emails. */
class BadgeEarnedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $badge, public int $approvedInvitees)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return MemberMail::canReceive($notifiable, 'invite_asks') ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $badge = Badges::find($this->badge);
        $next = Badges::nextRecruiterTier($this->approvedInvitees);

        $mail = (new MailMessage)
            ->subject("You've earned the {$badge['name']} badge {$badge['icon']}")
            ->greeting('Well done, '.(strtok((string) $notifiable->name, ' ') ?: $notifiable->name).'!')
            ->line("{$this->approvedInvitees} ".($this->approvedInvitees === 1 ? 'classmate you invited has' : 'classmates you invited have').' now joined '.config('app.name').", so you've earned the {$badge['name']} badge. It now shows on your profile.")
            ->line('Thank you for helping old students find each other again.');

        if ($next) {
            $mail->line('Bring in '.($next['threshold'] - $this->approvedInvitees)." more to reach {$next['name']} {$next['icon']}.");
        }

        $mail->action('See your badge', url('/dashboard#invite'));

        return MemberMail::decorate($mail, $notifiable, 'invite_asks');
    }

    public function toArray(object $notifiable): array
    {
        $badge = Badges::find($this->badge);

        return [
            'type' => 'badge_earned',
            'badge' => $this->badge,
            'message' => "You earned the {$badge['name']} badge {$badge['icon']}: {$this->approvedInvitees} ".($this->approvedInvitees === 1 ? 'classmate' : 'classmates').' you invited have joined.',
            'url' => url('/dashboard#invite'),
        ];
    }
}
