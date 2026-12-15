<?php

namespace Tests\Feature;

use App\Models\Set;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SelfSignupClaimedTest extends TestCase
{
    use RefreshDatabase;

    protected Set $set;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->set = Set::create(['name' => 'Set of 2005', 'year' => 2005]);
    }

    public function test_web_signup_counts_as_joined(): void
    {
        $user = (new \App\Actions\Fortify\CreateNewUser())->create([
            'name' => 'Ada Eze',
            'email' => 'ada@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'graduating_set_id' => $this->set->id,
        ]);

        $this->assertTrue($user->fresh()->account_claimed);
        $this->assertNull($user->fresh()->claimed_at);
    }

    public function test_api_signup_counts_as_joined(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => 'Bayo Ade',
            'email' => 'bayo@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'graduating_set_id' => $this->set->id,
        ])->assertSuccessful();

        $this->assertTrue(User::where('email', 'bayo@example.com')->first()->account_claimed);
    }

    public function test_imported_records_still_start_unclaimed(): void
    {
        $user = User::factory()->create(['imported' => true, 'account_claimed' => false, 'password' => null]);

        $this->assertFalse($user->fresh()->account_claimed);
    }

    public function test_set_page_shows_self_signups_as_joined(): void
    {
        $viewer = User::factory()->create(['status' => 'approved', 'graduating_set_id' => $this->set->id]);
        $viewer->assignRole('member');
        User::factory()->create(['name' => 'Self Signup', 'status' => 'approved', 'graduating_set_id' => $this->set->id]);
        User::factory()->create(['name' => 'Waiting Import', 'status' => 'approved', 'graduating_set_id' => $this->set->id,
            'imported' => true, 'account_claimed' => false, 'password' => null]);

        $members = collect($this->actingAs($viewer)->get(route('sets.show', $this->set))
            ->assertOk()->viewData('page')['props']['members']['data'])->keyBy('name');

        $this->assertTrue($members['Self Signup']['account_claimed']);
        $this->assertFalse($members['Waiting Import']['account_claimed']);
    }

    public function test_backfill_marks_only_self_signups(): void
    {
        $self = User::factory()->create();
        $imported = User::factory()->create(['imported' => true, 'account_claimed' => false, 'password' => null]);
        DB::table('users')->where('id', $self->id)->update(['account_claimed' => false]);

        $migration = require database_path('migrations/2026_12_15_120000_mark_self_signups_as_claimed.php');
        $migration->up();

        $this->assertTrue($self->fresh()->account_claimed);
        $this->assertNull($self->fresh()->claimed_at);
        $this->assertFalse($imported->fresh()->account_claimed);
    }
}
