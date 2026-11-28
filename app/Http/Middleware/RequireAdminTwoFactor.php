<?php

namespace App\Http\Middleware;

use App\Services\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdminTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // While impersonating, the admin already signed in as themselves and
        // must not be asked to enrol somebody else's account.
        if (config('auth.admin_two_factor_required')
            && $user
            && ! $user->hasEnabledTwoFactorAuthentication()
            && ! app(Impersonation::class)->isActive()) {
            return redirect()->route('account.security')
                ->with('error', 'Set up two-factor authentication to use the admin area.');
        }

        return $next($request);
    }
}
