<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Widgets\PendingApprovalsTable;
use App\Models\Chapter;
use App\Models\Set;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\NewMemberAwaitingReviewNotification;
use App\Support\JoinRoute;
use App\Support\MemberWhatsApp;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Set confirmation on invite sign-ups, "how they joined" for reviewers, WhatsApp links for admins. */
class JoinRouteAndWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private Set $set2023;

    private Set $set2022;

    private User $inviter;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Setting::set('captcha_enabled', 'false');
        Notification::fake();
        Mail::fake();

        $this->set2023 = Set::create(['name' => 'Set of 2023', 'year' => 2023]);
        $this->set2022 = Set::create(['name' => 'Set of 2022', 'year' => 2022]);
        $this->inviter = User::factory()->create(['name' => 'Ada Inviter', 'status' => 'approved', 'graduating_set_id' => $this->set2023->id]);
        $this->inviter->assignRole('member');
        $this->admin = User::factory()->create(['status' => 'approved']);
        $this->admin->assignRole('super_admin');
    }

    private function signUp(array $extra = [])
    {
        return $this->post('/register', $extra + [
            'name' => 'New Classmate', 'email' => 'new@example.com',
            'password' => 'Str0ng!Passw0rd#', 'password_confirmation' => 'Str0ng!Passw0rd#',
            'graduating_set_id' => $this->set2023->id,
        ]);
    }

    private function viaInvite(): void
    {
        $this->get('/join/'.$this->inviter->ensureInviteCode())->assertRedirect();
    }

    // ---- Set confirmation ---------------------------------------------------

    public function test_the_form_knows_the_inviters_set(): void
    {
        $this->viaInvite();
        $this->get('/register?set='.$this->set2023->id)->assertInertia(fn ($page) => $page
            ->where('inviterName', 'Ada Inviter')
            ->where('inviterSetId', $this->set2023->id)
            ->where('preselectedSet', $this->set2023->id));
    }

    public function test_keeping_the_inviters_set_needs_a_yes(): void
    {
        $this->viaInvite();
        $this->signUp()->assertSessionHasErrors('set_confirmed');
        $this->assertFalse(User::where('email', 'new@example.com')->exists());

        $this->signUp(['set_confirmed' => '1'])->assertSessionHasNoErrors();
        $joined = User::where('email', 'new@example.com')->sole();
        $this->assertSame($this->set2023->id, $joined->graduating_set_id);
        $this->assertSame($this->inviter->id, $joined->invited_by_id);
        $this->assertSame(JoinRoute::INVITE, $joined->joined_via);
    }

    public function test_choosing_another_set_needs_no_confirmation(): void
    {
        $this->viaInvite();
        $this->signUp(['graduating_set_id' => $this->set2022->id])->assertSessionHasNoErrors();
        $this->assertSame($this->set2022->id, User::where('email', 'new@example.com')->value('graduating_set_id'));
    }

    public function test_without_an_invite_nothing_extra_is_asked(): void
    {
        $this->signUp()->assertSessionHasNoErrors();
        $this->assertSame(JoinRoute::WEBSITE, User::where('email', 'new@example.com')->value('joined_via'));
    }

    // ---- How they joined ----------------------------------------------------

    public function test_every_route_is_described(): void
    {
        $invited = User::factory()->create(['joined_via' => JoinRoute::INVITE, 'invited_by_id' => $this->inviter->id]);
        $imported = User::factory()->create(['imported' => true, 'account_claimed' => false]);
        $app = User::factory()->create(['joined_via' => JoinRoute::APP]);
        $old = User::factory()->create();

        $this->assertSame('Invited by Ada Inviter (Set of 2023)', JoinRoute::describe($invited));
        $this->assertSame(JoinRoute::IMPORT, $imported->joined_via);
        $this->assertSame('Imported from the alumni records, not claimed yet', JoinRoute::describe($imported));
        $this->assertSame('Signed up in the app', JoinRoute::describe($app));
        $this->assertSame('Signed up themselves', JoinRoute::describe($old));
    }

    public function test_the_mobile_app_and_admin_record_their_route(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => 'App Person', 'email' => 'app@example.com',
            'password' => 'Str0ng!Passw0rd#', 'password_confirmation' => 'Str0ng!Passw0rd#',
            'graduating_set_id' => $this->set2022->id,
        ])->assertSuccessful();
        $this->assertSame(JoinRoute::APP, User::where('email', 'app@example.com')->value('joined_via'));

        $this->actingAs($this->admin);
        Livewire::test(\App\Filament\Resources\UserResource\Pages\CreateUser::class)
            ->fillForm(['name' => 'Admin Made', 'email' => 'made@example.com', 'password' => 'Str0ng!Passw0rd#', 'status' => 'approved'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame(JoinRoute::ADMIN, User::where('email', 'made@example.com')->value('joined_via'));
    }

    public function test_reviewers_see_the_route_on_both_approval_lists_and_in_the_email(): void
    {
        $this->viaInvite();
        $this->signUp(['set_confirmed' => '1']);
        $pending = User::where('email', 'new@example.com')->sole();

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('review.members.0.joined', 'Invited by Ada Inviter (Set of 2023)'));

        Livewire::test(PendingApprovalsTable::class)->assertSee('Invited by Ada Inviter (Set of 2023)');

        Livewire::test(ListUsers::class)
            ->filterTable('joined_via', JoinRoute::INVITE)
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$this->inviter]);

        Notification::assertSentTo($this->admin, NewMemberAwaitingReviewNotification::class, function ($notification) {
            return str_contains(implode(' ', $notification->toMail($this->admin)->introLines), 'How they joined: Invited by Ada Inviter');
        });
    }

    // ---- WhatsApp -------------------------------------------------------------

    public function test_numbers_become_international(): void
    {
        $this->assertSame('2348101234567', MemberWhatsApp::number('0810 123 4567'));
        $this->assertSame('2348101234567', MemberWhatsApp::number('0810 123 4567', 'United Kingdom')); // Nigerian mobile abroad
        $this->assertSame('447912345678', MemberWhatsApp::number('07912 345678', 'United Kingdom'));
        $this->assertSame('2347031234567', MemberWhatsApp::number('07031234567', 'Nigeria'));
        $this->assertSame('447912345678', MemberWhatsApp::number('+44 7912 345678', 'Nigeria'));
        $this->assertSame('447912345678', MemberWhatsApp::number('0044 7912 345678'));
        $this->assertSame('2348101234567', MemberWhatsApp::number('8101234567'));
        $this->assertSame('16175550123', MemberWhatsApp::number('617-555-0123', 'United States'));
        $this->assertSame('2348101234567', MemberWhatsApp::number('2348101234567'));
        $this->assertNull(MemberWhatsApp::number('0801'));
        $this->assertNull(MemberWhatsApp::number(null));
    }

    public function test_admins_get_a_whatsapp_button_on_the_member_page(): void
    {
        $chapter = Chapter::create(['name' => 'UK Chapter', 'country' => 'United Kingdom']);
        $member = User::factory()->create(['phone' => '07912 345678', 'chapter_id' => $chapter->id]);

        $this->actingAs($this->admin);
        Livewire::test(EditUser::class, ['record' => $member->getRouteKey()])
            ->assertSee('https://wa.me/447912345678', false)
            ->assertSee('WhatsApp opens a chat with +447912345678');

        Setting::set(MemberWhatsApp::SETTING, 'false');
        Livewire::test(EditUser::class, ['record' => $member->getRouteKey()])
            ->assertDontSee('wa.me', false);
    }

    public function test_an_unusable_number_says_so_instead_of_linking(): void
    {
        $member = User::factory()->create(['phone' => '0801']);

        $this->actingAs($this->admin);
        Livewire::test(EditUser::class, ['record' => $member->getRouteKey()])
            ->assertDontSee('wa.me', false)
            ->assertSee('can&#039;t be turned into a WhatsApp link', false);
    }

    public function test_the_switch_is_in_site_settings(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(SiteSettings::class)
            ->assertSee('WhatsApp button on member phone numbers')
            ->fillForm(['admin_whatsapp_links' => false])
            ->call('save');
        $this->assertFalse(MemberWhatsApp::enabled());
    }
}
