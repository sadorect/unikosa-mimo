<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\LoginCodes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

/** "Email me a sign-in code": the password-free way in. Rules live in LoginCodes. */
class LoginCodeController extends Controller
{
    public function __construct(private LoginCodes $codes) {}

    public function show(Request $request)
    {
        abort_unless(LoginCodes::enabled(), 404);

        $sentTo = $request->session()->get(LoginCodes::SESSION_EMAIL);

        return Inertia::render('Auth/LoginCode', [
            'sentTo' => $sentTo,
            'email' => $sentTo ?: '',
            'minutes' => LoginCodes::MINUTES,
            'digits' => LoginCodes::DIGITS,
            'status' => session('status'),
        ]);
    }

    public function send(Request $request)
    {
        abort_unless(LoginCodes::enabled(), 404);

        $data = $request->validate(['email' => 'required|email:rfc|max:255']);
        $email = Str::lower(trim($data['email']));

        if ($wait = $this->codes->throttle($email, $request->ip())) {
            throw ValidationException::withMessages([
                'email' => 'Too many codes requested. Please try again in '.max(1, (int) ceil($wait / 60)).' minute(s), or sign in with your password.',
            ]);
        }

        $this->codes->request($request, $email);

        return redirect()->route('login-code.show')->with('status',
            "If {$email} belongs to a member account, a ".LoginCodes::DIGITS.'-digit code is on its way. '
            .'It can take a minute to arrive; check your spam folder too.');
    }

    public function verify(Request $request)
    {
        abort_unless(LoginCodes::enabled(), 404);

        $data = $request->validate(['code' => 'required|string|max:20']);
        $typed = preg_replace('/\D/', '', $data['code']);

        [$user, $error] = strlen($typed) === LoginCodes::DIGITS
            ? $this->codes->verify($request, $typed)
            : [null, 'Enter the '.LoginCodes::DIGITS.'-digit code from the email.'];

        if (! $user) {
            throw ValidationException::withMessages(['code' => $error]);
        }

        // The code stands in for the password only: two-factor still applies.
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => false]);

            return redirect()->route('two-factor.login');
        }

        Auth::guard(config('fortify.guard'))->login($user);
        $request->session()->regenerate();

        // The admin panel is not an Inertia page, so finish with a full page load.
        return Inertia::location($request->session()->pull('url.intended', Fortify::redirects('login')));
    }

    /** Start again with a different address. */
    public function reset(Request $request)
    {
        $request->session()->forget([LoginCodes::SESSION_EMAIL, LoginCodes::SESSION_TOKEN]);

        return redirect()->route('login-code.show');
    }
}
