<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\AlumniJob;
use App\Models\BusinessListing;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\ForumGroup;
use App\Models\ForumPost;
use App\Models\GalleryAlbum;
use App\Models\JobApplication;
use App\Models\Set;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class MemberDataExposureTest extends TestCase
{
    use RefreshDatabase;

    /** Values no other member may receive under the default privacy switches. */
    private const PRIVATE = [
        'subject-private@example.com', '+2348000SECRET', '1971-03-14', '1999-08-21',
        'SECRET-2FA', 'SECRET-RECOVERY', 'SECRET-HOUSE',
    ];

    private User $viewer;
    private User $subject;
    private Set $set;
    private Chapter $chapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->set = Set::factory()->create();
        $this->chapter = Chapter::create(['name' => 'Lagos', 'country' => 'Nigeria']);

        $this->subject = User::factory()->create([
            'name' => 'Subject Member', 'email' => 'subject-private@example.com',
            'phone' => '+2348000SECRET', 'date_of_birth' => '1971-03-14',
            'wedding_anniversary' => '1999-08-21', 'house' => 'SECRET-HOUSE',
            'profession' => 'Zymurgist', 'bio' => 'A short bio', 'city' => 'Ibadan', 'country' => 'Nigeria',
            'status' => 'approved', 'graduating_set_id' => $this->set->id, 'chapter_id' => $this->chapter->id,
        ]);
        $this->subject->forceFill([
            'two_factor_secret' => 'SECRET-2FA', 'two_factor_recovery_codes' => 'SECRET-RECOVERY',
        ])->save();
        $this->subject->assignRole('member');

        $this->viewer = User::factory()->create(['status' => 'approved']);
        $this->viewer->assignRole('member');
    }

    private function assertNothingPrivate(string $body, string $where): void
    {
        foreach (self::PRIVATE as $value) {
            $this->assertStringNotContainsString($value, $body, "{$where} leaked {$value}");
        }
    }

    public function test_a_serialised_user_carries_public_fields_only(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'avatar'],
            array_keys(array_filter($this->subject->fresh()->toArray(), fn ($key) => $key !== 'account_claimed', ARRAY_FILTER_USE_KEY)),
        );
    }

    public function test_member_pages_do_not_leak_other_members_details(): void
    {
        $this->set->update(['rep_id' => $this->subject->id]);
        $this->chapter->update(['head_id' => $this->subject->id]);

        $group = ForumGroup::create(['name' => 'General', 'type' => 'interest', 'created_by' => $this->subject->id]);
        $post = ForumPost::create(['forum_group_id' => $group->id, 'user_id' => $this->subject->id, 'title' => 'Hello', 'body' => 'Body', 'status' => 'approved']);
        $post->replies()->create(['user_id' => $this->subject->id, 'body' => 'Reply']);
        $job = AlumniJob::create(['user_id' => $this->subject->id, 'title' => 'Job', 'description' => 'D', 'type' => 'remote', 'status' => 'approved']);
        $business = BusinessListing::create(['user_id' => $this->subject->id, 'name' => 'Biz', 'slug' => 'biz', 'description' => 'D', 'category' => 'C', 'status' => 'approved']);
        $event = Event::create(['title' => 'Meet', 'slug' => 'meet', 'description' => 'D', 'start_at' => now()->addWeek(), 'created_by' => $this->subject->id, 'status' => 'approved']);
        $album = GalleryAlbum::create(['title' => 'Album', 'user_id' => $this->subject->id]);
        $album->media()->create(['path' => '/storage/a.jpg', 'type' => 'image', 'user_id' => $this->subject->id]);

        $this->actingAs($this->viewer);

        foreach ([
            '/directory', "/members/{$this->subject->id}", "/members/{$this->viewer->id}",
            '/forum', "/forum/{$post->id}", "/forum/group/{$group->slug}",
            '/jobs', "/jobs/{$job->id}", '/business', "/business/{$business->id}",
            '/events', "/events/{$event->id}", '/sets', "/sets/{$this->set->id}",
            '/chapters', "/chapters/{$this->chapter->id}", "/gallery/{$album->getRouteKey()}",
        ] as $url) {
            $response = $this->get($url)->assertOk();
            $this->assertNothingPrivate($response->getContent(), $url);
        }

        // The pages still carry what they display.
        $this->get('/directory')->assertInertia(fn ($page) => $page->where(
            'members.data',
            fn ($members) => collect($members)->contains(fn ($m) => $m['name'] === 'Subject Member'
                && $m['profession'] === 'Zymurgist'
                && $m['city'] === 'Ibadan'
                && $m['graduating_set']['name'] === $this->set->name
                && $m['chapter']['name'] === 'Lagos'),
        ));
        $this->get("/jobs/{$job->id}")->assertInertia(fn ($page) => $page->where('job.author.name', 'Subject Member'));
    }

    public function test_privacy_switches_govern_lists_and_the_profile_page(): void
    {
        $this->subject->profilePrivacy()->create(['show_profession' => false, 'show_location' => false, 'show_skills' => false]);
        $this->actingAs($this->viewer);

        foreach (['/directory', "/sets/{$this->set->id}", "/chapters/{$this->chapter->id}", "/members/{$this->subject->id}"] as $url) {
            $content = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('Zymurgist', $content, $url);
            $this->assertStringNotContainsString('Ibadan', $content, $url);
        }
    }

    public function test_a_member_who_opts_in_shares_contact_details(): void
    {
        $this->subject->profilePrivacy()->create(['show_email' => true, 'show_phone' => true]);

        $this->actingAs($this->viewer)->get("/members/{$this->subject->id}")->assertInertia(fn ($page) => $page
            ->where('member.email', 'subject-private@example.com')
            ->where('member.phone', '+2348000SECRET')
            ->where('member.date_of_birth', null));
    }

    public function test_viewing_a_profile_writes_no_privacy_row(): void
    {
        $this->actingAs($this->viewer)->get("/members/{$this->subject->id}")->assertOk();

        $this->assertSame(0, $this->subject->profilePrivacy()->count());
    }

    public function test_api_directory_honours_privacy(): void
    {
        Sanctum::actingAs($this->viewer);

        foreach (['/api/v1/directory', "/api/v1/directory/{$this->subject->id}"] as $url) {
            $this->assertNothingPrivate($this->getJson($url)->assertOk()->getContent(), $url);
        }
    }

    public function test_api_data_routes_refuse_unapproved_accounts(): void
    {
        foreach (['pending', 'rejected'] as $status) {
            $user = User::factory()->create(['status' => $status]);
            $user->assignRole('member');
            Sanctum::actingAs($user);

            foreach (['directory', "directory/{$this->subject->id}", 'events', 'jobs', 'notifications'] as $path) {
                $this->getJson("/api/v1/{$path}")->assertForbidden();
            }

            // Their own record stays available, so a client can show "pending".
            $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('status', $status);
            $this->getJson('/api/v1/profile')->assertOk()->assertJsonPath('email', $user->email);
        }
    }

    public function test_pending_accounts_cannot_use_member_search(): void
    {
        $user = User::factory()->create(['status' => 'pending']);

        $this->actingAs($user)->get('/search?q=subject')->assertRedirect(route('account.pending'));
    }

    public function test_api_event_detail_omits_the_rsvp_rows(): void
    {
        $event = Event::create(['title' => 'Meet', 'slug' => 'meet', 'description' => 'D', 'start_at' => now()->addWeek(), 'created_by' => $this->subject->id, 'status' => 'approved']);
        $event->rsvps()->attach($this->subject->id, ['status' => 'going', 'payment_reference' => 'SECRET-REF']);
        Sanctum::actingAs($this->viewer);

        $response = $this->getJson("/api/v1/events/{$event->id}")->assertOk()->assertJsonPath('rsvps_going_count', 1);

        $this->assertStringNotContainsString('SECRET-REF', $response->getContent());
        $response->assertJsonMissingPath('rsvps');
    }

    public function test_own_profile_is_still_complete(): void
    {
        $this->actingAs($this->subject)->get('/profile')->assertInertia(fn ($page) => $page
            ->where('user.email', 'subject-private@example.com')
            ->where('user.phone', '+2348000SECRET'));

        Sanctum::actingAs($this->subject);
        $response = $this->getJson('/api/v1/profile')->assertOk()->assertJsonPath('phone', '+2348000SECRET');
        $this->assertStringNotContainsString('SECRET-2FA', $response->getContent());
        $this->putJson('/api/v1/profile', ['city' => 'Abeokuta'])->assertOk()->assertJsonPath('user.city', 'Abeokuta');
    }

    public function test_job_poster_sees_the_applicants_email_but_not_the_referrers(): void
    {
        $job = AlumniJob::create(['user_id' => $this->viewer->id, 'title' => 'Job', 'description' => 'D', 'type' => 'remote', 'status' => 'approved']);
        $applicant = User::factory()->create(['status' => 'approved', 'email' => 'applicant@example.com']);
        JobApplication::create(['job_id' => $job->id, 'user_id' => $applicant->id, 'referral_id' => $this->subject->id]);

        $response = $this->actingAs($this->viewer)->get("/jobs/{$job->id}/applications")->assertOk()
            ->assertInertia(fn ($page) => $page->where('job.applications.0.applicant.email', 'applicant@example.com'));

        $this->assertNothingPrivate($response->getContent(), 'applications');
    }

    public function test_admin_edit_form_loads_every_field_and_saving_keeps_them(): void
    {
        $admin = User::factory()->create(['status' => 'approved']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        $form = Livewire::test(EditUser::class, ['record' => $this->subject->getRouteKey()])
            ->assertFormSet([
                'name' => 'Subject Member', 'email' => 'subject-private@example.com', 'phone' => '+2348000SECRET',
                'profession' => 'Zymurgist', 'bio' => 'A short bio', 'house' => 'SECRET-HOUSE',
                'city' => 'Ibadan', 'country' => 'Nigeria', 'status' => 'approved',
                'graduating_set_id' => $this->set->id, 'chapter_id' => $this->chapter->id,
            ]);

        // Two-factor secrets must not travel to the browser in the form state.
        $this->assertStringNotContainsString('SECRET-2FA', json_encode($form->get('data')));

        $before = $this->subject->fresh()->getAttributes();
        $form->call('save')->assertHasNoFormErrors();
        $after = $this->subject->fresh()->getAttributes();

        foreach (['name', 'email', 'phone', 'profession', 'bio', 'house', 'city', 'country', 'status', 'graduating_set_id', 'chapter_id', 'imported', 'account_claimed', 'two_factor_secret'] as $field) {
            $this->assertEquals($before[$field], $after[$field], $field);
        }
        $this->assertSame('1971-03-14', $this->subject->fresh()->date_of_birth->format('Y-m-d'));
    }
}
