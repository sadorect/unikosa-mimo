<?php

namespace App\Notifications;

use App\Notifications\Concerns\RetriesMailDeferrals;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EventDigestNotification extends Notification implements ShouldQueue
{
    use Queueable, RetriesMailDeferrals;

    /** Checked when the queue reaches it: the member may have unsubscribed meanwhile. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $fresh = $notifiable->fresh();

        return $fresh !== null && MemberMail::canReceive($fresh, 'digest');
    }

    public function __construct(
        public $events,
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Upcoming Events This Week - ' . config('app.name'))
            ->greeting('Hello, ' . $notifiable->name . '!')
            ->line('Here are the upcoming events this week:');

        foreach ($this->events->take(5) as $event) {
            $mail->line('**' . $event->title . '** - ' . $event->start_at->format('M j, Y g:i A'));
            if ($event->location) {
                $mail->line('Location: ' . $event->location);
            }
        }

        return MemberMail::decorate($mail->action('View Events', url('/events'))
            ->line('Don\'t miss out on these community events!'), $notifiable, 'digest');
    }

    public function toArray(object $notifiable): array
    {
        return ['type' => 'event_digest', 'event_count' => $this->events->count()];
    }
}
