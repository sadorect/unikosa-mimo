<?php

namespace Tests\Feature;

use App\Models\AlumniJob;
use App\Models\ServiceListing;
use App\Models\UnikosaNotification;
use App\Models\User;
use App\Support\MemberSearch;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FindMembersTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->viewer = $this->member('Viewer Person');
    }

    private function member(string $name, array $attributes = [], array $privacy = []): User
    {
        $user = User::factory()->create($attributes + ['name' => $name, 'status' => 'approved', 'email_verified_at' => now()]);

        if ($privacy !== []) {
            $user->profilePrivacy()->create($privacy);
        }

        return $user;
    }

    private function hire(User $user, array $attributes = []): ServiceListing
    {
        return $user->serviceListing()->create($attributes + [
            'is_active' => true, 'categories' => ['photography'], 'description' => 'Weddings and parties', 'areas' => 'Lagos, Ogun',
        ]);
    }

    /** @return array<int, string> */
    private function found(array $query): array
    {
        $names = [];

        $this->actingAs($this->viewer)->get(route('directory', $query))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$names) {
                $names = collect($page->toArray()['props']['members']['data'])->pluck('name')->sort()->values()->all();
            });

        return $names;
    }

    public static function relatedWords(): array
    {
        return [
            ['photographer', 'Photography'],
            ['photography', 'Photographer'],
            ['photo', 'Photographer'],
            ['photographers', 'Photographer'],
            ['planner', 'Planning'],
            ['event manager', 'Events Management'],
            ['accountant', 'Accounting'],
            ['catering', 'Caterer'],
            ['designer', 'Graphic Design'],
        ];
    }

    #[DataProvider('relatedWords')]
    public function test_related_words_find_one_another(string $search, string $profession): void
    {
        $this->member('Match Me', ['profession' => $profession]);

        $this->assertSame(['Match Me'], $this->found(['search' => $search]));
    }

    public function test_skills_and_location_are_searched(): void
    {
        $this->member('Skilled One', ['skills' => ['UI/UX', 'Videography'], 'city' => 'Port-Harcourt', 'country' => 'Nigeria']);
        $this->member('Other One', ['skills' => ['Baking'], 'city' => 'Leeds']);

        $this->assertSame(['Skilled One'], $this->found(['search' => 'videography']));
        $this->assertSame(['Skilled One'], $this->found(['search' => 'ux']));
        $this->assertSame(['Skilled One'], $this->found(['search' => 'harcourt']));
        $this->assertSame(['Skilled One'], $this->found(['search' => 'videography nigeria']));
        $this->assertSame([], $this->found(['search' => 'videography leeds']));
    }

    public function test_place_filter_matches_city_country_and_areas_served(): void
    {
        $this->member('City Person', ['city' => 'Lagos', 'profession' => 'Photographer']);
        $this->member('Abroad Person', ['city' => 'London', 'profession' => 'Photographer']);
        $this->hire($this->member('Travels There', ['city' => 'Abeokuta']), ['areas' => 'Lagos and Ogun']);

        $this->assertSame(['City Person', 'Travels There'], $this->found(['place' => 'lagos']));
        $this->assertSame(['Abroad Person'], $this->found(['search' => 'photography', 'place' => 'London']));
    }

    public static function hiddenFields(): array
    {
        return [
            'profession' => [['profession' => 'Zymurgist'], 'show_profession', ['search' => 'zymurgist']],
            'bio' => [['bio' => 'I am a zymurgist'], 'show_profession', ['search' => 'zymurgist']],
            'skills' => [['skills' => ['Zymurgy']], 'show_skills', ['search' => 'zymurgy']],
            'city by search' => [['city' => 'Zaria'], 'show_location', ['search' => 'zaria']],
            'city by place' => [['city' => 'Zaria'], 'show_location', ['place' => 'zaria']],
            'country filter' => [['country' => 'Ghana'], 'show_location', ['country' => 'Ghana']],
            'profession filter' => [['profession' => 'Zymurgist'], 'show_profession', ['profession' => 'zymur']],
        ];
    }

    #[DataProvider('hiddenFields')]
    public function test_a_hidden_detail_cannot_be_found_by_searching_for_it(array $detail, string $switch, array $query): void
    {
        $this->member('Open Book', $detail, [$switch => true]);
        $this->member('Private Person', $detail, [$switch => false]);

        $this->assertSame(['Open Book'], $this->found($query));
    }

    public function test_hidden_details_do_not_affect_ordering(): void
    {
        $this->member('Plumber By Name', ['created_at' => now()->subDay()]);
        $this->member('Plumber Hidden', ['profession' => 'Plumber', 'created_at' => now()->subDays(2)], ['show_profession' => false]);
        $this->member('Plumber Open', ['profession' => 'Plumber', 'created_at' => now()->subDays(3)]);

        $this->actingAs($this->viewer)->get(route('directory', ['search' => 'plumber']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('members.data.0.name', 'Plumber Open')
                ->where('members.data.1.name', 'Plumber By Name')
                ->where('members.data.2.name', 'Plumber Hidden'));
    }

    public function test_punctuation_and_wildcards_do_not_list_everyone(): void
    {
        $this->member('Someone Else');

        $this->assertSame([], $this->found(['search' => '%%']));
        $this->assertSame([], $this->found(['search' => "' OR 1=1 --"]));
        $this->assertSame([], $this->found(['place' => '___']));
    }

    public function test_malformed_filters_do_not_error(): void
    {
        $this->actingAs($this->viewer)->get('/directory?set_id[]=1&chapter_id[]=2&search[]=a&place[]=b&service[]=c&for_hire[]=1')->assertOk();
    }

    public function test_a_hire_listing_is_off_until_switched_on_and_then_shows_at_once(): void
    {
        $seller = $this->member('New Seller');
        $this->assertSame([], $this->found(['for_hire' => 1]));

        $this->actingAs($seller)->put(route('profile.services.update'), [
            'is_active' => true, 'categories' => ['events'], 'description' => 'Full day coordination',
            'areas' => 'Nationwide', 'portfolio_url' => 'https://example.test/work',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['New Seller'], $this->found(['for_hire' => 1]));
        $this->assertSame(['New Seller'], $this->found(['service' => 'events']));
        $this->assertSame([], $this->found(['service' => 'legal']));
        // The category's own words, not only what the member typed.
        $this->assertSame(['New Seller'], $this->found(['search' => 'event planner']));
        $this->assertSame(['New Seller'], $this->found(['service' => 'events', 'place' => 'nationwide']));

        $this->actingAs($this->viewer)->get(route('members.show', $seller))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('member.services.categories.0', 'Event Planning & Management')
                ->where('member.services.portfolio_url', 'https://example.test/work')
                ->where('member.email', null)->where('member.phone', null));

        $this->actingAs($seller)->put(route('profile.services.update'), ['is_active' => false])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([], $this->found(['for_hire' => 1]));
        $this->assertSame([], $this->found(['search' => 'coordination']));
        $this->assertNull($seller->fresh()->publicProfile()['services']);
    }

    public function test_hire_listing_input_is_checked(): void
    {
        $this->actingAs($this->viewer)->put(route('profile.services.update'), ['is_active' => true])
            ->assertSessionHasErrors(['categories', 'description', 'areas']);

        $this->actingAs($this->viewer)->put(route('profile.services.update'), [
            'is_active' => true, 'categories' => ['nonsense'], 'description' => 'x', 'areas' => 'y',
            'portfolio_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors(['categories.0', 'portfolio_url']);

        $this->actingAs($this->viewer)->put(route('profile.services.update'), [
            'is_active' => true, 'categories' => ['events', 'legal', 'health', 'finance', 'property', 'other'],
            'description' => 'x', 'areas' => 'y',
        ])->assertSessionHasErrors('categories');

        $this->assertSame(0, ServiceListing::count());
    }

    public function test_a_removed_listing_stays_down_whatever_the_member_submits(): void
    {
        $seller = $this->member('Taken Down');
        $admin = $this->member('The Admin');
        $this->hire($seller)->takeDown($admin, 'Not a service');

        $this->assertSame([], $this->found(['for_hire' => 1]));
        $this->assertSame(1, UnikosaNotification::where('user_id', $seller->id)->where('type', 'service_listing_removed')->count());

        $this->actingAs($seller->fresh())->put(route('profile.services.update'), [
            'is_active' => true, 'categories' => ['events'], 'description' => 'Back again', 'areas' => 'Lagos',
            'removed_at' => null, 'removed_by_id' => null,
        ])->assertSessionHasNoErrors();

        $this->assertSame([], $this->found(['for_hire' => 1]));
        $this->assertNotNull($seller->serviceListing()->first()->removed_at);

        $seller->serviceListing()->first()->reinstate();
        $this->assertSame(['Taken Down'], $this->found(['for_hire' => 1]));
    }

    public function test_pending_members_are_never_listed(): void
    {
        $this->hire($this->member('Not Approved', ['status' => 'pending']));

        $this->assertSame([], $this->found(['for_hire' => 1]));
    }

    public function test_the_mobile_directory_follows_the_same_rules(): void
    {
        $this->member('Open Book', ['skills' => ['Videography']]);
        $this->member('Private Person', ['skills' => ['Videography']], ['show_skills' => false]);

        $names = collect($this->actingAs($this->viewer, 'sanctum')->getJson('/api/v1/directory?search=videographer')->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Open Book'], $names);
    }

    public function test_words_are_reduced_sensibly(): void
    {
        $this->assertSame('plan', MemberSearch::root('planners'));
        $this->assertSame('photograph', MemberSearch::root('photography'));
        $this->assertSame('event', MemberSearch::root('events'));
        $this->assertSame('dj', MemberSearch::root('dj'));
        $this->assertSame(['photograph'], MemberSearch::roots('looking for a photographer'));
    }

    public function test_hire_an_alumnus_can_now_be_posted_and_filtered(): void
    {
        $this->actingAs($this->viewer)->post(route('jobs.store'), [
            'title' => 'Photographer needed', 'description' => 'One day', 'type' => 'hire_alumnus',
        ])->assertSessionHasNoErrors()->assertRedirect(route('jobs.index'));

        $job = AlumniJob::sole();
        $this->assertSame(['hire_alumnus', 'hire_alumnus', 'pending'], [$job->type, $job->listing_type, $job->status]);

        $job->update(['status' => 'approved']);
        $this->actingAs($this->viewer)->get(route('jobs.index', ['type' => 'hire_alumnus']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('jobs.data', 1));
    }
}
