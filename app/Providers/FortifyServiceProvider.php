<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Http\Responses\TwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        Fortify::loginView(fn () => Inertia::render('Auth/Login', [
            'loginCodeEnabled' => \App\Services\LoginCodes::enabled(),
        ]));
        Fortify::registerView(fn (Request $request) => Inertia::render('Auth/Register', [
            'sets' => \App\Models\Set::orderByDesc('year')->orderBy('name')->get(['id', 'name'])->all(),
            'chapters' => \App\Models\Chapter::orderBy('name')->get(['id', 'name'])->all(),
            'preselectedSet' => $request->integer('set') ?: null,
            'inviterName' => \App\Http\Controllers\InviteController::inviterFor($request)?->name,
            'inviterSetId' => \App\Http\Controllers\InviteController::inviterFor($request)?->graduating_set_id,
        ]));
        Fortify::requestPasswordResetLinkView(fn () => Inertia::render('Auth/ForgotPassword', [
            'loginCodeEnabled' => \App\Services\LoginCodes::enabled(),
        ]));
        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('Auth/ResetPassword', [
            'token' => $request->route('token'),
            'email' => $request->email,
        ]));
        Fortify::confirmPasswordView(fn () => Inertia::render('Auth/ConfirmPassword'));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('Auth/TwoFactorChallenge'));

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());
            return Limit::perMinute(5)->by($throttleKey);
        });

        // Email sign-in codes. Named limiters, so their counts are their own and
        // a member who is over sees a message on the form, not a bare 429 page.
        // The per-address and per-account limits are in App\Services\LoginCodes.
        RateLimiter::for('login-code-send', fn (Request $request) => Limit::perMinute(6)
            ->by('login-code-send|'.$request->ip())
            ->response(fn () => back()->withErrors(['email' => 'Too many requests. Please wait a minute and try again.'])));

        RateLimiter::for('login-code-verify', fn (Request $request) => Limit::perMinute(10)
            ->by('login-code-verify|'.$request->ip())
            ->response(fn () => back()->withErrors(['code' => 'Too many tries. Please wait a minute and try again.'])));

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');
            return Limit::perMinute(10)->by(($credentialId ?: $request->session()->getId()).'|'.$request->ip());
        });
    }
}
