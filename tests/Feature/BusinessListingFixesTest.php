<?php

namespace Tests\Feature;

use App\Filament\Resources\BusinessListingResource\Pages\CreateBusinessListing;
use App\Models\BusinessListing;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BusinessListingFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function member(): User
    {
        return User::factory()->create(['status' => 'approved', 'email_verified_at' => now()]);
    }

    private function submit(User $user, string $name)
    {
        return $this->actingAs($user)->post(route('business.store'), [
            'name' => $name, 'description' => 'We sell things', 'category' => 'Retail',
        ]);
    }

    public function test_two_listings_with_the_same_name_both_save(): void
    {
        $a = $this->member();
        $b = $this->member();

        $this->submit($a, 'Ade Foods')->assertRedirect(route('business.index'));
        $this->submit($b, 'Ade Foods')->assertRedirect(route('business.index'));

        $this->assertSame(['ade-foods', 'ade-foods-2'], BusinessListing::orderBy('id')->pluck('slug')->all());
    }

    public function test_a_deleted_listing_still_reserves_its_slug(): void
    {
        $user = $this->member();
        $this->submit($user, 'Ade Foods');
        BusinessListing::first()->delete();

        $this->submit($user, 'Ade Foods')->assertRedirect(route('business.index'));

        $this->assertSame(2, BusinessListing::withTrashed()->count());
    }

    public function test_a_name_with_no_latin_letters_still_gets_a_slug(): void
    {
        $user = $this->member();

        $this->submit($user, 'ቡና ቤት')->assertRedirect(route('business.index'));
        $this->submit($user, '!!!')->assertRedirect(route('business.index'));

        $this->assertSame(2, BusinessListing::count());
        $this->assertSame(2, BusinessListing::distinct('slug')->count('slug'));
    }

    public function test_admin_created_listing_belongs_to_the_admin(): void
    {
        $admin = $this->member();
        $admin->assignRole('super_admin');

        Livewire::actingAs($admin)->test(CreateBusinessListing::class)
            ->fillForm(['name' => 'Admin Made', 'description' => 'Desc', 'category' => 'Retail', 'status' => 'approved'])
            ->call('create')
            ->assertHasNoFormErrors();

        $listing = BusinessListing::where('name', 'Admin Made')->firstOrFail();
        $this->assertSame($admin->id, $listing->user_id);
    }

    public function test_pages_still_load_when_the_owner_has_been_deleted(): void
    {
        $owner = $this->member();
        $listing = BusinessListing::create([
            'user_id' => $owner->id, 'name' => 'Orphan Ltd', 'description' => 'Desc', 'category' => 'Retail', 'status' => 'approved',
        ]);
        $owner->delete();

        $viewer = $this->member();
        $this->actingAs($viewer)->get(route('business.index'))->assertOk()->assertSee('Orphan Ltd');
        $this->actingAs($viewer)->get(route('business.show', $listing))->assertOk()
            ->assertInertia(fn ($page) => $page->where('business.owner', null));
    }
}
