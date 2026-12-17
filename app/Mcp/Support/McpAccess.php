<?php

namespace App\Mcp\Support;

use App\Models\Setting;
use App\Models\User;
use Laravel\Mcp\Server\Registrar;

/** Who may use the MCP server at all. What each person may do is decided per tool. */
class McpAccess
{
    public const SCOPE = Registrar::OAUTH_SCOPE;

    public const SETTING = 'mcp_enabled';

    public static function enabled(): bool
    {
        return Setting::get(self::SETTING, 'true') !== 'false';
    }

    /** Approved admins (any admin role) and set coordinators. */
    public static function allowed(User $user): bool
    {
        if ($user->trashed() || $user->status !== 'approved') {
            return false;
        }

        return $user->hasRole(['super_admin', 'set_representative', 'chapter_head', 'content_moderator', 'finance_admin', 'loan_officer', 'loan_disburser'])
            || $user->coordinatedSets()->exists();
    }
}
