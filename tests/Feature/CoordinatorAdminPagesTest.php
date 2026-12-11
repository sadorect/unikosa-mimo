<?php

namespace Tests\Feature;

use App\Filament\Pages\DataExport;
use App\Filament\Pages\ImportMembers;
use App\Filament\Pages\MergeMembers;
use App\Models\Set;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A set coordinator holds `manage members` so they can review their own set's
 * sign-ups. The export, merge and import pages act on every member, so they
 * belong to super admins alone.
 */
class CoordinatorAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $super;
    protected User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $set = Set::create(['name' => 'Set of 2005', 'year' => 2005]);

        $this->super = User::factory()->create(['status' => 'approved']);
        $this->super->assignRole('super_admin');

        $this->coordinator = User::factory()->create(['status' => 'approved']);
        $this->coordinator->assignRole('set_representative');
        $this->coordinator->coordinatedSets()->attach($set->id);
    }

    public static function pages(): array
    {
        return [[DataExport::class], [MergeMembers::class], [ImportMembers::class]];
    }

    /** @dataProvider pages */
    public function test_coordinator_cannot_open_the_page(string $page): void
    {
        $this->actingAs($this->coordinator);

        $this->assertFalse($page::canAccess());
        $this->get($page::getUrl())->assertForbidden();
    }

    /** @dataProvider pages */
    public function test_super_admin_can_open_the_page(string $page): void
    {
        $this->actingAs($this->super);

        $this->assertTrue($page::canAccess());
        $this->get($page::getUrl())->assertOk();
    }

    public function test_coordinator_cannot_absorb_a_super_admin_by_merging(): void
    {
        $this->actingAs($this->coordinator);

        try {
            Livewire::test(MergeMembers::class)
                ->set('primaryId', $this->coordinator->id)
                ->set('duplicateId', $this->super->id)
                ->call('mergeRecords');
        } catch (\Throwable) {
            // refused at mount: that is the point
        }

        $this->assertNotNull(User::find($this->super->id), 'the super admin must survive');
        $this->assertFalse($this->coordinator->fresh()->hasRole('super_admin'));
    }
}
