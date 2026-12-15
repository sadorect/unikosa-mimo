<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A one-time sign-in code sent by email. See App\Services\LoginCodes. */
class LoginCode extends Model
{
    use Prunable;

    protected $fillable = ['user_id', 'code_hash', 'browser_hash', 'attempts', 'expires_at', 'used_at', 'ip', 'user_agent'];

    protected $hidden = ['code_hash', 'browser_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    /** Kept a week for looking into abuse, then removed. */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(7));
    }
}
