<?php

namespace App\Notifications;

use App\Models\BusinessListing;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The email form, for members who asked for it. The bell entry is written by the job. */
class BusinessListingAnnouncement extends Notification implements ShouldQueue
{
    use Queueable;

    /** A listing deleted before the email goes out just drops the email. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public BusinessListing $listing,
        public string $headline,
        public string $url,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->headline)
            ->greeting("Hello {$notifiable->name},")
            ->line($this->headline.'.')
            ->action('View listing', $this->url)
            ->line('You asked for these emails. To stop them, open Edit Profile and change your notification settings.');
    }
}
