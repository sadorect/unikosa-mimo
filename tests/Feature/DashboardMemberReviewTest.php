<?php

namespace Tests\Feature;

use App\Filament\Widgets\PendingApprovalsTable;
use App\Models\Set;
use App\Models\User;
use App\Notifications\MemberApprovedNotification;
use App\Notifications\MemberRejectedNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardMemberReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $coordinator;
    private User $superAdmin;
    private User $mine;
    private User $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Notification::fake();

        $own = Set::create(['name' => 'Set of 2005', 'year' => 2005]);
        $other = Set::create(['name' => 'Set of 2010', 'year' => 2010]);

        $this->superAdmin = User::factory()->create(['status' => 'approved']);
        $this->superAdmin->assignRole('super_admin');
        $this->coordinator = User::factory()->create(['status' => 'approved']);
        $this->coordinator->assignRole('set_representative');
        $this->coordinator->coordinatedSets()->attach($own->id);

        $this->mine = User::factory()->create(['status' => 'pending', 'graduating_set_id' => $own->id]);
        $this->theirs = User::factory()->create(['status' => 'pending', 'graduating_set_id' => $other->id]);
    }

    public function test_dashboard_lists_only_the_signups_the_viewer_may_review(): void
    {
        $this->actingAs($this->coordinator)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->has('review.members', 1)
            ->where('review.members.0.id', $this->mine->id)
            ->where('review.total', 1)
            ->where('stats.pending_members', 1));

        $this->actingAs($this->superAdmin)->get('/dashboard')->assertInertia(fn ($page) => $page->has('review.members', 2));
    }

    public function test_ordinary_members_get_no_list_and_cannot_decide(): void
    {
        $member = User::factory()->create(['status' => 'approved']);

        $this->actingAs($member)->get('/dashboard')->assertInertia(fn ($page) => $page->where('review', null));
        $this->actingAs($member)->post(route('members.review.approve', $this->mine))->assertForbidden();
        $this->actingAs($member)->post(route('members.review.reject', $this->mine))->assertForbidden();
        $this->assertSame('pending', $this->mine->fresh()->status);
    }

    public function test_coordinator_approves_once_and_the_member_is_told_once(): void
    {
        $this->actingAs($this->coordinator)->from('/dashboard')->post(route('members.review.approve', $this->mine))
            ->assertRedirect('/dashboard')->assertSessionHas('success');

        $this->assertSame('approved', $this->mine->fresh()->status);
        $this->assertSame($this->coordinator->id, $this->mine->fresh()->reviewed_by_id);
        $this->assertTrue($this->mine->fresh()->hasRole('member'));

        $this->actingAs($this->superAdmin)->post(route('members.review.reject', $this->mine))->assertSessionHas('error');
        $this->assertSame('approved', $this->mine->fresh()->status);
        Notification::assertSentToTimes($this->mine, MemberApprovedNotification::class, 1);
        Notification::assertNotSentTo($this->mine, MemberRejectedNotification::class);
    }

    public function test_reject_and_the_coordinators_limits(): void
    {
        $this->actingAs($this->coordinator)->post(route('members.review.reject', $this->theirs))->assertForbidden();
        $this->assertSame('pending', $this->theirs->fresh()->status);

        $this->actingAs($this->coordinator)->post(route('members.review.reject', $this->mine))->assertSessionHas('success');
        $this->assertSame('rejected', $this->mine->fresh()->status);
        Notification::assertSentTo($this->mine, MemberRejectedNotification::class);
    }

    public function test_admin_overview_table_approves_in_one_click_and_confirms_a_rejection(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(PendingApprovalsTable::class)
            ->mountTableAction('reject', $this->theirs)
            ->assertSee('They will be emailed');
        $this->assertSame('pending', $this->theirs->fresh()->status);

        Livewire::test(PendingApprovalsTable::class)
            ->callTableAction('approve', $this->mine)
            ->callTableAction('reject', $this->theirs);

        $this->assertSame('approved', $this->mine->fresh()->status);
        $this->assertSame('rejected', $this->theirs->fresh()->status);
    }
}
