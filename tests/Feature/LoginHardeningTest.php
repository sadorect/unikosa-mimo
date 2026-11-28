<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Models\Setting;
use App\Models\User;
use App\Services\Impersonation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Fortify;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class LoginHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Setting::set('captcha_enabled', 'false');
        $this->admin = $this->user('super_admin');
    }

    private function user(string $role = 'member'): User
    {
        $user = User::factory()->create(['status' => 'approved']);
        $user->assignRole($role);

        return $user;
    }

    private function secretOf(User $user): string
    {
        return Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret);
    }

    private function codeFor(User $user): string
    {
        return (new Google2FA)->getCurrentOtp($this->secretOf($user));
    }

    /** Enrols through Fortify's own routes, the way the Security page does. */
    private function enrol(User $user): void
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/user/two-factor-authentication')->assertSessionHasNoErrors();
        $this->getJson('/user/two-factor-qr-code')->assertOk()->assertJsonStructure(['svg']);
        $this->post('/user/confirmed-two-factor-authentication', ['code' => $this->codeFor($user)])->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertCount(8, $this->getJson('/user/two-factor-recovery-codes')->assertOk()->json());
        auth()->logout();
        session()->flush();
        // A code is single use; forget the one spent enrolling.
        cache()->flush();
    }

    public function test_the_security_page_asks_for_the_password_first(): void
    {
        $this->actingAs($this->admin)->get('/account/security')->assertRedirect(route('password.confirm'));
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/account/security')
            ->assertOk()->assertInertia(fn ($page) => $page->component('Account/Security')->where('enabled', false)->where('pending', false));
    }

    public function test_web_login_challenges_an_enrolled_account(): void
    {
        $this->enrol($this->admin);

        $this->post('/login', ['email' => $this->admin->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => $this->codeFor($this->admin)]);
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_admin_login_sends_an_enrolled_account_to_the_challenge(): void
    {
        $this->enrol($this->admin);

        Livewire::test(Login::class)
            ->fillForm(['email' => $this->admin->email, 'password' => 'password'])
            ->call('authenticate')
            ->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->assertSame($this->admin->id, session('login.id'));

        $this->post('/two-factor-challenge', ['code' => $this->codeFor($this->admin)])->assertRedirect(url('/admin'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_the_code_screen_leaves_inertia_with_a_full_page_load(): void
    {
        $this->enrol($this->admin);
        $this->post('/login', ['email' => $this->admin->email, 'password' => 'password']);
        session()->put('url.intended', url('/admin'));
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());

        $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
            ->post('/two-factor-challenge', ['code' => $this->codeFor($this->admin)])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/admin'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_admin_login_rejects_wrong_passwords_and_limits_attempts(): void
    {
        $this->enrol($this->admin);
        $form = Livewire::test(Login::class);

        foreach (range(1, 5) as $i) {
            $form->fillForm(['email' => $this->admin->email, 'password' => 'wrong'])->call('authenticate')->assertHasFormErrors(['email']);
        }

        // Blocked: even the right password gets nowhere.
        $form->fillForm(['email' => $this->admin->email, 'password' => 'password'])->call('authenticate')->assertNoRedirect();
        $this->assertNull(session('login.id'));
        $this->assertGuest();
    }

    public function test_admin_login_is_unchanged_without_two_factor(): void
    {
        Livewire::test(Login::class)->fillForm(['email' => $this->admin->email, 'password' => 'password'])->call('authenticate');

        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_api_login_needs_the_second_factor(): void
    {
        $this->enrol($this->admin);
        $login = fn (array $extra = []) => $this->postJson('/api/v1/login', $extra + ['email' => $this->admin->email, 'password' => 'password']);

        $login()->assertStatus(422)->assertJsonPath('two_factor_required', true)->assertJsonMissingPath('token');
        $login(['code' => '000000'])->assertStatus(422)->assertJsonMissingPath('token');
        $login(['code' => $this->codeFor($this->admin)])->assertOk()->assertJsonStructure(['token']);

        $recovery = $this->admin->fresh()->recoveryCodes()[0];
        $login(['recovery_code' => $recovery])->assertOk()->assertJsonStructure(['token']);
        $login(['recovery_code' => $recovery])->assertStatus(422);
        $this->assertSame(2, $this->admin->tokens()->count());
    }

    public function test_api_login_limits_code_guesses_per_account(): void
    {
        $this->enrol($this->admin);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $login = fn (string $code) => $this->postJson('/api/v1/login', ['email' => $this->admin->email, 'password' => 'password', 'code' => $code]);

        foreach (range(1, 5) as $i) {
            $login('000000')->assertStatus(422);
        }

        $login($this->codeFor($this->admin))->assertStatus(429);
    }

    public function test_api_tokens_expire_after_thirty_days(): void
    {
        $member = $this->user();
        $token = $this->postJson('/api/v1/login', ['email' => $member->email, 'password' => 'password'])->assertOk()->json('token');
        $get = function () use ($token) {
            $this->app['auth']->forgetGuards();

            return $this->withToken($token)->getJson('/api/v1/user');
        };

        $this->travel(29)->days();
        $get()->assertOk();
        $this->travel(2)->days();
        $get()->assertUnauthorized();
    }

    public function test_changing_or_resetting_the_password_revokes_api_tokens(): void
    {
        $member = $this->user();
        $member->createToken('a');
        $this->actingAs($member)->put('/user/password', ['current_password' => 'password', 'password' => 'a-Long-passw0rd!', 'password_confirmation' => 'a-Long-passw0rd!'])->assertSessionHasNoErrors();
        $this->assertSame(0, $member->tokens()->count());

        auth()->logout();
        $member->createToken('b');
        $this->post('/reset-password', ['token' => Password::createToken($member), 'email' => $member->email, 'password' => 'another-Passw0rd!', 'password_confirmation' => 'another-Passw0rd!'])->assertSessionHasNoErrors();
        $this->assertSame(0, $member->tokens()->count());
    }

    public function test_the_requirement_is_off_by_default(): void
    {
        $this->assertFalse(config('auth.admin_two_factor_required'));
        $this->actingAs($this->admin)->get('/admin')->assertOk();
    }

    public function test_when_required_unenrolled_admins_are_sent_to_set_it_up(): void
    {
        config(['auth.admin_two_factor_required' => true]);

        foreach (['/admin', '/admin/users', '/admin/financial-reports', '/admin/export-users'] as $url) {
            $this->actingAs($this->admin)->get($url)->assertRedirect(route('account.security'));
        }
        // The way out stays open.
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/account/security')->assertOk();

        $this->enrol($this->admin);
        $this->actingAs($this->admin->fresh())->get('/admin')->assertOk();
    }

    public function test_impersonation_cannot_reach_security_settings(): void
    {
        $member = $this->user();

        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('impersonate.start', $member))->assertRedirect();

        $this->get('/account/security')->assertRedirect(route('password.confirm'));
        $this->post('/user/two-factor-authentication')->assertRedirect(route('password.confirm'));
        $this->assertNull($member->fresh()->two_factor_secret);
        $this->withSession([Impersonation::SESSION_KEY => $this->admin->id, 'auth.password_confirmed_at' => time()])
            ->get('/account/security')->assertForbidden();
    }

    public function test_the_recovery_command_turns_two_factor_off(): void
    {
        $this->enrol($this->admin);

        $this->artisan('user:disable-2fa', ['email' => $this->admin->email])->assertSuccessful();
        $this->assertFalse($this->admin->fresh()->hasEnabledTwoFactorAuthentication());
        $this->artisan('user:disable-2fa', ['email' => 'nobody@example.com'])->assertFailed();
    }

    public function test_the_visitor_address_is_believed_only_from_cloudflare(): void
    {
        Route::get('/_ip', fn () => response()->json(['ip' => request()->ip(), 'host' => request()->getHost()]));
        $ip = fn (string $from, string $forwarded) => $this->withServerVariables(['REMOTE_ADDR' => $from])
            ->get('/_ip', ['X-Forwarded-For' => $forwarded, 'X-Forwarded-Host' => 'evil.example'])->json();

        foreach (['162.158.10.20', '2606:4700::1'] as $cloudflare) {
            $this->assertSame('203.0.113.9', $ip($cloudflare, '203.0.113.9')['ip']);
            // Cloudflare appends the real visitor, so a forged first entry loses.
            $this->assertSame('203.0.113.9', $ip($cloudflare, '198.51.100.1, 203.0.113.9')['ip']);
        }

        $this->assertSame('198.51.100.7', $ip('198.51.100.7', '203.0.113.9')['ip']);
        $this->assertNotSame('evil.example', $ip('162.158.10.20', '203.0.113.9')['host']);
    }
}
