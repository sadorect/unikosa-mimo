<?php

namespace App\Notifications;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MemberApprovedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($template = EmailTemplate::render('welcome', ['name' => $notifiable->name])) {
            $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $template['body']), fn ($l) => trim($l) !== ''));
            $mail = \App\Support\EmailJourneys::fill((new MailMessage)->subject($template['subject']), $lines, (string) $notifiable->name);

            return $mail->action('View Dashboard', url('/dashboard'));
        }

        $mail = (new MailMessage)->action('View Dashboard', url('/dashboard'));

        // Fallback if the template has been deleted.
        return $mail
            ->subject('Your Profile Has Been Approved!')
            ->greeting('Welcome, ' . $notifiable->name . '!')
            ->line('Your alumni profile has been approved. You now have full access to the platform.')
            ->line('Thank you for joining our alumni community!');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'member_approved',
            'message' => 'Your profile has been approved. Welcome to the community!',
        ];
    }
}
