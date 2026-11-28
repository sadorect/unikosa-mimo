<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Chapter;
use App\Models\Set;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class MembershipLockTest extends TestCase
{
    use RefreshDatabase;

    private Set $set;
    private Set $otherSet;
    private Chapter $chapter;
    private Chapter $otherChapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        [$this->set, $this->otherSet] = [Set::factory()->create(), Set::factory()->create()];
        $this->chapter = Chapter::create(['name' => 'Lagos', 'country' => 'Nigeria']);
        $this->otherChapter = Chapter::create(['name' => 'London', 'country' => 'UK']);
    }

    private function member(string $status = 'approved', array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['status' => $status, 'graduating_set_id' => $this->set->id, 'chapter_id' => $this->chapter->id]);
        $user->assignRole('member');

        return $user;
    }

    private function save(User $user, array $changes)
    {
        return $this->actingAs($user)->from('/profile')->put('/profile', $changes + [
            'name' => $user->name, 'email' => $user->email,
        ]);
    }

    private function assertMembership(User $user, ?int $set, ?int $chapter): void
    {
        $fresh = $user->fresh();
        $this->assertSame([$set, $chapter], [$fresh->graduating_set_id, $fresh->chapter_id]);
    }

    public function test_an_approved_member_cannot_move_or_clear_set_or_chapter(): void
    {
        $user = $this->member();

        foreach ([
            ['graduating_set_id' => $this->otherSet->id], ['graduating_set_id' => ''],
            ['chapter_id' => $this->otherChapter->id], ['chapter_id' => ''],
        ] as $change) {
            $this->save($user, $change + ['city' => 'Changed'])->assertSessionHasErrors(array_key_first($change));
            $this->assertMembership($user, $this->set->id, $this->chapter->id);
        }

        // A refused request saves nothing at all.
        $this->assertNotSame('Changed', $user->fresh()->city);
    }

    public function test_an_approved_member_cannot_fill_an_empty_one(): void
    {
        $user = $this->member(attributes: ['graduating_set_id' => null, 'chapter_id' => null]);

        $this->save($user, ['graduating_set_id' => $this->set->id])->assertSessionHasErrors('graduating_set_id');
        $this->save($user, ['chapter_id' => $this->chapter->id])->assertSessionHasErrors('chapter_id');
        $this->assertMembership($user, null, null);
    }

    public function test_the_rest_of_the_profile_still_saves(): void
    {
        $user = $this->member();

        // The page sends both values back, as strings in a multipart post.
        $this->save($user, ['graduating_set_id' => (string) $this->set->id, 'chapter_id' => (string) $this->chapter->id, 'city' => 'Ibadan'])
            ->assertSessionHasNoErrors();
        $this->save($user, ['city' => 'Abeokuta'])->assertSessionHasNoErrors();

        $this->assertSame('Abeokuta', $user->fresh()->city);
        $this->assertMembership($user, $this->set->id, $this->chapter->id);

        $empty = $this->member(attributes: ['chapter_id' => null]);
        $this->save($empty, ['graduating_set_id' => $this->set->id, 'chapter_id' => ''])->assertSessionHasNoErrors();
    }

    public function test_members_can_choose_before_approval(): void
    {
        foreach (['pending', 'rejected'] as $status) {
            $user = $this->member($status);

            $this->save($user, ['graduating_set_id' => $this->otherSet->id, 'chapter_id' => $this->otherChapter->id])
                ->assertSessionHasNoErrors();
            $this->assertMembership($user, $this->otherSet->id, $this->otherChapter->id);
        }
    }

    public function test_the_other_profile_routes_cannot_move_a_member(): void
    {
        $user = $this->member();
        $change = ['name' => $user->name, 'email' => $user->email, 'graduating_set_id' => $this->otherSet->id, 'chapter_id' => $this->otherChapter->id];

        $this->actingAs($user)->put('/user/profile-information', $change);
        Sanctum::actingAs($user);
        $this->putJson('/api/v1/profile', $change)->assertOk();

        $this->assertMembership($user, $this->set->id, $this->chapter->id);
    }

    public function test_the_page_is_told_whether_to_lock_the_fields(): void
    {
        $this->actingAs($this->member())->get('/profile')->assertInertia(fn ($page) => $page->where('membershipLocked', true));
        $this->actingAs($this->member('pending'))->get('/profile')->assertInertia(fn ($page) => $page->where('membershipLocked', false));
    }

    public function test_a_super_admin_can_still_move_a_member(): void
    {
        $user = $this->member();
        $admin = $this->member();
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['graduating_set_id' => $this->otherSet->id, 'chapter_id' => $this->otherChapter->id])
            ->call('save')->assertHasNoFormErrors();

        $this->assertMembership($user, $this->otherSet->id, $this->otherChapter->id);
    }
}
