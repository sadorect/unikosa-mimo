<?php

namespace App\Models\Passport;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Client as BaseClient;

class Client extends BaseClient
{
    /**
     * Skip the OAuth consent screen for first-party clients.
     *
     * Every client issued by this identity provider is a first-party
     * chapter site owned by the same organisation (e.g. Unikosana North
     * America), so prompting the member to "authorize" our own app is
     * unnecessary friction. A hypothetical third-party client (one created
     * with an owner) still receives the standard consent screen.
     */
    public function skipsAuthorization(Authenticatable $user, array $scopes): bool
    {
        // MCP clients register themselves (no owner, no secret) and would
        // otherwise count as first party. Only clients this site created and
        // holds a secret for skip the screen, and never for MCP access.
        return $this->firstParty()
            && $this->confidential()
            && ! in_array(\App\Mcp\Support\McpAccess::SCOPE, $scopes, true);
    }

    /** Registered by an MCP client rather than created here. */
    public function isMcpClient(): bool
    {
        return ! $this->confidential() && in_array('authorization_code', (array) $this->grant_types, true);
    }
}
