<?php

namespace App\Http\Middleware;

use App\Mcp\Support\McpAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate in front of /mcp, after auth:api has found the token's owner.
 *
 * A token is only good here if it was issued for MCP (scope mcp:use), so the
 * tokens the chapter sites hold for single sign-on can never drive the admin
 * tools. The holder must still be an approved admin or set coordinator today,
 * and the whole server can be switched off in Site Settings.
 */
class EnsureMcpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! McpAccess::enabled()) {
            return response()->json(['error' => 'The UNIKOSA MCP server is switched off.'], 503);
        }

        $user = $request->user();

        if (! $user || ! $user->tokenCan(McpAccess::SCOPE)) {
            return response()->json(['error' => 'This token was not issued for the MCP server.'], 403);
        }

        if (! McpAccess::allowed($user)) {
            return response()->json(['error' => 'Only admins and set coordinators can use the UNIKOSA MCP server.'], 403);
        }

        // Roles and permissions are all held under the "web" guard, and Spatie
        // checks them under whichever guard is current. Having checked the
        // token, act as the same person signed in to the site, so can(),
        // hasPermissionTo() and assignRole() behave exactly as in the admin
        // panel. setUser() writes no session (this route has none).
        auth()->guard('web')->setUser($user);
        auth()->shouldUse('web');

        return $next($request);
    }
}
