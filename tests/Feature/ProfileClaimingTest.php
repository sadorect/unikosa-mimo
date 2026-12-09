<?php

namespace Tests\Feature;

use App\Mail\ClaimProfileOtp;
use App\Models\Set;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ProfileClaimingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function importedUser(): User
    {
        return User::factory()->create([
            'graduating_set_id' => Set::firstOrCreate(['year' => 1992], ['name' => 'Set of 1992'])->id,
            'email' => 'imported@example.com',
            'name' => 'Imported Member',
            'imported' => true,
            'account_claimed' => false,
            'password' => null,
            'status' => 'approved',
        ]);
    }

    public function test_search_finds_imported_unclaimed_profiles(): void
    {
        $this->importedUser();

        $this->postJson('/api/v1/claim-profile/search', ['query' => 'imported@example.com'])
            ->assertOk()
            ->assertJsonPath('results.0.email', 'i•••@example.com');
    }

    public function test_send_otp_emails_the_member(): void
    {
        Mail::fake();
        $user = $this->importedUser();

        $this->postJson('/api/v1/claim-profile/send-otp', ['user_id' => $user->id])
            ->assertOk();

        Mail::assertSent(ClaimProfileOtp::class);
        $this->assertStringStartsWith('claim_', $user->fresh()->remember_token);
    }

    public function test_member_claims_profile_with_valid_otp(): void
    {
        $user = $this->importedUser();
        $user->forceFill(['remember_token' => 'claim_ABC123_' . now()->timestamp])->save();

        $this->post('/claim-profile/verify', [
            'user_id' => $user->id,
            'otp' => 'ABC123',
            'graduating_set_id' => $user->graduating_set_id,
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue($user->account_claimed);
        $this->assertNotNull($user->claimed_at);
        $this->assertNull($user->remember_token);
    }

    public function test_invalid_otp_is_rejected(): void
    {
        $user = $this->importedUser();
        $user->forceFill(['remember_token' => 'claim_ABC123_' . now()->timestamp])->save();

        $this->postJson('/claim-profile/verify', [
            'user_id' => $user->id,
            'otp' => 'WRONG1',
            'graduating_set_id' => $user->graduating_set_id,
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertStatus(422);

        $this->assertFalse($user->fresh()->account_claimed);
    }

    private function claim(User $user, array $over = [])
    {
        $user->forceFill(['remember_token' => 'claim_ABC123_' . now()->timestamp])->save();

        return $this->postJson('/claim-profile/verify', array_merge([
            'user_id' => $user->id,
            'otp' => 'ABC123',
            'graduating_set_id' => $user->graduating_set_id,
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ], $over));
    }

    public function test_keeping_the_imported_set_records_no_change(): void
    {
        $user = $this->importedUser();
        $user->forceFill(['import_meta' => ['source' => 'alumni-registration-form']])->save();

        $this->claim($user)->assertOk();

        $user->refresh();
        $this->assertTrue($user->account_claimed);
        $this->assertSame(Set::where('year', 1992)->value('id'), $user->graduating_set_id);
        $this->assertArrayNotHasKey('set_id_at_import', $user->import_meta);
    }

    public function test_member_may_choose_a_different_set_and_it_takes_effect_at_once(): void
    {
        $user = $this->importedUser();
        $imported = $user->graduating_set_id;
        $original = Set::create(['name' => 'The Pioneers', 'year' => 1991]);

        $this->claim($user, ['graduating_set_id' => $original->id])->assertOk();

        $user->refresh();
        $this->assertSame($original->id, $user->graduating_set_id);
        $this->assertSame($imported, $user->import_meta['set_id_at_import']);
        $this->assertNotNull($user->import_meta['set_changed_at_claim']);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'members',
            'subject_id' => $user->id,
            'description' => 'Chose a different set when claiming their profile',
        ]);
        // Approved, so the usual lock now applies.
        $this->assertTrue($user->membershipLocked());
    }

    public function test_a_set_must_be_chosen_to_claim(): void
    {
        $user = $this->importedUser();

        $this->claim($user, ['graduating_set_id' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['graduating_set_id' => 'Choose the set you belong to.']);
        $this->claim($user, ['graduating_set_id' => 999999])->assertStatus(422);

        $this->assertFalse($user->fresh()->account_claimed);
    }

    public function test_the_set_choice_is_ignored_when_the_code_is_wrong(): void
    {
        $user = $this->importedUser();
        $before = $user->graduating_set_id;
        $other = Set::create(['name' => 'Set of 1993', 'year' => 1993]);

        $this->claim($user, ['otp' => 'WRONG1', 'graduating_set_id' => $other->id])->assertStatus(422);

        $this->assertSame($before, $user->fresh()->graduating_set_id);
    }
}
