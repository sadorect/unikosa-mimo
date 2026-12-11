<?php

namespace App\Filament\Widgets\Concerns;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Dashboard numbers follow the same visibility rules as the member list:
 * super admins see everyone, set coordinators only their own sets.
 */
trait ScopedDashboardData
{
    protected static function members(): Builder
    {
        return UserResource::getEloquentQuery();
    }

    protected static function canSeeMembers(): bool
    {
        return UserResource::canViewAny();
    }

    protected static function can(string ...$permissions): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return (bool) $user?->hasAnyPermission($permissions);
    }
}
