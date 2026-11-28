<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ForumPost extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['forum_group_id', 'user_id', 'title', 'body', 'status', 'post_type'];

    /** What may appear in a list: approved, and in a group the member can read. */
    public function scopeListedFor(Builder $query, User $user): Builder
    {
        return $query->where('status', 'approved')
            ->whereHas('group', fn (Builder $group) => $group->visibleTo($user));
    }

    /** Opening one post. Authors may also see their own while it awaits moderation. */
    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->group?->isVisibleTo($user)
            && ($this->status === 'approved'
                || $this->user_id === $user->id
                || $user->canAny(ForumGroup::MODERATOR_PERMISSIONS));
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ForumGroup::class, 'forum_group_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ForumReply::class);
    }
}
