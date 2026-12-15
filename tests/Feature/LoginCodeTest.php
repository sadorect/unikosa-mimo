<?php

namespace Tests\Feature;

use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoginCodes;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Fortify\Fortify;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class LoginCodeTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Setting::set('captcha_enabled', 'false');
        Mail::fake();
        $this->member = User::factory()->create(['status' => 'approved', 'email' => 'ada@example.com']);
        $this->member->assignRole('member');
    }

    /** Ask for a code and return the one that was emailed. */
    private function requestCode(string $email = 'ada@example.com'): ?string
    {
        $this->post('/login/code', ['email' => $email])->assertRedirect('/login/code');

        $code = null;
        Mail::assertQueued(LoginCodeMail::class, function (LoginCodeMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    private function latestCode(): string
    {
        return Mail::queued(LoginCodeMail::class)->last()->code;
    }

    public function test_login_page_offers_the_code_option(): void
    {
        $this->get('/login')->assertInertia(fn ($page) => $page->component('Auth/Login')->where('loginCodeEnabled', true));
        $this->get('/forgot-password')->assertInertia(fn ($page) => $page->where('loginCodeEnabled', true));
        $this->get('/login/code')->assertOk()->assertInertia(fn ($page) => $page->component('Auth/LoginCode')->where('sentTo', null));
    }

    public function test_a_member_can_sign_in_with_the_emailed_code(): void
    {
        $code = $this->requestCode();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $row = LoginCode::sole();
        $this->assertNotSame($code, $row->code_hash, 'only a hash is stored');
        $this->assertTrue(password_verify($code, $row->code_hash));

        $this->get('/login/code')->assertInertia(fn ($page) => $page->where('sentTo', 'ada@example.com'));

        $this->post('/login/code/verify', ['code' => $code])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->member);
        $this->assertNotNull($row->fresh()->used_at);

        $this->assertTrue(Activity::where('event', 'login_code.sent')->exists());
        $this->assertTrue(Activity::where('event', 'login_code.used')->exists());
    }

    public function test_spaces_and_dashes_in_the_typed_code_are_ignored(): void
    {
        $code = $this->requestCode();

        $this->post('/login/code/verify', ['code' => substr($code, 0, 3).' - '.substr($code, 3)]);
        $this->assertAuthenticatedAs($this->member);
    }

    public function test_the_mail_never_puts_the_code_in_the_subject(): void
    {
        $code = $this->requestCode();
        $mail = Mail::queued(LoginCodeMail::class)->first();

        $this->assertStringNotContainsString($code, $mail->envelope()->subject);
        $this->assertStringContainsString($code, $mail->render());
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class, $mail);
    }

    public function test_unknown_addresses_get_the_same_answer_and_no_mail(): void
    {
        $known = $this->post('/login/code', ['email' => 'ada@example.com']);
        $knownStatus = session('status');
        $this->flushSession();
        $unknown = $this->post('/login/code', ['email' => 'nobody@example.com']);

        $this->assertSame($known->getTargetUrl(), $unknown->getTargetUrl());
        $this->assertSame(
            str_replace('ada@example.com', 'X', $knownStatus),
            str_replace('nobody@example.com', 'X', session('status')),
        );
        Mail::assertQueuedCount(1);
        $this->assertSame(1, LoginCode::count());

        $this->post('/login/code/verify', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_code_works_only_once(): void
    {
        $code = $this->requestCode();
        $this->post('/login/code/verify', ['code' => $code]);
        $this->assertAuthenticated();

        auth()->logout();
        $this->post('/login/code/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_an_expired_code_is_refused(): void
    {
        $code = $this->requestCode();
        $this->travel(LoginCodes::MINUTES + 1)->minutes();

        $this->post('/login/code/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_the_code_only_works_in_the_browser_that_asked(): void
    {
        $code = $this->requestCode();

        // Someone else's browser, with the right email in its own session.
        $this->flushSession();
        $this->withSession([LoginCodes::SESSION_EMAIL => 'ada@example.com', LoginCodes::SESSION_TOKEN => 'not-the-same-browser'])
            ->post('/login/code/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_five_wrong_guesses_cancel_the_code(): void
    {
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < LoginCodes::MAX_ATTEMPTS; $i++) {
            $this->post('/login/code/verify', ['code' => $wrong])->assertSessionHasErrors('code');
        }

        $this->assertStringContainsString('cancelled', session('errors')->first('code'));
        $this->post('/login/code/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertTrue(Activity::where('event', 'login_code.burnt')->exists());
    }

    public function test_guesses_are_capped_per_account_across_codes(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        $guesses = 0;
        // Three codes inside the per-address send limit, four wrong guesses each.
        for ($round = 0; $round < 3; $round++) {
            $this->requestCode();
            for ($i = 0; $i < 4; $i++, $guesses++) {
                $this->post('/login/code/verify', ['code' => '999999' === $this->latestCode() ? '888888' : '999999']);
            }
        }

        $this->travel(16)->minutes(); // past the 15-minute send window
        $this->post('/login/code', ['email' => 'ada@example.com']);
        $code = $this->latestCode();
        for (; $guesses < LoginCodes::GUESSES_PER_ACCOUNT_HOUR; $guesses++) {
            $this->post('/login/code/verify', ['code' => $code === '999999' ? '888888' : '999999']);
        }

        // Even the right code is refused until the hour is up.
        $this->post('/login/code/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_new_code_cancels_the_previous_one(): void
    {
        $first = $this->requestCode();
        $this->post('/login/code', ['email' => 'ada@example.com']);
        $second = $this->latestCode();

        if ($first !== $second) {
            $this->post('/login/code/verify', ['code' => $first])->assertSessionHasErrors('code');
            $this->assertGuest();
        }
        $this->post('/login/code/verify', ['code' => $second]);
        $this->assertAuthenticatedAs($this->member);
    }

    public function test_sending_is_limited_per_address(): void
    {
        for ($i = 0; $i < LoginCodes::PER_EMAIL_15_MIN; $i++) {
            $this->post('/login/code', ['email' => 'ada@example.com'])->assertSessionHasNoErrors();
        }

        $this->post('/login/code', ['email' => 'ADA@example.com'])->assertSessionHasErrors('email');
        Mail::assertQueuedCount(LoginCodes::PER_EMAIL_15_MIN);
    }

    public function test_sending_is_limited_per_ip_across_addresses(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        for ($i = 0; $i < LoginCodes::PER_IP_HOUR; $i++) {
            $this->post('/login/code', ['email' => "someone{$i}@example.com"])->assertSessionHasNoErrors();
        }

        $this->post('/login/code', ['email' => 'ada@example.com'])->assertSessionHasErrors('email');
        Mail::assertNothingQueued();
    }

    public function test_hammering_the_form_gets_a_message_not_a_429_page(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/login/code', ['email' => "x{$i}@example.com"]);
        }

        $this->from('/login/code')->post('/login/code', ['email' => 'ada@example.com'])
            ->assertRedirect('/login/code')
            ->assertSessionHasErrors('email');

        for ($i = 0; $i < 10; $i++) {
            $this->post('/login/code/verify', ['code' => '000000']);
        }
        $this->from('/login/code')->post('/login/code/verify', ['code' => '000000'])
            ->assertRedirect('/login/code')
            ->assertSessionHasErrors(['code' => 'Too many tries. Please wait a minute and try again.']);
    }

    public function test_two_factor_still_applies(): void
    {
        $this->member->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $code = $this->requestCode();
        $this->post('/login/code/verify', ['code' => $code])->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
        $this->assertSame($this->member->id, session('login.id'));
    }

    public function test_rejected_and_unclaimed_accounts_get_no_code(): void
    {
        User::factory()->create(['status' => 'rejected', 'email' => 'no@example.com']);
        $imported = User::factory()->create(['status' => 'approved', 'email' => 'old@example.com', 'imported' => true]);
        $imported->forceFill(['account_claimed' => false])->save();

        $this->post('/login/code', ['email' => 'no@example.com'])->assertSessionHasNoErrors();
        $this->post('/login/code', ['email' => 'old@example.com'])->assertSessionHasNoErrors();

        Mail::assertNothingQueued();
    }

    public function test_a_pending_member_can_sign_in_and_lands_on_the_pending_page(): void
    {
        $this->member->forceFill(['status' => 'pending'])->save();

        $code = $this->requestCode();
        $this->post('/login/code/verify', ['code' => $code]);
        $this->assertAuthenticatedAs($this->member);
        $this->get('/dashboard')->assertRedirect(route('account.pending'));
    }

    public function test_it_can_be_switched_off(): void
    {
        Setting::set('login_code_enabled', 'false');

        $this->get('/login')->assertInertia(fn ($page) => $page->where('loginCodeEnabled', false));
        $this->get('/login/code')->assertNotFound();
        $this->post('/login/code', ['email' => 'ada@example.com'])->assertNotFound();
        $this->post('/login/code/verify', ['code' => '123456'])->assertNotFound();
        Mail::assertNothingQueued();
    }

    public function test_the_captcha_guards_sending_when_login_captcha_is_on(): void
    {
        Setting::set('captcha_enabled', 'true');
        Setting::set('captcha_forms', 'login');

        $this->post('/login/code', ['email' => 'ada@example.com'])->assertSessionHasErrors('captcha_answer');
        Mail::assertNothingQueued();
    }

    public function test_signed_in_members_are_sent_away(): void
    {
        $this->actingAs($this->member)->get('/login/code')->assertRedirect();
    }

    public function test_old_codes_are_pruned(): void
    {
        $this->requestCode();
        $this->travel(8)->days();

        $this->artisan('model:prune', ['--model' => [LoginCode::class]])->assertSuccessful();
        $this->assertSame(0, LoginCode::count());
    }

    public function test_device_description(): void
    {
        $this->assertSame('Chrome on Android', LoginCodes::describeDevice('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36'));
        $this->assertSame('Safari on iPhone/iPad', LoginCodes::describeDevice('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertNull(LoginCodes::describeDevice(null));
    }
}
