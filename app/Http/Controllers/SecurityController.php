<?php

namespace App\Http\Controllers;

use App\Services\Impersonation;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SecurityController extends Controller
{
    /** The page only. Every change goes through Fortify's own routes. */
    public function show(Request $request, Impersonation $impersonation)
    {
        // Nobody sets up or reads another person's second factor.
        abort_if($impersonation->isActive(), 403, 'Stop signing in as this member to manage security settings.');

        $user = $request->user();

        return Inertia::render('Account/Security', [
            'enabled' => $user->hasEnabledTwoFactorAuthentication(),
            'pending' => $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null,
        ]);
    }
}
