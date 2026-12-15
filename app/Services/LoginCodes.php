<?php

namespace App\Services;

use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Signing in with a one-time code sent by email, instead of a password.
 *
 * Safeguards, all here:
 * - 6 digits, stored only as a bcrypt hash, 10 minutes, single use.
 * - Works only in the browser that asked for it (a random token kept in
 *   that browser's session; only its hash is stored).
 * - 5 wrong guesses burn the code; a new code cancels the old one.
 * - Sending is limited per address (3 per 15 minutes, 8 per day) and per
 *   IP address (10 per hour), so the feature can't be used to flood
 *   someone's inbox; guessing is limited per IP and per account.
 * - Asking for a code gives the same answer, in about the same time,
 *   whether or not the address has an account.
 * - Two-factor authentication still applies: the code replaces the
 *   password, never the second step.
 * - Every code sent, burnt and used is written to the audit log.
 */
class LoginCodes
{
    public const DIGITS = 6;

    public const MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const PER_EMAIL_15_MIN = 3;

    public const PER_EMAIL_DAY = 8;

    public const PER_IP_HOUR = 10;

    /** Wrong codes allowed against one account across all its codes, per hour. */
    public const GUESSES_PER_ACCOUNT_HOUR = 15;

    public const SESSION_EMAIL = 'login_code.email';

    public const SESSION_TOKEN = 'login_code.token';

    public static function enabled(): bool
    {
        return Setting::get('login_code_enabled', 'true') !== 'false';
    }

    /**
     * Seconds until this address or IP may ask again, or null when it may ask now.
     * Hits the counters when it may.
     */
    public function throttle(string $email, ?string $ip): ?int
    {
        $keys = [
            ['login-code:email15:'.sha1($email), self::PER_EMAIL_15_MIN, 900],
            ['login-code:emailday:'.sha1($email), self::PER_EMAIL_DAY, 86400],
            ['login-code:ip:'.$ip, self::PER_IP_HOUR, 3600],
        ];

        foreach ($keys as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return RateLimiter::availableIn($key);
            }
        }

        foreach ($keys as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        return null;
    }

    /** Who may get a code: an existing, claimed, not-rejected account. */
    public function eligibleUser(string $email): ?User
    {
        $user = User::whereRaw('LOWER(email) = ?', [Str::lower($email)])->first();

        if (! $user || $user->status === 'rejected') {
            return null;
        }

        // A pre-loaded profile nobody has claimed yet must go through the
        // claim page, which checks the set and sets a password.
        if ($user->imported && ! $user->account_claimed) {
            return null;
        }

        return $user;
    }

    /**
     * Start a request from this browser. Always stores the email and a fresh
     * browser token, so the next screen looks the same for every address.
     */
    public function request(Request $request, string $email): void
    {
        $token = Str::random(40);
        $request->session()->put([self::SESSION_EMAIL => $email, self::SESSION_TOKEN => $token]);

        $code = str_pad((string) random_int(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', STR_PAD_LEFT);
        $hash = Hash::make($code); // made either way: keeps the timing the same

        $user = $this->eligibleUser($email);
        if (! $user) {
            return;
        }

        // One live code per account: a new one cancels any earlier one.
        LoginCode::where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);

        LoginCode::create([
            'user_id' => $user->id,
            'code_hash' => $hash,
            'browser_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::MINUTES),
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);

        Mail::to($user->email)->queue(new LoginCodeMail(
            $user, $code, self::MINUTES, $request->ip(), self::describeDevice($request->userAgent()),
        ));

        activity('auth')->performedOn($user)
            ->withProperties(['ip' => $request->ip()])
            ->event('login_code.sent')
            ->log('Sign-in code emailed');
    }

    /**
     * Check a typed code against this browser's request.
     *
     * @return array{0: ?User, 1: ?string} the user, or null and the reason to show
     */
    public function verify(Request $request, string $typed): array
    {
        $wrong = 'That code is not right, or it has expired. Check the latest email we sent, or ask for a new code.';

        $email = $request->session()->get(self::SESSION_EMAIL);
        $token = $request->session()->get(self::SESSION_TOKEN);
        if (! $email || ! $token) {
            return [null, 'Ask for a sign-in code first.'];
        }

        $user = $this->eligibleUser($email);
        $code = $user
            ? LoginCode::where('user_id', $user->id)
                ->where('browser_hash', hash('sha256', $token))
                ->whereNull('used_at')
                ->latest('id')
                ->first()
            : null;

        if (! $code || ! $code->isUsable()) {
            Hash::check($typed, '$2y$12$'.str_repeat('a', 53)); // same timing as a real check

            return [null, $wrong];
        }

        $guesses = 'login-code:guess:'.$user->id;
        if (RateLimiter::tooManyAttempts($guesses, self::GUESSES_PER_ACCOUNT_HOUR)) {
            $code->forceFill(['used_at' => now()])->save();

            return [null, 'Too many wrong codes for this account. Please wait an hour, or sign in with your password.'];
        }

        if (! Hash::check($typed, $code->code_hash)) {
            RateLimiter::hit($guesses, 3600);
            $code->increment('attempts');

            if ($code->attempts >= self::MAX_ATTEMPTS) {
                $code->forceFill(['used_at' => now()])->save();
                activity('auth')->performedOn($user)
                    ->withProperties(['ip' => $request->ip()])
                    ->event('login_code.burnt')
                    ->log('Sign-in code cancelled after too many wrong tries');

                return [null, 'Too many wrong tries, so that code has been cancelled. Ask for a new one.'];
            }

            return [null, $wrong];
        }

        // Claim it atomically: two submits of the same code can't both win.
        $claimed = LoginCode::whereKey($code->id)->whereNull('used_at')->update(['used_at' => now()]);
        if ($claimed !== 1) {
            return [null, $wrong];
        }

        RateLimiter::clear($guesses);
        $request->session()->forget([self::SESSION_EMAIL, self::SESSION_TOKEN]);

        activity('auth')->performedOn($user)->causedBy($user)
            ->withProperties(['ip' => $request->ip()])
            ->event('login_code.used')
            ->log('Signed in with an emailed code');

        return [$user, null];
    }

    /** "Chrome on Windows" — enough for a member to recognise their own device. */
    public static function describeDevice(?string $agent): ?string
    {
        if (! $agent) {
            return null;
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'A browser',
        };

        $os = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iPhone/iPad',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'Mac',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? "$browser on $os" : $browser;
    }
}
