<?php

namespace App\Models;

use App\Support\Badges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemberBadge extends Model
{
    protected $fillable = ['user_id', 'badge', 'awarded_at'];

    protected $casts = ['awarded_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The badge's name, icon and wording, or null for a badge no longer defined. */
    public function definition(): ?array
    {
        return Badges::find($this->badge);
    }
}
