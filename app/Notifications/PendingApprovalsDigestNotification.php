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
    public function __construct(public Collection $pending, public int $total)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->total === 1 ? '1 member is waiting for your approval' : "{$this->total} members are waiting for your approval")
            ->greeting('Hello '.$notifiable->name.',')
            ->line('These sign-ups are still waiting for a decision in the sets you coordinate:');

        foreach ($this->pending->take(self::LISTED) as $member) {
            $mail->line('• '.$member->name.' ('.($member->graduatingSet?->name ?? 'no set').'), signed up '.$member->created_at->diffForHumans());
        }

        if ($this->total > self::LISTED) {
            $mail->line('…and '.($this->total - self::LISTED).' more.');
        }

        return $mail
            ->action('Review sign-ups', url('/admin/users?tableFilters[status][value]=pending'))
            ->line('If you do not recognise someone as a member of your set, please reject the request.');
    }
}
