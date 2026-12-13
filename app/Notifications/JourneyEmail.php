<?php

namespace App\Notifications;

use App\Notifications\Concerns\RetriesMailDeferrals;
use App\Support\EmailJourneys;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/** One step of a member email journey. With no log id it is an admin's test copy. */
class JourneyEmail extends Notification implements ShouldQueue
{
    use Queueable, RetriesMailDeferrals;

    public function __construct(public string $stepKey, public ?int $logId = null, public ?string $anchor = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Things change while an email waits in the queue: claimed, unsubscribed, or already did it. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($this->logId === null) {
            return true;
        }

        $fresh = $notifiable->fresh();
        $category = EmailJourneys::STEPS[$this->stepKey]['category'];

        return $fresh !== null
            && MemberMail::canReceive($fresh, $category)
            && ! EmailJourneys::alreadyDone($fresh, $this->stepKey);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $def = EmailJourneys::STEPS[$this->stepKey];
        $content = EmailJourneys::render(
            EmailJourneys::templateKey($this->stepKey),
            EmailJourneys::variables($notifiable, $this->anchor ? \Illuminate\Support\Carbon::parse($this->anchor) : null),
        );

        $mail = EmailJourneys::fill((new MailMessage)->subject($content['subject']), $content['lines'], (string) $notifiable->name);

        $button = $this->logId
            ? URL::signedRoute('email.click', ['log' => $this->logId])
            : url(EmailJourneys::targetPath($notifiable, $this->stepKey));

        return MemberMail::decorate($mail->action($def['button'], $button), $notifiable, $def['category']);
    }
}
