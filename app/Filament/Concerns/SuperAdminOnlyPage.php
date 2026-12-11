<?php

namespace App\Filament\Concerns;

use Illuminate\Support\Facades\Auth;

/**
 * For pages that act on EVERY member on the platform (export, merge, import).
 * The `manage members` permission is also held by set coordinators, who are
 * meant to see and review only their own sets, so it is not enough here.
 *
 * Merging is the sharpest case: it copies the removed account's roles onto the
 * kept one, so a coordinator could otherwise absorb a super admin's account.
 */
trait SuperAdminOnlyPage
{
    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
    }

    /**
     * Livewire calls skip canAccess() once the page is mounted, so every
     * action method re-checks.
     */
    protected function requireSuperAdmin(): void
    {
        abort_unless(static::canAccess(), 403);
    }
}
