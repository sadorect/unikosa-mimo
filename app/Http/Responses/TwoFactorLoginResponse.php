<?php

namespace App\Http\Responses;

use Inertia\Inertia;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Fortify;

/**
 * The code screen is an Inertia page, but where it leads may not be: the admin
 * panel is Filament. Inertia shows a non-Inertia reply inside a popup, so the
 * last step of signing in is always a full page load.
 */
class TwoFactorLoginResponse implements TwoFactorLoginResponseContract
{
    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return response()->noContent();
        }

        return Inertia::location($request->session()->pull('url.intended', Fortify::redirects('login')));
    }
}
