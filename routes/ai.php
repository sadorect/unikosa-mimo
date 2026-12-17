<?php

use App\Http\Middleware\EnsureMcpAccess;
use App\Mcp\Servers\UnikosaServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

// OAuth discovery for MCP clients (Claude). Passport's own /oauth/authorize and
// /oauth/token do the rest; MCP clients always get the consent screen
// (App\Models\Passport\Client::skipsAuthorization).
Mcp::oauthRoutes(registration: false);

// Dynamic client registration is public by design, so it is rate limited:
// each call writes an oauth_clients row. Redirects are limited to Claude and
// localhost in config/mcp.php.
Route::post('oauth/register', OAuthRegisterController::class)
    ->middleware('throttle:10,60')
    ->name('mcp.oauth.register');

Mcp::web('/mcp', UnikosaServer::class)
    ->middleware(['auth:api', EnsureMcpAccess::class, 'throttle:120,1']);
