<?php

namespace Tests\Feature;

use App\Filament\Pages\EmailJourneys;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\JourneyEmail;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class EmailJourneysPageTest extends TestCase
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

    public function test_only_admins_who_manage_settings_can_open_it(): void
    {
        $moderator = User::factory()->create(['status' => 'approved']);
        $moderator->assignRole('content_moderator');

        $this->actingAs($moderator)->get(EmailJourneys::getUrl())->assertForbidden();
        $this->actingAs($this->super)->get(EmailJourneys::getUrl())->assertOk()->assertSee('Member funnel');
    }

    public function test_switches_start_off_and_save(): void
    {
        $this->actingAs($this->super);

        Livewire::test(EmailJourneys::class)
            ->assertSet('data.email_journeys_enabled', false)
            ->set('data.email_journeys_enabled', true)
            ->set('data.email_step_claim_day21', false)
            ->call('save');

        $this->assertSame('1', Setting::get('email_journeys_enabled'));
        $this->assertSame('0', Setting::get('monthly_update_enabled'));
        $this->assertSame('0', Setting::get('email_step_claim_day21'));
    }

    public function test_a_test_email_goes_to_the_admin(): void
    {
        Notification::fake();
        $this->actingAs($this->super);

        Livewire::test(EmailJourneys::class)->set('data.test_step', 'welcome.day15')->call('sendTest');

        Notification::assertSentTo($this->super, JourneyEmail::class, fn ($n) => $n->stepKey === 'welcome.day15' && $n->logId === null);
    }
}
