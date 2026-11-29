<?php

namespace App\Jobs;

use App\Models\BusinessListing;
use App\Models\Setting;
use App\Models\UnikosaNotification;
use App\Models\User;
use App\Notifications\BusinessListingAnnouncement;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Tells members that a business listing appeared or changed, each through the
 * channels they chose.
 *
 * It waits a few minutes and only one can be waiting per listing, so an admin
 * saving several corrections in a row produces one notice, describing the
 * listing as it stands when the notice goes out.
 */
class AnnounceBusinessListing implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const DELAY_MINUTES = 5;

    public int $uniqueFor = 3600;

    /** @param 'new'|'updated' $kind */
    public function __construct(
        public int $listingId,
        public string $kind,
        public ?int $actorId = null,
    ) {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->listingId;
    }

    public function handle(): void
    {
        $listing = BusinessListing::find($this->listingId);

        // Rejected, unpublished or deleted while waiting: nothing to announce.
        if (! $listing || $listing->status !== 'approved') {
            return;
        }

        if (in_array(Setting::where('key', 'business_directory_enabled')->value('value'), ['false', '0'], true)) {
            return;
        }

        $message = $this->kind === 'new'
            ? "New in the Business Directory: {$listing->name}"
            : "Business Directory update: {$listing->name}";
        $url = route('business.show', $listing);
        $emails = collect();

        // All the bell entries or none, so a retry cannot double them.
        DB::transaction(function () use ($message, $url, $emails) {
            User::query()
                ->where('status', 'approved')
                // Whoever made the change already knows about it.
                ->when($this->actorId, fn ($query) => $query->where('id', '!=', $this->actorId))
                ->with('profilePrivacy')
                ->chunkById(500, function ($members) use ($message, $url, $emails) {
                    $now = now();
                    $rows = [];

                    foreach ($members as $member) {
                        if ($member->profilePrivacy?->notify_business_inapp ?? true) {
                            $rows[] = [
                                'user_id' => $member->id,
                                'type' => 'business_listing',
                                'data' => json_encode(['type' => 'business_listing', 'message' => $message, 'url' => $url]),
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }

                        if ($member->profilePrivacy?->notify_business_email ?? false) {
                            $emails->push($member);
                        }
                    }

                    if ($rows !== []) {
                        UnikosaNotification::insert($rows);
                    }
                });
        });

        // Each email is its own queued job, so one bad address holds up nobody.
        $emails->each(fn (User $member) => $member->notify(new BusinessListingAnnouncement($listing, $message, $url)));

        // Straight to the table: this must not look like another change.
        BusinessListing::whereKey($listing->getKey())->toBase()->update(['announced_at' => now()]);
    }
}
