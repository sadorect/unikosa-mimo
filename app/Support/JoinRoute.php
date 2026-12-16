<?php

namespace App\Support;

use App\Models\User;

/** How a member came into the network, in words a reviewer can act on. */
class JoinRoute
{
    public const WEBSITE = 'website';
    public const INVITE = 'invite';
    public const APP = 'app';
    public const ADMIN = 'admin';
    public const IMPORT = 'import';

    /** "Invited by Ada Obi (Set of 2023)", "Signed up on the website", ... Load invitedBy.graduatingSet first in lists. */
    public static function describe(User $user): string
    {
        $inviter = $user->invitedBy;
        $route = $user->joined_via ?? ($user->imported ? self::IMPORT : ($inviter ? self::INVITE : null));

        return match ($route) {
            self::INVITE => $inviter ? 'Invited by '.self::person($inviter) : 'Invited (inviter no longer here)',
            self::APP => 'Signed up in the app',
            self::ADMIN => 'Added by an admin',
            self::IMPORT => 'Imported from the alumni records'
                .($user->account_claimed ? ', claimed' : ', not claimed yet')
                .($inviter ? ' via '.self::person($inviter)."'s link" : ''),
            self::WEBSITE => 'Signed up on the website',
            default => 'Signed up themselves',
        };
    }

    /** Short form for filters and badges. */
    public static function options(): array
    {
        return [
            self::WEBSITE => 'Website',
            self::INVITE => 'Invite link',
            self::APP => 'App',
            self::ADMIN => 'Added by admin',
            self::IMPORT => 'Alumni records import',
        ];
    }

    private static function person(User $inviter): string
    {
        $set = $inviter->graduatingSet?->name;

        return $inviter->name.($set ? " ({$set})" : '');
    }
}
