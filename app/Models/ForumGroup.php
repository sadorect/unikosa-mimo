<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ForumGroup extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['name', 'slug', 'description', 'type', 'set_id', 'chapter_id', 'created_by', 'is_moderated'];

    protected $casts = ['is_moderated' => 'boolean'];

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function (ForumGroup $group) {
            if (empty($group->slug)) {
                $group->slug = Str::slug($group->name);
            }
        });
    }

    public const MODERATOR_PERMISSIONS = ['manage forum', 'moderate content'];

    /**
     * The groups this member may read and post in. Interest groups are open to
     * every member; set and chapter groups belong to their own people. A set or
     * chapter group that has lost its set or chapter matches nobody, so it is
     * left to the moderators rather than falling open.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->canAny(self::MODERATOR_PERMISSIONS)) {
            return $query;
        }

        $setIds = $user->coordinatedSets()->pluck('sets.id')->push($user->graduating_set_id)->filter();
        $chapterIds = Chapter::where('head_id', $user->id)->pluck('id')->push($user->chapter_id)->filter();

        return $query->where(fn (Builder $groups) => $groups
            ->where('type', 'interest')
            ->orWhere(fn (Builder $set) => $set->where('type', 'set')->whereIn('set_id', $setIds))
            ->orWhere(fn (Builder $chapter) => $chapter->where('type', 'chapter')->whereIn('chapter_id', $chapterIds)));
    }

    public function isVisibleTo(User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(ForumPost::class);
    }
}
