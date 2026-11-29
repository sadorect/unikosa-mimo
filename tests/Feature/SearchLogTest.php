<?php

namespace Tests\Feature;

use App\Filament\Resources\SearchLogResource;
use App\Filament\Resources\ServiceListingResource;
use App\Models\SearchLog;
use App\Models\User;
use App\Services\Impersonation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class SearchLogTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->member = User::factory()->create(['status' => 'approved', 'email_verified_at' => now()]);
        $this->freezeTime();
    }

    private function search(array $query, string $route = 'directory'): void
    {
        $this->actingAs($this->member)->get(route($route, $query))->assertOk();
    }

    private function terms(): array
    {
        return SearchLog::orderBy('id')->pluck('term')->all();
    }

    public function test_who_searched_what_is_recorded(): void
    {
        $this->search(['search' => '  wedding   photographer ', 'place' => 'Lagos']);

        $log = SearchLog::sole();
        $this->assertSame($this->member->id, $log->user_id);
        $this->assertSame(['directory', 'wedding photographer', ['place' => 'Lagos'], 1 - 1], [$log->source, $log->term, $log->filters, $log->results_count]);
        $this->assertNull($log->ip_address, 'the account identifies a signed-in member');
        $this->assertNull($log->impersonator_id);
    }

    public function test_opening_a_page_or_turning_it_is_not_a_search(): void
    {
        $this->search([]);
        $this->search(['search' => 'chef', 'page' => 2]);

        $this->assertSame(0, SearchLog::count());
    }

    public function test_typing_leaves_one_row(): void
    {
        foreach (['pho', 'photog', 'photographer', 'photographer', 'photog', 'ph'] as $term) {
            $this->travel(2)->seconds();
            $this->search(['search' => $term]);
        }

        $this->assertSame(['photographer'], $this->terms());
    }

    public function test_typing_a_place_also_leaves_one_row(): void
    {
        foreach (['la', 'lag', 'lagos', 'lag'] as $place) {
            $this->travel(2)->seconds();
            $this->search(['place' => $place]);
        }

        $this->assertSame([['place' => 'lagos']], SearchLog::pluck('filters')->all());
    }

    public function test_a_different_search_filter_or_later_visit_gets_its_own_row(): void
    {
        $this->search(['search' => 'chef']);
        $this->search(['search' => 'lawyer']);
        $this->search(['search' => 'lawyer', 'place' => 'Abuja']);
        $this->travel(31)->seconds();
        $this->search(['search' => 'lawyer', 'place' => 'Abuja']);

        $this->assertSame(['chef', 'lawyer', 'lawyer', 'lawyer'], $this->terms());
    }

    public function test_a_filter_on_its_own_counts(): void
    {
        $this->search(['service' => 'photography', 'for_hire' => 0]);

        $this->assertSame(['service' => 'photography'], SearchLog::sole()->filters);
        $this->assertNull(SearchLog::sole()->term);
    }

    public function test_job_business_and_mobile_searches_are_recorded(): void
    {
        $this->search(['search' => 'driver'], 'jobs.index');
        $this->search(['search' => 'bakery'], 'business.index');
        $this->actingAs($this->member, 'sanctum')->getJson('/api/v1/directory?search=tailor')->assertOk();

        $this->assertSame(
            ['jobs' => 'driver', 'business' => 'bakery', 'api_directory' => 'tailor'],
            SearchLog::orderBy('id')->pluck('term', 'source')->all(),
        );
        $this->assertSame([$this->member->id], SearchLog::distinct()->pluck('user_id')->all());
    }

    public function test_a_signed_out_claim_search_is_recorded_by_address(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.44'])
            ->postJson('/api/v1/claim-profile/search', ['query' => 'Ada Obi'])->assertOk();

        $log = SearchLog::sole();
        $this->assertSame([null, 'claim_profile', 'Ada Obi', '192.0.2.44'], [$log->user_id, $log->source, $log->term, $log->ip_address]);
    }

    public function test_searches_made_while_signed_in_as_a_member_name_the_admin(): void
    {
        $admin = User::factory()->create(['status' => 'approved', 'email_verified_at' => now()]);

        $this->actingAs($this->member)->withSession([Impersonation::SESSION_KEY => $admin->id])
            ->get(route('directory', ['search' => 'chef']))->assertOk();

        $this->assertSame($admin->id, SearchLog::sole()->impersonator_id);

        // and they are not handed to the member as their own history
        $this->flushSession();
        $export = $this->actingAs($this->member)->get(route('profile.export.download'))->json();
        $this->assertSame([], $export['search_history']);
    }

    public function test_a_member_can_export_their_own_search_history(): void
    {
        $this->search(['search' => 'chef']);

        $export = $this->actingAs($this->member)->get(route('profile.export.download'))->json();
        $this->assertSame('chef', $export['search_history'][0]['term']);
    }

    public function test_a_failure_to_log_does_not_break_searching(): void
    {
        Schema::drop('search_logs');

        $this->search(['search' => 'chef']);
    }

    public function test_old_rows_are_pruned(): void
    {
        config(['search.log_retention_days' => 365]);
        foreach ([366, 364] as $days) {
            SearchLog::create(['user_id' => $this->member->id, 'source' => 'directory', 'term' => "{$days}", 'searched_at' => now()->subDays($days)]);
        }

        $this->artisan('model:prune', ['--model' => [SearchLog::class]])->assertSuccessful();

        $this->assertSame(['364'], $this->terms());
    }

    public function test_only_a_super_admin_can_read_the_log(): void
    {
        $moderator = User::factory()->create(['status' => 'approved']);
        $moderator->givePermissionTo('manage business listings');
        $this->actingAs($moderator);

        $this->assertFalse(SearchLogResource::canViewAny());
        $this->assertTrue(ServiceListingResource::canViewAny());

        $admin = User::factory()->create(['status' => 'approved']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        $this->assertTrue(SearchLogResource::canViewAny());
    }

    public function test_the_admin_screens_render_and_can_remove_a_listing(): void
    {
        $admin = User::factory()->create(['status' => 'approved', 'email_verified_at' => now()]);
        $admin->assignRole('super_admin');
        $listing = $this->member->serviceListing()->create(['is_active' => true, 'categories' => ['legal'], 'description' => 'Conveyancing', 'areas' => 'Lagos']);
        $log = SearchLog::create(['user_id' => $this->member->id, 'source' => 'directory', 'term' => 'chef', 'filters' => ['for_hire' => '1', 'service' => 'legal'], 'searched_at' => now()]);
        $guest = SearchLog::create(['source' => 'claim_profile', 'term' => 'Ada', 'ip_address' => '192.0.2.9', 'searched_at' => now()]);
        $this->actingAs($admin);

        Livewire::test(SearchLogResource\Pages\ListSearchLogs::class)
            ->assertCanSeeTableRecords([$log, $guest])
            ->assertSee('Service: Legal')->assertSee('Signed-out visitor')->assertSee('192.0.2.9')
            ->filterTable('source', 'claim_profile')->assertCanNotSeeTableRecords([$log]);

        Livewire::test(ServiceListingResource\Pages\ListServiceListings::class)
            ->assertCanSeeTableRecords([$listing])
            ->callTableAction('remove', $listing, ['reason' => 'Spam']);

        $this->assertSame([$admin->id, 'Spam'], [$listing->fresh()->removed_by_id, $listing->fresh()->removal_reason]);

        Livewire::test(ServiceListingResource\Pages\ListServiceListings::class)->callTableAction('restore', $listing->fresh());
        $this->assertTrue($listing->fresh()->isLive());
    }
}
