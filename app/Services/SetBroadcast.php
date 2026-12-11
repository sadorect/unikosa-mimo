<?php

namespace App\Services;

use App\Models\Set;
use App\Models\User;
use App\Notifications\SetMessageNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * A set coordinator emailing their whole set. Sent as separate emails, so
 * members never see each other's addresses; members who switched set messages
 * off are left out; and a set can only be written to a few times a day.
 */
class SetBroadcast
{
    public const MAX_PER_DAY = 3;
    /** Seconds between queued emails, to keep the sending reputation safe. */
    public const SPACING = 3;

    public static function mayMessage(User $user, Set $set): bool
    {
        return $user->hasRole('super_admin')
            || $user->coordinatedSets()->whereKey($set->id)->exists();
    }

    /** Sets this person may write to. */
    public static function setsFor(User $user): Collection
    {
        return $user->hasRole('super_admin')
            ? Set::orderByDesc('year')->get()
            : $user->coordinatedSets()->orderByDesc('year')->get();
    }

    /** Approved members of the set who have not opted out, excluding the sender. */
    public static function recipientsQuery(Set $set, ?User $sender = null): Builder
    {
        return User::query()
            ->where('graduating_set_id', $set->id)
            ->where('status', 'approved')
            ->whereNotNull('email')
            ->when($sender, fn (Builder $q) => $q->whereKeyNot($sender->id))
            ->whereDoesntHave('profilePrivacy', fn (Builder $q) => $q->where('notify_set_messages', false));
    }

    public static function sentToday(Set $set): int
    {
        return Activity::query()
            ->where('log_name', 'set-messages')
            ->where('properties->set_id', $set->id)
            ->where('created_at', '>=', now()->subDay())
            ->count();
    }

    /** @return array{sent:int, opted_out:int} */
    public static function send(User $sender, Set $set, string $subject, string $body, bool $copyToSender = false): array
    {
        if (! static::mayMessage($sender, $set)) {
            throw new AuthorizationException('You do not coordinate this set.');
        }

        if (static::sentToday($set) >= self::MAX_PER_DAY) {
            throw ValidationException::withMessages([
                'data.body' => 'This set has already had '.self::MAX_PER_DAY.' messages in the last 24 hours. Please try again tomorrow.',
            ]);
        }

        $recipients = static::recipientsQuery($set, $sender)->get();
        $optedOut = User::query()->where('graduating_set_id', $set->id)->where('status', 'approved')->whereKeyNot($sender->id)
            ->whereHas('profilePrivacy', fn (Builder $q) => $q->where('notify_set_messages', false))->count();

        if ($copyToSender) {
            $recipients->push($sender);
        }

        foreach ($recipients->values() as $i => $recipient) {
            $recipient->notify(
                (new SetMessageNotification($set, $sender, $subject, $body))
                    ->delay(now()->addSeconds($i * self::SPACING))
            );
        }

        activity('set-messages')
            ->causedBy($sender)
            ->performedOn($set)
            ->event('set-message.sent')
            ->withProperties([
                'set_id' => $set->id,
                'subject' => $subject,
                'recipients' => $recipients->count(),
                'opted_out' => $optedOut,
            ])
            ->log("Emailed {$set->name}: {$subject}");

        return ['sent' => $recipients->count(), 'opted_out' => $optedOut];
    }
}
