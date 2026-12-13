<?php

namespace App\Models;

use App\Jobs\AnnounceBusinessListing;
use App\Support\HtmlSanitizer;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class BusinessListing extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['user_id', 'name', 'slug', 'description', 'category', 'website', 'contact_email', 'contact_phone', 'logo', 'status'];

    /** A change to any of these on a visible listing is worth telling members about. */
    private const ANNOUNCED_FIELDS = ['name', 'description', 'category', 'website', 'contact_email', 'contact_phone', 'logo'];

    protected function description(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => HtmlSanitizer::clean($value));
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function (BusinessListing $listing) {
            if (empty($listing->slug)) {
                $listing->slug = static::uniqueSlug((string) $listing->name);
            }
        });
    }

    /**
     * The slug column is unique (deleted rows included) and the name is not, so two
     * businesses called the same thing, or a name with no Latin letters, used to hit
     * the constraint and 500. Links use the id, so the slug only has to be distinct.
     */
    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'business';
        $slug = $base;

        for ($i = 2; static::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /**
     * Hooked here rather than in a controller so that the admin panel, which is
     * where listings are approved and edited, is covered too. Pending listings
     * are not announced: nobody else can open them yet.
     */
    protected static function booted(): void
    {
        static::created(fn (BusinessListing $listing) => $listing->announceIfVisible('new'));

        static::updated(function (BusinessListing $listing) {
            if ($listing->wasChanged('status')) {
                $listing->announceIfVisible($listing->announced_at ? 'updated' : 'new');

                return;
            }

            // View counts and re-saves that change nothing are not updates.
            $tidy = fn ($value) => trim(preg_replace('/\s+/u', ' ', (string) $value));
            $changed = collect(self::ANNOUNCED_FIELDS)->contains(
                fn (string $field) => $listing->wasChanged($field) && $tidy($listing->getOriginal($field)) !== $tidy($listing->{$field})
            );

            if ($changed) {
                $listing->announceIfVisible('updated');
            }
        });
    }

    private function announceIfVisible(string $kind): void
    {
        if ($this->status !== 'approved') {
            return;
        }

        AnnounceBusinessListing::dispatch($this->getKey(), $kind, auth()->id())
            ->delay(now()->addMinutes(AnnounceBusinessListing::DELAY_MINUTES));
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
