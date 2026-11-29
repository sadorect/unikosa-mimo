<?php

namespace Tests\Feature;

use App\Jobs\AnnounceBusinessListing;
use App\Models\BusinessListing;
use App\Models\Setting;
use App\Models\UnikosaNotification;
use App\Models\User;
use App\Notifications\BusinessListingAnnouncement;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BusinessListingNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Notification::fake();
    }

    private function member(array $privacy = [], string $status = 'approved'): User
    {
        $user = User::factory()->create(['status' => $status, 'email_verified_at' => now()]);

        if ($privacy !== []) {
            $user->profilePrivacy()->create($privacy);
        }

        return $user;
    }

    private function listing(User $owner, string $status = 'pending'): BusinessListing
    {
        return BusinessListing::create([
            'user_id' => $owner->id, 'name' => 'Ade Foods', 'slug' => 'ade-foods-'.uniqid(),
            'description' => 'Catering', 'category' => 'Food', 'status' => $status,
        ]);
    }

    private function bell(User $user): array
    {
        return UnikosaNotification::where('user_id', $user->id)->orderBy('id')->get()->map(fn ($n) => $n->data['message'])->all();
    }

    public function test_by_default_members_hear_in_the_app_only(): void
    {
        $owner = $this->member();
        $other = $this->member();

        $this->listing($owner)->update(['status' => 'approved']);

        $this->assertSame(['New in the Business Directory: Ade Foods'], $this->bell($other));
        $this->assertSame(['New in the Business Directory: Ade Foods'], $this->bell($owner));
        $this->assertSame(route('business.show', BusinessListing::sole()), UnikosaNotification::first()->data['url']);
        Notification::assertNothingSent();
    }

    public function test_each_member_gets_the_channels_they_chose(): void
    {
        $owner = $this->member();
        $both = $this->member(['notify_business_email' => true]);
        $emailOnly = $this->member(['notify_business_inapp' => false, 'notify_business_email' => true]);
        $neither = $this->member(['notify_business_inapp' => false]);

        $this->listing($owner, 'approved');

        $this->assertCount(1, $this->bell($both));
        $this->assertCount(0, $this->bell($emailOnly));
        $this->assertCount(0, $this->bell($neither));
        Notification::assertSentTo([$both, $emailOnly], BusinessListingAnnouncement::class);
        Notification::assertNotSentTo([$owner, $neither], BusinessListingAnnouncement::class);
    }

    public function test_choices_are_saved_from_the_profile_page(): void
    {
        $member = $this->member();

        $this->actingAs($member)->put(route('profile.privacy.update'), ['notify_business_inapp' => false, 'notify_business_email' => true])
            ->assertSessionHasNoErrors()->assertRedirect();

        $privacy = $member->profilePrivacy()->first();
        $this->assertSame([false, true], [$privacy->notify_business_inapp, $privacy->notify_business_email]);
    }

    public function test_pending_rejected_and_unapproved_get_nothing(): void
    {
        $owner = $this->member();
        $waiting = $this->member(status: 'pending');

        $listing = $this->listing($owner);
        $listing->update(['name' => 'Renamed while pending']);
        $listing->update(['status' => 'rejected']);
        $this->assertSame(0, UnikosaNotification::count());

        $listing->update(['status' => 'approved']);
        $this->assertSame([], $this->bell($waiting));
    }

    public function test_a_real_change_is_announced_but_views_and_empty_saves_are_not(): void
    {
        $owner = $this->member();
        $other = $this->member();
        $listing = $this->listing($owner, 'approved');
        UnikosaNotification::query()->delete();

        $listing = $listing->fresh();
        $listing->increment('views_count');
        $listing->save();
        $listing->update(['description' => 'Catering  ']);
        $listing->update(['website' => '']);
        $this->assertSame([], $this->bell($other));

        $listing->update(['contact_phone' => '0800 000 0000']);
        $this->assertSame(['Business Directory update: Ade Foods'], $this->bell($other));
    }

    public function test_whoever_made_the_change_is_not_told(): void
    {
        $admin = $this->member();
        $other = $this->member();
        $listing = $this->listing($other);
        $this->actingAs($admin);

        $listing->update(['status' => 'approved']);

        $this->assertCount(0, $this->bell($admin));
        $this->assertCount(1, $this->bell($other));
    }

    public function test_quick_successive_edits_queue_one_delayed_notice(): void
    {
        Queue::fake();
        $listing = $this->listing($this->member(), 'approved');
        $listing->update(['name' => 'Second']);
        $listing->update(['name' => 'Third']);

        Queue::assertPushed(AnnounceBusinessListing::class, 1);
        Queue::assertPushed(AnnounceBusinessListing::class, fn ($job) => $job->kind === 'new' && $job->delay !== null);
    }

    public function test_nothing_is_sent_if_the_listing_is_withdrawn_or_the_module_is_off(): void
    {
        $listing = $this->listing($this->member());
        $listing->forceFill(['status' => 'rejected'])->saveQuietly();
        (new AnnounceBusinessListing($listing->id, 'new'))->handle();

        $listing->forceFill(['status' => 'approved'])->saveQuietly();
        Setting::set('business_directory_enabled', 'false');
        (new AnnounceBusinessListing($listing->id, 'new'))->handle();

        $this->assertSame(0, UnikosaNotification::count());
    }
}
