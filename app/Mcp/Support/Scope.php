<?php

namespace App\Mcp\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which members and sets a person may see through the MCP server. Mirrors
 * UserResource::getEloquentQuery(): super admins see everyone, anybody else
 * only the sets they coordinate.
 */
class Scope
{
    /** Set ids this person is limited to, or null for every set. */
    public static function setIds(User $user): ?array
    {
        if ($user->hasRole('super_admin')) {
            return null;
        }

        return $user->coordinatedSets()->pluck('sets.id')->all();
    }

    public static function members(User $user): Builder
    {
        $query = User::query();
        $sets = self::setIds($user);

        return $sets === null ? $query : $query->whereIn('graduating_set_id', $sets);
    }

    public static function canSeeMembers(User $user): bool
    {
        return $user->hasRole('super_admin') || $user->coordinatedSets()->exists();
    }

    public static function canSeeSet(User $user, int $setId): bool
    {
        $sets = self::setIds($user);

        return $sets === null || in_array($setId, $sets, true);
    }

    /** Kobo to "₦12,345". */
    public static function naira(int $kobo): string
    {
        return ($kobo < 0 ? '-' : '').'₦'.number_format(abs($kobo) / 100, abs($kobo) % 100 ? 2 : 0);
    }
}
