<?php

namespace App\Providers;

use App\Http\Responses\PassportAuthorizationViewResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AuthorizationViewResponse::class, PassportAuthorizationViewResponse::class);

        // No client uses the device flow and it has no screens, so its public
        // routes could only ever fail. Must be set before Passport boots.
        Passport::$deviceCodeGrantEnabled = false;
    }

    public function boot(): void
    {
        // Returned mail goes to the bounce mailbox, where mail:process-bounces reads it.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) {
            if ($address = config('mail.bounce_address')) {
                $event->message->returnPath($address);
            }
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // First-party chapter sites skip the OAuth consent screen.
        Passport::useClientModel(\App\Models\Passport\Client::class);

        // SSO tokens for satellite chapter sites (e.g. Unikosana NA).
        Passport::tokensExpireIn(now()->addDays(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));

        // Worded for the consent screen an admin sees when connecting Claude.
        Passport::tokensCan([
            \App\Mcp\Support\McpAccess::SCOPE => 'Use the UNIKOSA admin tools (MCP) as you: read members, sets, dues, events and moderation queues you can already see, and approve or reject sign-ups you can already review',
        ]);
    }
}
