<?php

namespace Tests\Feature;

use App\Jobs\SendEventDigest;
use App\Models\AlumniJob;
use App\Models\BlogPost;
use App\Models\BusinessListing;
use App\Models\Chapter;
use App\Models\Event;
use App\Models\ForumGroup;
use App\Models\ForumPost;
use App\Models\Set;
use App\Models\User;
use App\Notifications\EventDigestNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContentAccessTest extends TestCase
{
    use RefreshDatabase;

    private Set $set;
    private Chapter $chapter;
    private User $insider;
    private User $outsider;
    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->set = Set::factory()->create();
        $this->chapter = Chapter::create(['name' => 'Lagos', 'country' => 'Nigeria']);
        $this->insider = $this->member(['graduating_set_id' => $this->set->id, 'chapter_id' => $this->chapter->id]);
        $this->outsider = $this->member(['graduating_set_id' => Set::factory()->create()->id]);
        $this->author = $this->member(['graduating_set_id' => $this->set->id]);
    }

    private function member(array $attributes = [], string $role = 'member'): User
    {
        $user = User::factory()->create($attributes + ['status' => 'approved']);
        $user->assignRole($role);

        return $user;
    }

    private function group(string $type, array $attributes = []): ForumGroup
    {
        return ForumGroup::create($attributes + ['name' => "{$type} ".uniqid(), 'type' => $type, 'created_by' => $this->author->id]);
    }

    private function makePost(ForumGroup $group, string $title, string $status = 'approved'): ForumPost
    {
        return ForumPost::create(['forum_group_id' => $group->id, 'user_id' => $this->author->id, 'title' => $title, 'body' => 'Body', 'status' => $status]);
    }

    public function test_set_and_chapter_posts_are_closed_to_outsiders_everywhere(): void
    {
        $setGroup = $this->group('set', ['set_id' => $this->set->id]);
        $chapterGroup = $this->group('chapter', ['chapter_id' => $this->chapter->id]);
        $posts = [$this->makePost($setGroup, 'SET-ONLY-TITLE'), $this->makePost($chapterGroup, 'CHAPTER-ONLY-TITLE')];

        $this->actingAs($this->outsider);

        foreach ($posts as $post) {
            $this->get("/forum/{$post->id}")->assertNotFound();
            $this->post("/forum/{$post->id}/reply", ['body' => 'Hi'])->assertNotFound();
        }
        foreach ([$setGroup, $chapterGroup] as $group) {
            $this->get("/forum/group/{$group->slug}")->assertNotFound();
            $this->post('/forum', ['forum_group_id' => $group->id, 'title' => 'T', 'body' => 'B'])
                ->assertSessionHasErrors('forum_group_id');
        }
        foreach (['/forum', '/forum/create', '/dashboard'] as $url) {
            $content = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('ONLY-TITLE', $content, $url);
            $this->assertStringNotContainsString($setGroup->name, $content, $url);
        }
        $this->assertSame(0, $posts[0]->replies()->count());
    }

    public function test_members_of_the_set_and_chapter_still_get_in(): void
    {
        $setGroup = $this->group('set', ['set_id' => $this->set->id]);
        $post = $this->makePost($setGroup, 'SET-ONLY-TITLE');
        $chapterPost = $this->makePost($this->group('chapter', ['chapter_id' => $this->chapter->id]), 'CHAPTER-ONLY-TITLE');

        $this->actingAs($this->insider);

        $this->get("/forum/{$post->id}")->assertOk();
        $this->get("/forum/{$chapterPost->id}")->assertOk();
        $this->get("/forum/group/{$setGroup->slug}")->assertOk();
        $this->assertStringContainsString('SET-ONLY-TITLE', $this->get('/forum')->getContent());
        $this->assertStringContainsString('SET-ONLY-TITLE', $this->get('/dashboard')->getContent());
        $this->post("/forum/{$post->id}/reply", ['body' => 'Hi'])->assertRedirect();
        $this->post('/forum', ['forum_group_id' => $setGroup->id, 'title' => 'T', 'body' => 'B'])->assertSessionHasNoErrors();
    }

    public function test_coordinators_heads_and_moderators_get_in(): void
    {
        $setPost = $this->makePost($this->group('set', ['set_id' => $this->set->id]), 'A');
        $chapterPost = $this->makePost($this->group('chapter', ['chapter_id' => $this->chapter->id]), 'B');

        $coordinator = $this->member();
        $coordinator->coordinatedSets()->attach($this->set->id);
        $this->actingAs($coordinator)->get("/forum/{$setPost->id}")->assertOk();
        $this->actingAs($coordinator)->get("/forum/{$chapterPost->id}")->assertNotFound();

        $head = $this->member();
        $this->chapter->update(['head_id' => $head->id]);
        $this->actingAs($head)->get("/forum/{$chapterPost->id}")->assertOk();

        $moderator = $this->member(role: 'content_moderator');
        $this->actingAs($moderator)->get("/forum/{$setPost->id}")->assertOk();
    }

    public function test_interest_groups_are_open_and_orphaned_groups_are_closed(): void
    {
        $open = $this->makePost($this->group('interest'), 'Open');
        $orphan = $this->makePost($this->group('set', ['set_id' => null]), 'Orphan');
        $nobody = $this->member();

        $this->actingAs($nobody)->get("/forum/{$open->id}")->assertOk();
        $this->actingAs($nobody)->get("/forum/{$orphan->id}")->assertNotFound();
    }

    public function test_unapproved_posts_are_seen_only_by_author_and_moderators(): void
    {
        $post = $this->makePost($this->group('interest'), 'PENDING-TITLE', 'pending');

        $this->actingAs($this->outsider)->get("/forum/{$post->id}")->assertNotFound();
        $this->assertStringNotContainsString('PENDING-TITLE', $this->actingAs($this->outsider)->get('/dashboard')->getContent());
        $this->actingAs($this->author)->get("/forum/{$post->id}")->assertOk();
        $this->actingAs($this->member(role: 'content_moderator'))->get("/forum/{$post->id}")->assertOk();
    }

    public function test_unpublished_blog_posts_are_not_public(): void
    {
        foreach (['draft', 'pending'] as $status) {
            $post = BlogPost::create(['user_id' => $this->author->id, 'title' => $status, 'slug' => "blog-{$status}", 'body' => 'B', 'status' => $status]);

            auth()->logout();
            $this->get("/blog/{$post->slug}")->assertNotFound();
            $this->actingAs($this->outsider)->get("/blog/{$post->slug}")->assertNotFound();
            $this->actingAs($this->author)->get("/blog/{$post->slug}")->assertOk();
            $this->actingAs($this->member(role: 'content_moderator'))->get("/blog/{$post->slug}")->assertOk();
        }
    }

    public function test_unapproved_jobs_and_businesses_are_hidden(): void
    {
        $job = AlumniJob::create(['user_id' => $this->author->id, 'title' => 'J', 'description' => 'D', 'type' => 'remote', 'status' => 'pending']);
        $business = BusinessListing::create(['user_id' => $this->author->id, 'name' => 'B', 'slug' => 'b', 'description' => 'D', 'category' => 'C', 'status' => 'pending']);

        $this->actingAs($this->outsider);
        $this->get("/jobs/{$job->id}")->assertNotFound();
        $this->post("/jobs/{$job->id}/apply")->assertNotFound();
        $this->get("/business/{$business->id}")->assertNotFound();
        Sanctum::actingAs($this->outsider);
        $this->getJson("/api/v1/jobs/{$job->id}")->assertNotFound();

        $this->actingAs($this->author, 'web')->get("/jobs/{$job->id}")->assertOk();
        $this->actingAs($this->author, 'web')->get("/business/{$business->id}")->assertOk();
    }

    private function event(string $status): Event
    {
        return Event::create(['title' => "{$status}-event", 'slug' => "{$status}-event", 'description' => 'D', 'start_at' => now()->addDays(3), 'chapter_id' => $this->chapter->id, 'created_by' => $this->author->id, 'status' => $status]);
    }

    public function test_unapproved_events_are_hidden_from_api_and_dashboard(): void
    {
        $pending = $this->event('pending');
        $approved = $this->event('approved');
        Sanctum::actingAs($this->outsider);

        $this->getJson('/api/v1/events')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $approved->id);
        $this->getJson("/api/v1/events/{$pending->id}")->assertNotFound();
        $this->postJson("/api/v1/events/{$pending->id}/rsvp", ['status' => 'going'])->assertNotFound();

        $this->assertStringNotContainsString('pending-event', $this->actingAs($this->outsider, 'web')->get('/dashboard')->getContent());
    }

    public function test_the_event_digest_only_mails_approved_events(): void
    {
        Notification::fake();
        $this->event('pending');
        $approved = $this->event('approved');

        (new SendEventDigest)->handle();

        Notification::assertSentTo($this->insider, EventDigestNotification::class, function ($notification) use ($approved) {
            $events = (new \ReflectionClass($notification))->getProperties();
            $sent = collect($events)->map(fn ($property) => $property->getValue($notification))
                ->first(fn ($value) => $value instanceof \Illuminate\Support\Collection);

            return $sent->pluck('id')->all() === [$approved->id];
        });
    }

    private function imported(string $name, string $email): User
    {
        return User::factory()->create(['name' => $name, 'email' => $email, 'imported' => true, 'account_claimed' => false, 'status' => 'approved']);
    }

    private function search(string $term)
    {
        return $this->postJson('/api/v1/claim-profile/search', ['query' => $term, 'set_id' => null])->assertOk();
    }

    public function test_claim_search_never_returns_or_confirms_a_partial_email(): void
    {
        $this->imported('Ada Obi', 'hidden.address@example.com');
        $this->imported('Bo Eze', 'a@example.org');

        $this->search('ada')->assertJsonPath('results.0.email', 'h•••@example.com');
        $this->search('hidden.address@example.com')->assertJsonCount(1, 'results');
        $this->search('bo eze')->assertJsonPath('results.0.email', '•••@example.org');

        foreach (['hidden', 'hidden.address@', '@example', 'example.com', '%%', '__', '!!'] as $probe) {
            $this->search($probe)->assertJsonCount(0, 'results');
        }
    }

    public function test_claim_search_still_matches_part_of_a_name_with_a_set_filter(): void
    {
        $user = $this->imported('Ada_Obi 100%', 'x@example.com');
        $user->update(['graduating_set_id' => $this->set->id]);

        $this->postJson('/api/v1/claim-profile/search', ['query' => 'a_obi 100%', 'set_id' => $this->set->id])
            ->assertOk()->assertJsonCount(1, 'results')->assertJsonPath('results.0.graduating_set.id', $this->set->id);
    }

    public function test_five_wrong_guesses_kill_the_code(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Mail::fake();
        $user = $this->imported('Ada Obi', 'ada@example.com');
        $user->forceFill(['remember_token' => 'claim_123456_'.now()->timestamp])->save();
        $try = fn (string $otp) => $this->postJson('/claim-profile/verify', ['user_id' => $user->id, 'otp' => $otp, 'graduating_set_id' => $this->set->id, 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1']);

        foreach (range(1, 5) as $i) {
            $try('000000')->assertStatus(422);
        }

        $try('123456')->assertStatus(422);
        $this->assertNull($user->fresh()->remember_token);
        $this->assertFalse((bool) $user->fresh()->account_claimed);
    }

    public function test_codes_per_profile_are_limited(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Mail::fake();
        $user = $this->imported('Ada Obi', 'ada@example.com');

        foreach (range(1, 5) as $i) {
            $this->postJson('/api/v1/claim-profile/send-otp', ['user_id' => $user->id])->assertOk();
        }

        $this->postJson('/api/v1/claim-profile/send-otp', ['user_id' => $user->id])->assertStatus(429);
    }
}
