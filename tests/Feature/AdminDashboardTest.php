<?php

namespace Tests\Feature;

use App\Filament\Widgets\DashboardStats;
use App\Filament\Widgets\MembersBySetChart;
use App\Filament\Widgets\NewMembersChart;
use App\Filament\Widgets\PendingApprovalsTable;
use App\Filament\Widgets\UpcomingEventsTable;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Set;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected Set $own;
    protected Set $other;
    protected User $super;
    protected User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->own = Set::create(['name' => 'Set of 2005', 'year' => 2005]);
        $this->other = Set::create(['name' => 'Set of 2010', 'year' => 2010]);

        $this->super = User::factory()->create(['status' => 'approved']);
        $this->super->assignRole('super_admin');

        $this->coordinator = User::factory()->create(['status' => 'approved']);
        $this->coordinator->assignRole('set_representative');
        $this->coordinator->coordinatedSets()->attach($this->own->id);

        User::factory()->count(3)->create(['status' => 'approved', 'graduating_set_id' => $this->own->id]);
        User::factory()->count(5)->create(['status' => 'approved', 'graduating_set_id' => $this->other->id]);
        User::factory()->create(['status' => 'pending', 'graduating_set_id' => $this->own->id, 'name' => 'Pending Own']);
        User::factory()->create(['status' => 'pending', 'graduating_set_id' => $this->other->id, 'name' => 'Pending Other']);
    }

    public function test_super_admin_dashboard_renders_with_a_greeting(): void
    {
        $this->actingAs($this->super)->get('/admin')
            ->assertOk()
            ->assertSee('Overview')
            ->assertSee('Welcome back');
    }

    public function test_every_widget_renders_for_a_super_admin(): void
    {
        $this->actingAs($this->super);

        foreach ([DashboardStats::class, NewMembersChart::class, MembersBySetChart::class, PendingApprovalsTable::class, UpcomingEventsTable::class] as $widget) {
            Livewire::test($widget)->assertOk();
        }
    }

    public function test_coordinator_only_sees_their_own_sets_pending_signups(): void
    {
        $this->actingAs($this->coordinator);

        Livewire::test(PendingApprovalsTable::class)
            ->assertSee('Pending Own')
            ->assertDontSee('Pending Other');
    }

    public function test_coordinator_gets_no_finance_widget(): void
    {
        Payment::create(['user_id' => $this->super->id, 'amount' => 5000, 'currency' => 'NGN', 'status' => 'successful', 'payment_reference' => 'r1', 'payment_method' => 'paystack', 'payable_type' => 'x', 'payable_id' => 1]);
        $this->actingAs($this->coordinator);

        Livewire::test(DashboardStats::class)
            ->assertSee('Awaiting approval')
            ->assertDontSee('Payments received');
    }

    public function test_loan_officer_sees_neither_members_finance_nor_events(): void
    {
        $officer = User::factory()->create(['status' => 'approved']);
        $officer->assignRole('loan_officer');
        $this->actingAs($officer);

        $this->assertFalse(PendingApprovalsTable::canView());
        $this->assertFalse(UpcomingEventsTable::canView());
        $this->assertFalse(NewMembersChart::canView());
        Livewire::test(DashboardStats::class)
            ->assertDontSee('Awaiting approval')
            ->assertDontSee('Payments received')
            ->assertDontSee('Upcoming events');
    }

    public function test_finance_totals_only_count_successful_payments(): void
    {
        $base = ['user_id' => $this->super->id, 'currency' => 'NGN', 'payment_method' => 'paystack', 'payable_type' => 'x', 'payable_id' => 1];
        Payment::create($base + ['amount' => 5000, 'status' => 'successful', 'payment_reference' => 'a']);
        Payment::create($base + ['amount' => 9999, 'status' => 'pending', 'payment_reference' => 'b']);
        $this->actingAs($this->super);

        Livewire::test(DashboardStats::class)
            ->assertSee('NGN 5,000')
            ->assertDontSee('14,999')
            ->assertSee('1 payment(s) not yet confirmed');
    }

    public function test_upcoming_events_table_lists_only_approved_future_events(): void
    {
        $base = ['slug' => 's', 'description' => 'd', 'created_by' => $this->super->id];
        Event::create(array_merge($base, ['title' => 'Future Gala', 'slug' => 'gala', 'start_at' => now()->addDays(5), 'status' => 'approved']));
        Event::create(array_merge($base, ['title' => 'Past Dinner', 'slug' => 'past', 'start_at' => now()->subDays(5), 'status' => 'approved']));
        Event::create(array_merge($base, ['title' => 'Unreviewed Fair', 'slug' => 'fair', 'start_at' => now()->addDays(6), 'status' => 'pending']));
        $this->actingAs($this->super);

        Livewire::test(UpcomingEventsTable::class)
            ->assertSee('Future Gala')
            ->assertDontSee('Past Dinner')
            ->assertDontSee('Unreviewed Fair');
    }

    public function test_set_chart_counts_approved_members_within_scope(): void
    {
        $this->actingAs($this->coordinator);
        $widget = new MembersBySetChart();
        $data = (new \ReflectionMethod($widget, 'getData'))->invoke($widget);

        // The coordinator's own set: 3 members plus the coordinator themself is not in it.
        $this->assertSame(['Set of 2005'], $data['labels']);
        $this->assertSame([3], $data['datasets'][0]['data']);
    }
}
