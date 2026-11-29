<?php

namespace App\Models;

use App\Support\ServiceCategories;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A member's opt-in "available for hire" entry. One per member, off until they switch it on. */
class ServiceListing extends Model
{
    protected $fillable = ['user_id', 'is_active', 'categories', 'description', 'areas', 'portfolio_url'];

    protected $casts = [
        'is_active' => 'boolean',
        'categories' => 'array',
        'removed_at' => 'datetime',
    ];

    protected $attributes = ['is_active' => false];

    protected static function booted(): void
    {
        static::saving(function (ServiceListing $listing) {
            $listing->search_text = trim(implode(' ', [
                ...array_map(ServiceCategories::searchWords(...), $listing->categories ?? []),
                (string) $listing->description,
                (string) $listing->areas,
            ]));
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function removedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by_id');
    }

    /** Showing to other members: switched on, and not taken down by an administrator. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_active', true)->whereNull('removed_at');
    }

    public function isLive(): bool
    {
        return $this->is_active && $this->removed_at === null;
    }

    /** @return array<int, string> */
    public function categoryLabels(): array
    {
        return array_values(array_intersect_key(ServiceCategories::labels(), array_flip($this->categories ?? [])));
    }

    public function publicData(): array
    {
        return [
            'categories' => $this->categoryLabels(),
            'description' => $this->description,
            'areas' => $this->areas,
            'portfolio_url' => $this->portfolio_url,
        ];
    }

    /**
     * Takes the listing down. The member can still edit it but cannot put it
     * back; only reinstate() does that.
     */
    public function takeDown(User $admin, ?string $reason = null): void
    {
        $this->forceFill([
            'removed_at' => now(),
            'removed_by_id' => $admin->id,
            'removal_reason' => $reason ?: null,
        ])->save();

        UnikosaNotification::create([
            'user_id' => $this->user_id,
            'type' => 'service_listing_removed',
            'data' => [
                'type' => 'service_listing_removed',
                'message' => 'An administrator removed your "Available for hire" listing.'.($reason ? " Reason: {$reason}" : ''),
                'url' => route('profile.edit').'#services',
            ],
        ]);
    }

    public function reinstate(): void
    {
        $this->forceFill(['removed_at' => null, 'removed_by_id' => null, 'removal_reason' => null])->save();
    }
}
