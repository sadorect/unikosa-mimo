<?php

namespace App\Notifications;

use App\Models\Set;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To super admins: a member just claimed a profile in a set nobody coordinates yet. */
class SetNeedsCoordinatorNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public User $member, public Set $set)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->member->name.' claimed a profile in '.$this->set->name.', which has no coordinator')
            ->greeting('Hello '.$notifiable->name.',')
            ->line($this->member->name.' has just claimed their profile in the '.$this->set->name.' set.')
            ->line('Nobody coordinates that set yet. A coordinator approves sign-ups, can message the set and is asked to help bring classmates in.')
            ->action('Open the set in the admin panel', url('/admin/sets/'.$this->set->id.'/edit'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'set_needs_coordinator',
            'message' => $this->member->name.' claimed a profile in '.$this->set->name.', which has no coordinator yet.',
            'url' => '/admin/sets/'.$this->set->id.'/edit',
        ];
    }
}
