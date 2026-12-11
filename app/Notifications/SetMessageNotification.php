<?php

namespace App\Notifications;

use App\Models\Set;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** An email a set coordinator sends to everyone in their set. Replies go to the coordinator. */
class SetMessageNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Set $set,
        public User $sender,
        public string $subject,
        public string $body,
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
            ->subject('['.$this->set->name.'] '.$this->subject)
            ->replyTo($this->sender->email, $this->sender->name)
            ->greeting('Hello '.$notifiable->name.',');

        // Blank lines separate paragraphs; the text is shown as written.
        foreach (preg_split('/\R{2,}/', trim($this->body)) as $paragraph) {
            $mail->line(str_replace(["\r\n", "\n"], "  \n", trim($paragraph)));
        }

        return $mail
            ->line('— '.$this->sender->name.', coordinator, '.$this->set->name)
            ->line('You are receiving this because you are a member of '.$this->set->name.' on UNIKOSA. You can turn these emails off under Notifications on your Profile.');
    }
}
