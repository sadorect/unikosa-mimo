<?php

namespace Tests\Feature;

use App\Jobs\SendCoordinatorDigest;
use App\Models\MemberBadge;
use App\Models\Set;
use App\Models\User;
use App\Notifications\BadgeEarnedNotification;
use App\Notifications\PendingApprovalsDigestNotification;
use App\Services\BadgeAwards;
use App\Services\MemberReview;
use App\Support\Badges;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RecruiterBadgesTest extends TestCase
{
    use RefreshDatabase;

    private Set $set;

    private User $inviter;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Notification::fake();
        Mail::fake();

        $this->set = Set::create(['name' => 'Set of 2023', 'year' => 2023]);
        $this->inviter = User::factory()->create(['name' => 'Ada Inviter', 'status' => 'approved', 'graduating_set_id' => $this->set->id]);
        $this->inviter->assignRole('member');
        $this->admin = User::factory()->create(['status' => 'approved']);
        $this->admin->assignRole('super_admin');
    }

    private function invitees(int $n, string $status = 'pending'): \Illuminate\Support\Collection
    {
        return collect(range(1, $n))->map(fn () => User::factory()->create([
            'status' => $status, 'graduating_set_id' => $this->set->id, 'invited_by_id' => $this->inviter->id,
        ]));
    }

    private function badgeKeys(User $user): array
    {
        return MemberBadge::where('user_id', $user->id)->orderBy('id')->pluck('badge')->all();
    }

    public function test_pending_invitees_earn_nothing(): void
    {
        $this->invitees(6);

        $this->assertSame([], $this->badgeKeys($this->inviter));
        $this->assertSame([], app(BadgeAwards::class)->syncAll());
    }

    public function test_approving_an_invitee_awards_the_connector_badge_and_notifies_once(): void
    {
        $member = $this->invitees(1)->first();

        app(MemberReview::class)->approve($member, $this->admin);

        $this->assertSame(['recruiter_connector'], $this->badgeKeys($this->inviter));
        Notification::assertSentToTimes($this->inviter, BadgeEarnedNotification::class, 1);

        // A second sync changes nothing and says nothing.
        app(BadgeAwards::class)->syncRecruiter($this->inviter->fresh());
        Notification::assertSentToTimes($this->inviter, BadgeEarnedNotification::class, 1);
    }

    public function test_rejected_invitees_do_not_count(): void
    {
        $member = $this->invitees(1)->first();
        app(MemberReview::class)->reject($member, $this->admin);

        $this->assertSame([], $this->badgeKeys($this->inviter));
    }

    public function test_backfill_awards_every_tier_reached_with_one_message_for_the_highest(): void
    {
        // Created approved without going through review (like the live data).
        User::withoutEvents(fn () => $this->invitees(10, 'approved'));

        $awarded = app(BadgeAwards::class)->syncAll();

        $this->assertSame(['recruiter_connector', 'recruiter_recruiter', 'recruiter_champion'], $awarded[$this->inviter->id]);
        Notification::assertSentToTimes($this->inviter, BadgeEarnedNotification::class, 1);
        Notification::assertSentTo($this->inviter, BadgeEarnedNotification::class, fn ($n) => $n->badge === 'recruiter_champion' && $n->approvedInvitees === 10);
    }

    public function test_silent_sync_awards_without_notifying(): void
    {
        User::withoutEvents(fn () => $this->invitees(5, 'approved'));

        $this->artisan('badges:sync --silent')->assertSuccessful();

        $this->assertSame(['recruiter_connector', 'recruiter_recruiter'], $this->badgeKeys($this->inviter));
        Notification::assertNothingSentTo($this->inviter);
    }

    public function test_a_pending_inviter_earns_nothing_yet(): void
    {
        $this->inviter->update(['status' => 'pending']);
        User::withoutEvents(fn () => $this->invitees(3, 'approved'));

        $this->assertSame([], app(BadgeAwards::class)->syncRecruiter($this->inviter->fresh()));
    }

    public function test_badges_are_kept_when_an_invitee_leaves(): void
    {
        $member = $this->invitees(1)->first();
        app(MemberReview::class)->approve($member, $this->admin);
        $member->delete();

        app(BadgeAwards::class)->syncRecruiter($this->inviter->fresh());
        $this->assertSame(['recruiter_connector'], $this->badgeKeys($this->inviter));
    }

    public function test_display_shows_only_the_highest_tier(): void
    {
        $shown = Badges::display(['recruiter_connector', 'recruiter_champion', 'recruiter_recruiter', 'no_such_badge']);

        $this->assertCount(1, $shown);
        $this->assertSame('recruiter_champion', $shown[0]['key']);
    }

    public function test_profile_and_directory_show_the_badge(): void
    {
        User::withoutEvents(fn () => $this->invitees(5, 'approved'));
        app(BadgeAwards::class)->syncRecruiter($this->inviter->fresh(), notify: false);

        $viewer = User::factory()->create(['status' => 'approved']);
        $viewer->assignRole('member');

        $this->actingAs($viewer)->get('/members/'.$this->inviter->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('member.badges.0.key', 'recruiter_recruiter'));

        // A surname no generated name contains, so the inviter is the only match.
        $this->inviter->update(['name' => 'Ada Xylophonist']);
        $this->actingAs($viewer)->get('/directory?search=Xylophonist')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('members.data.0.badges.0.name', 'Recruiter'));
    }

    public function test_dashboard_shows_progress_and_the_people_brought_in(): void
    {
        User::withoutEvents(fn () => $this->invitees(3, 'approved'));
        $this->invitees(1); // still pending
        app(BadgeAwards::class)->syncRecruiter($this->inviter->fresh(), notify: false);

        $this->actingAs($this->inviter)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('invite.recognition.approved', 3)
                ->where('invite.recognition.next.name', 'Recruiter')
                ->where('invite.recognition.next.needed', 2)
                ->where('invite.recognition.badges.0.key', 'recruiter_connector')
                ->has('invite.recognition.people', 4));
    }

    public function test_leaderboard_lists_only_members_who_opted_in(): void
    {
        User::withoutEvents(fn () => $this->invitees(3, 'approved'));

        $viewer = User::factory()->create(['status' => 'approved']);
        $viewer->assignRole('member');

        $this->actingAs($viewer)->get('/recruiters')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Recruiters/Index')->has('rows', 0)->where('me.on_board', false));

        $this->actingAs($this->inviter)->put('/profile/privacy', ['show_on_leaderboard' => true])->assertRedirect();

        $this->actingAs($viewer)->get('/recruiters')
            ->assertInertia(fn ($page) => $page
                ->has('rows', 1)
                ->where('rows.0.name', 'Ada Inviter')
                ->where('rows.0.brought_in', 3)
                ->where('rows.0.rank', 1));

        $other = Set::create(['name' => 'Set of 1999', 'year' => 1999]);
        $this->actingAs($viewer)->get('/recruiters?set_id='.$other->id)
            ->assertInertia(fn ($page) => $page->has('rows', 0));
    }

    public function test_pending_members_cannot_see_the_leaderboard(): void
    {
        $pending = User::factory()->create(['status' => 'pending']);

        $this->actingAs($pending)->get('/recruiters')->assertRedirect();
    }

    public function test_coordinator_digest_names_this_weeks_recruiters(): void
    {
        $coordinator = User::factory()->create(['status' => 'approved']);
        $coordinator->coordinatedSets()->attach($this->set->id);
        User::factory()->create(['status' => 'pending', 'graduating_set_id' => $this->set->id]);

        User::withoutEvents(fn () => $this->invitees(5, 'approved'));
        app(BadgeAwards::class)->syncRecruiter($this->inviter->fresh(), notify: false);

        (new SendCoordinatorDigest)->handle();

        Notification::assertSentTo($coordinator, PendingApprovalsDigestNotification::class, function ($n) use ($coordinator) {
            $text = collect($n->toMail($coordinator)->introLines)->merge($n->toMail($coordinator)->outroLines)->implode("\n");

            return $n->badges->count() === 1
                && str_contains($text, 'Ada Inviter: 📣 Recruiter')
                && ! str_contains($text, 'Connector');
        });
    }

    public function test_badge_email_respects_invite_email_switch(): void
    {
        $n = new BadgeEarnedNotification('recruiter_connector', 1);
        $this->assertSame(['database', 'mail'], $n->via($this->inviter));

        $this->inviter->profilePrivacy()->updateOrCreate([], ['email_invite_asks' => false]);
        $this->assertSame(['database'], $n->via($this->inviter->fresh()));

        $mail = (new BadgeEarnedNotification('recruiter_champion', 10))->toMail($this->inviter);
        $this->assertStringContainsString('Champion', $mail->subject);
        $this->assertStringContainsString('15 more to reach Ambassador', implode(' ', $mail->introLines));
    }
}
