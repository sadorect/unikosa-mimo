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

/** The monthly update for one member. With no log id it is an admin's test copy. */
class MonthlyUpdateNotification extends Notification implements ShouldQueue
{
    use Queueable, RetriesMailDeferrals;

    public function __construct(public array $content, public ?int $logId = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($this->logId === null) {
            return true;
        }

        $fresh = $notifiable->fresh();

        return $fresh !== null && MemberMail::canReceive($fresh, 'digest');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->content;
        $opening = EmailJourneys::render('monthly_update', [
            'first_name' => $c['first_name'], 'month' => $c['month'], 'set_name' => $c['set_name'],
        ]);

        $mail = EmailJourneys::fill((new MailMessage)->subject($opening['subject']), $opening['lines'], (string) $notifiable->name);

        if ($c['new_in_set_count']) {
            $others = $c['new_in_set_count'] - count($c['new_in_set']);
            $mail->line('**New in '.$c['set_name'].':** '.implode(', ', $c['new_in_set']).($others > 0 ? " and {$others} more" : '').'.');
        }

        if ($c['events']) {
            $mail->line('**Coming up**');
            foreach ($c['events'] as $event) {
                $mail->line('• ['.$event['title'].']('.url($event['url']).'), '.$event['when'].($event['where'] ? ', '.$event['where'] : ''));
            }
        }

        if ($c['jobs_count']) {
            $mail->line('**Jobs:** '.$c['jobs_count'].' new '.($c['jobs_count'] === 1 ? 'role' : 'roles').', including '.implode('; ', $c['jobs']).'. [See the job board]('.url('/jobs').')');
        }

        if ($c['businesses']) {
            $mail->line('**New in the Business Directory:** '.implode(', ', $c['businesses']).'. [Browse]('.url('/business').')');
        }

        if ($c['elections']) {
            $mail->line('**Elections open:** '.implode(', ', $c['elections']).'. [Take part]('.url('/elections').')');
        }

        if ($c['campaigns']) {
            $mail->line('**Campaigns:** '.implode(', ', $c['campaigns']).'. [See the campaigns]('.url('/campaigns').')');
        }

        if ($c['story']) {
            $mail->line('**Story of the month:** ['.$c['story']['title'].']('.url($c['story']['url']).')'.($c['story']['excerpt'] ? ' '.mb_strimwidth(strip_tags($c['story']['excerpt']), 0, 160, '…') : ''));
        }

        if ($c['fastest_set']) {
            $mail->line('**Fastest-growing set:** '.$c['fastest_set']['name'].', with '.$c['fastest_set']['joined'].' '.($c['fastest_set']['joined'] === 1 ? 'member' : 'members').' joining this month.');
        }

        if ($c['leaders']) {
            $mail->line('**Set challenge, most complete sets:** '.implode('; ', array_map(fn ($s) => $s['name'].' '.$s['percent'].'%', $c['leaders'])).'.');
        }

        if ($c['theme']) {
            [$title, $text, $button, $path] = $c['theme'];
            $mail->line('**'.$title.'.** '.$text);
            $target = $this->logId ? URL::signedRoute('email.click', ['log' => $this->logId]) : url($path);
            $mail->action($button, $target);
        } else {
            $mail->action('Open my dashboard', $this->logId ? URL::signedRoute('email.click', ['log' => $this->logId]) : url('/dashboard'));
        }

        return MemberMail::decorate($mail, $notifiable, 'digest');
    }
}
