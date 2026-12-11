<?php

namespace Tests\Feature;

use App\Filament\Pages\RolesAndPermissions;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesAndPermissionsPageTest extends TestCase
{
    use RefreshDatabase;

    protected User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->super = User::factory()->create(['status' => 'approved']);
        $this->super->assignRole('super_admin');
    }

    public function test_only_super_admins_can_open_it(): void
    {
        $coordinator = User::factory()->create(['status' => 'approved']);
        $coordinator->assignRole('set_representative');
        $moderator = User::factory()->create(['status' => 'approved']);
        $moderator->assignRole('content_moderator');

        foreach ([$coordinator, $moderator] as $user) {
            $this->actingAs($user)->get(RolesAndPermissions::getUrl())->assertForbidden();
        }

        $this->actingAs($this->super)->get(RolesAndPermissions::getUrl())->assertOk();
    }

    public function test_a_role_form_starts_with_its_current_permissions(): void
    {
        $this->actingAs($this->super);

        Livewire::test(RolesAndPermissions::class)
            ->assertFormSet(fn (array $state) => collect($state['roles']['set_representative'])->sort()->values()->all()
                === ['manage events', 'manage members']);
    }

    public function test_saving_changes_a_role_and_is_logged(): void
    {
        $this->actingAs($this->super);

        Livewire::test(RolesAndPermissions::class)
            ->set('data.roles.set_representative', ['manage members'])
            ->call('save')
            ->assertHasNoFormErrors();

        $role = Role::findByName('set_representative')->fresh();
        $this->assertSame(['manage members'], $role->permissions->pluck('name')->all());

        $log = Activity::where('log_name', 'roles')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(['manage events'], $log->properties['changes']['set_representative']['removed']);
        $this->assertSame($this->super->id, $log->causer_id);
    }

    public function test_unknown_permission_names_are_ignored(): void
    {
        $this->actingAs($this->super);

        Livewire::test(RolesAndPermissions::class)
            ->set('data.roles.chapter_head', ['manage events', 'delete the universe'])
            ->call('save');

        $this->assertSame(['manage events'], Role::findByName('chapter_head')->permissions->pluck('name')->all());
    }

    public function test_super_admin_and_member_cannot_be_edited(): void
    {
        $this->actingAs($this->super);

        Livewire::test(RolesAndPermissions::class)
            ->set('data.roles.super_admin', [])
            ->set('data.roles.member', ['manage settings'])
            ->call('save');

        $this->assertSame(\Spatie\Permission\Models\Permission::count(), Role::findByName('super_admin')->permissions->count());
        $this->assertSame(0, Role::findByName('member')->permissions->count());
    }

    public function test_a_non_super_admin_cannot_call_save(): void
    {
        $moderator = User::factory()->create(['status' => 'approved']);
        $moderator->assignRole('content_moderator');
        $this->actingAs($moderator);

        try {
            Livewire::test(RolesAndPermissions::class)
                ->set('data.roles.content_moderator', ['manage settings'])
                ->call('save');
        } catch (\Throwable) {
        }

        $this->assertFalse(Role::findByName('content_moderator')->hasPermissionTo('manage settings'));
    }

    public function test_reseeding_keeps_choices_made_in_the_admin(): void
    {
        Role::findByName('chapter_head')->syncPermissions(['manage events', 'manage chapters']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertEqualsCanonicalizing(
            ['manage events', 'manage chapters'],
            Role::findByName('chapter_head')->fresh()->permissions->pluck('name')->all(),
        );
    }
}
