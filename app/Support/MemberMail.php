<?php

namespace App\Support;

use App\Models\ProfilePrivacy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/**
 * The rules for every email that is not strictly necessary: who may get one,
 * the unsubscribe link and headers it carries, and how fast a batch goes out.
 * Sign-in codes, approvals, loan notices and receipts do not come through here.
 */
class MemberMail
{
    /** Category => what the member sees on the unsubscribe page. */
    public const CATEGORIES = [
        'claim' => 'reminders to claim your profile',
        'tips' => 'tips and highlights',
        'digest' => 'the monthly update and digests',
        'invite_asks' => 'invitations to help bring classmates in',
        'birthday' => 'birthday greetings',
    ];

    /** Category => its switch on profile_privacy. "claim" has none: unclaimed people have no settings page. */
    public const SWITCHES = [
        'tips' => 'email_tips',
        'digest' => 'email_digest',
        'invite_asks' => 'email_invite_asks',
        'birthday' => 'email_birthday',
    ];

    /** Seconds between two emails of one batch. The local mail server refuses more than 50 a minute. */
    public static function spacing(): int
    {
        return max(1, (int) config('mail.pace_seconds', 5));
    }

    /** When the $i-th email of a batch (counting from 0) should go out. */
    public static function pace(int $i): Carbon
    {
        return now()->addSeconds($i * static::spacing());
    }

    /** Can sign in and use the site: approved, and not an imported profile still waiting to be claimed. */
    public static function isActiveAccount(User $user): bool
    {
        return $user->status === 'approved' && (! $user->imported || $user->account_claimed);
    }

    /** Members who can use the site and have not stopped all email nor had it bounce. */
    public static function activeRecipients(): Builder
    {
        return User::query()
            ->where('status', 'approved')
            ->whereNull('email_opt_out_at')
            ->whereNull('email_bounced_at')
            ->where(fn (Builder $q) => $q->where('imported', false)->orWhere('account_claimed', true));
    }

    public static function canReceive(User $user, string $category): bool
    {
        if ($user->trashed() || ! $user->email || $user->email_opt_out_at || $user->email_bounced_at) {
            return false;
        }

        if ($category === 'claim') {
            return $user->status === 'approved' && $user->imported && ! $user->account_claimed;
        }

        if (! static::isActiveAccount($user)) {
            return false;
        }

        $switch = static::SWITCHES[$category] ?? null;
        if ($switch === null) {
            return true;
        }

        return (bool) ($user->profilePrivacy ?? new ProfilePrivacy)->{$switch};
    }

    public static function unsubscribeUrl(User $user, string $category): string
    {
        return URL::signedRoute('email.unsubscribe', ['user' => $user->id, 'category' => $category]);
    }

    /** Adds the footer links and the one-click unsubscribe headers. */
    public static function decorate(MailMessage $mail, User $user, string $category): MailMessage
    {
        $unsubscribe = static::unsubscribeUrl($user, $category);

        if ($category === 'claim') {
            $mail->line('Not you, or not interested? [Stop these reminders]('.$unsubscribe.').');
        } else {
            $mail->line('You get this as a member of '.config('app.name').'. [Email settings]('.url('/profile#email-settings').') · [Unsubscribe]('.$unsubscribe.')');
        }

        return $mail->withSymfonyMessage(function (Email $message) use ($unsubscribe) {
            $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
            $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        });
    }
}
