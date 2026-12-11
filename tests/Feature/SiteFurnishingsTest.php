<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\ActivityLogResource;
use App\Filament\Resources\ActivityLogResource\Pages\ListActivityLogs;
use App\Mail\NewContactMessage;
use App\Models\Setting;
use App\Models\User;
use App\Support\LegalCopy;
use App\Support\SiteIcon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class SiteFurnishingsTest extends TestCase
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

    // ── header icon ────────────────────────────────────────────────

    public function test_the_header_icon_is_on_by_default_and_uses_the_standard_icon(): void
    {
        $this->assertTrue(SiteIcon::enabled());
        $this->assertStringEndsWith('icons/apple-touch-icon.png', SiteIcon::url());
    }

    public function test_it_can_be_switched_off(): void
    {
        Setting::set('header_show_icon', 'false', 'branding');

        $this->assertNull(SiteIcon::url());
        $this->get('/')->assertOk()->assertSee('"header_icon_url":null', false);
    }

    public function test_an_uploaded_source_falls_back_when_nothing_is_uploaded(): void
    {
        Setting::set('header_icon_source', 'logo', 'branding');

        $this->assertStringEndsWith('icons/apple-touch-icon.png', SiteIcon::url());
    }

    public function test_pages_receive_the_icon_url(): void
    {
        $this->get('/')->assertOk()->assertSee('"header_icon_url":"', false);
    }

    public function test_the_admin_can_change_the_option_in_site_settings(): void
    {
        $this->actingAs($this->super);

        Livewire::test(SiteSettings::class)
            ->assertFormSet(['header_show_icon' => true, 'header_icon_source' => 'standard'])
            ->fillForm(['header_show_icon' => false])
            ->call('save');

        $this->assertSame('false', Setting::get('header_show_icon'));
        $this->assertNull(SiteIcon::url());

        Livewire::test(SiteSettings::class)
            ->fillForm(['header_show_icon' => true, 'header_icon_source' => 'favicon'])
            ->call('save');

        $this->assertSame('true', Setting::get('header_show_icon'));
        $this->assertSame('favicon', Setting::get('header_icon_source'));
    }

    // ── contact page + form ────────────────────────────────────────

    public function test_a_configured_contact_address_takes_over(): void
    {
        Mail::fake();
        Setting::set('contact_email', 'office@example.test', 'contact');
        Setting::set('captcha_enabled', 'false', 'captcha');

        $this->post(route('contact.store'), ['name' => 'Visitor', 'email' => 'visitor@example.test', 'message' => 'Hello there']);

        Mail::assertSent(NewContactMessage::class, fn ($mail) => $mail->hasTo('office@example.test') && ! $mail->hasTo($this->super->email));
    }

    public function test_contact_messages_go_to_every_super_admin_until_an_address_is_set(): void
    {
        Mail::fake();
        Setting::set('captcha_enabled', 'false', 'captcha');
        $second = User::factory()->create(['status' => 'approved']);
        $second->assignRole('super_admin');
        $member = User::factory()->create(['status' => 'approved']);

        $this->post(route('contact.store'), ['name' => 'Visitor', 'email' => 'visitor@example.test', 'message' => 'Hello there']);

        Mail::assertSent(NewContactMessage::class, fn ($mail) => $mail->hasTo($this->super->email) && $mail->hasTo($second->email) && ! $mail->hasTo($member->email));
    }

    // ── legal + contact copy migration ─────────────────────────────

    public function test_the_migration_adds_the_missing_privacy_paragraphs_once(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'legal_privacy_policy'], ['value' => '<p>Original text.</p>', 'group' => 'legal']);
        DB::table('settings')->updateOrInsert(['key' => 'contact_page_content'], ['value' => '<p>Reach us at <a href="mailto:noreply@sadorect.com">noreply@sadorect.com</a>.</p>', 'group' => 'legal']);

        $migration = require base_path('database/migrations/2026_12_11_000001_update_privacy_and_contact_copy.php');
        $migration->up();
        $migration->up();

        $policy = Setting::get('legal_privacy_policy');
        $this->assertStringStartsWith('<p>Original text.</p>', $policy);
        $this->assertSame(1, substr_count($policy, LegalCopy::PRIVACY_MARKER));
        $this->assertStringContainsString('Search records', $policy);
        $this->assertStringNotContainsString('sadorect.com', Setting::get('contact_page_content'));
    }

    public function test_an_edited_contact_page_is_left_alone(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'contact_page_content'], ['value' => '<p>Write to office@unikosa.test</p>', 'group' => 'legal']);

        (require base_path('database/migrations/2026_12_11_000001_update_privacy_and_contact_copy.php'))->up();

        $this->assertSame('<p>Write to office@unikosa.test</p>', Setting::get('contact_page_content'));
    }

    // ── audit log ──────────────────────────────────────────────────

    public function test_only_super_admins_see_the_audit_log(): void
    {
        $coordinator = User::factory()->create(['status' => 'approved']);
        $coordinator->assignRole('set_representative');

        $this->actingAs($coordinator);
        $this->assertFalse(ActivityLogResource::canViewAny());
        $this->get(ActivityLogResource::getUrl())->assertForbidden();

        $this->actingAs($this->super);
        $this->assertTrue(ActivityLogResource::canViewAny());
        $this->get(ActivityLogResource::getUrl())->assertOk();
    }

    public function test_the_audit_log_lists_entries_and_hides_secrets(): void
    {
        $this->actingAs($this->super);

        $entry = activity('roles')->causedBy($this->super)->event('permissions.changed')
            ->withProperties(['changes' => ['chapter_head' => ['added' => ['manage events']]], 'password' => 'hunter2'])
            ->log('Role permissions changed: chapter_head');

        Livewire::test(ListActivityLogs::class)
            ->assertCanSeeTableRecords([$entry])
            ->assertSee('Role permissions changed: chapter_head')
            ->filterTable('log_name', 'roles')
            ->assertCanSeeTableRecords([$entry]);

        $lines = ActivityLogResource::describeProperties($entry);
        $this->assertSame('(hidden)', $lines['password']);
        $this->assertSame('manage events', $lines['changes › chapter_head › added › 0']);
    }

    public function test_the_audit_log_cannot_be_edited_or_deleted(): void
    {
        $this->actingAs($this->super);

        $this->assertFalse(ActivityLogResource::canCreate());
        $this->assertFalse(ActivityLogResource::canDeleteAny());
    }
}
