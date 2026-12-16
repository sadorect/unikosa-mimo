<?php

namespace Tests\Feature;

use App\Jobs\SendBlogDigest;
use App\Jobs\SendEmailJourneys;
use App\Jobs\SendMonthlyUpdate;
use App\Models\BlogPost;
use App\Models\EmailJourneyLog;
use App\Models\Event;
use App\Models\Set;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\BlogDigestNotification;
use App\Notifications\ClassmateClaimReminder;
use App\Notifications\JourneyEmail;
use App\Notifications\MonthlyUpdateNotification;
use App\Notifications\SetNeedsCoordinatorNotification;
use App\Support\BounceParser;
use App\Support\EmailJourneys;
use App\Support\MemberMail;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MemberEmailJourneyTest extends TestCase
{
    use RefreshDatabase;

    private Set $set;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->set = Set::firstOrCreate(['year' => 1995], ['name' => 'Set of 1995']);
    }

    private function member(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'status' => 'approved',
            'graduating_set_id' => $this->set->id,
            'reviewed_at' => now()->subYear(),
        ], $attributes));
        $user->assignRole('member');

        return $user;
    }

    private function unclaimed(array $attributes = []): User
    {
        return $this->member(array_merge([
            'imported' => true, 'account_claimed' => false, 'password' => null, 'claim_invited_at' => now()->subDays(5),
        ], $attributes));
    }

    // Who gets non-essential email

    public function test_digests_skip_unclaimed_profiles_opted_out_and_bounced_members_and_are_paced(): void
    {
        Notification::fake();
        $author = $this->member();
        BlogPost::create(['user_id' => $author->id, 'title' => 'News', 'slug' => 'news', 'body' => 'x', 'status' => 'published', 'published_at' => now()]);

        $a = $this->member();
        $b = $this->member();
        $unclaimed = $this->unclaimed();
        $optedOut = $this->member(['email_opt_out_at' => now()]);
        $bounced = $this->member(['email_bounced_at' => now()]);
        $noDigest = $this->member();
        $noDigest->profilePrivacy()->create(['email_digest' => false]);

        (new SendBlogDigest)->handle();

        Notification::assertSentTo([$a, $b], BlogDigestNotification::class);
        Notification::assertNotSentTo([$unclaimed, $optedOut, $bounced, $noDigest], BlogDigestNotification::class);

        $delays = [];
        foreach ([$author, $a, $b] as $member) {
            Notification::assertSentTo($member, BlogDigestNotification::class, function ($n) use (&$delays) {
                $delays[] = (int) round(abs($n->delay->diffInSeconds(now())));

                return true;
            });
        }
        sort($delays);
        $this->assertSame([0, MemberMail::spacing(), 2 * MemberMail::spacing()], $delays);
    }

    public function test_blog_digest_stops_once_the_monthly_update_is_on(): void
    {
        Notification::fake();
        $author = $this->member();
        BlogPost::create(['user_id' => $author->id, 'title' => 'News', 'slug' => 'news', 'body' => 'x', 'status' => 'published', 'published_at' => now()]);
        Setting::set('monthly_update_enabled', '1', 'email');

        (new SendBlogDigest)->handle();

        Notification::assertNothingSent();
    }

    public function test_marketing_mail_carries_one_click_unsubscribe_headers(): void
    {
        $member = $this->member();
        $mail = (new JourneyEmail('welcome.day3'))->toMail($member);
        $message = new \Symfony\Component\Mime\Email;
        foreach ($mail->callbacks as $callback) {
            $callback($message);
        }

        $this->assertStringContainsString('/email/unsubscribe/'.$member->id.'/tips', $message->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $message->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
    }

    // Unsubscribing

    public function test_opening_the_unsubscribe_link_changes_nothing(): void
    {
        $member = $this->member();

        $this->get(MemberMail::unsubscribeUrl($member, 'tips'))->assertOk();

        $this->assertTrue(MemberMail::canReceive($member->fresh(), 'tips'));
    }

    public function test_one_click_unsubscribe_turns_off_that_category_only(): void
    {
        $member = $this->member();

        $this->post(MemberMail::unsubscribeUrl($member, 'tips'), ['List-Unsubscribe' => 'One-Click'])->assertNoContent();

        $member->refresh();
        $this->assertFalse(MemberMail::canReceive($member, 'tips'));
        $this->assertTrue(MemberMail::canReceive($member, 'digest'));
    }

    public function test_unsubscribe_from_everything_and_claim_reminders(): void
    {
        $member = $this->member();
        $this->post(MemberMail::unsubscribeUrl($member, 'digest'), ['scope' => 'all'])->assertNoContent();
        $this->assertNotNull($member->fresh()->email_opt_out_at);

        $unclaimed = $this->unclaimed();
        $this->post(MemberMail::unsubscribeUrl($unclaimed, 'claim'))->assertNoContent();
        $this->assertFalse(MemberMail::canReceive($unclaimed->fresh(), 'claim'));
    }

    public function test_an_unsigned_or_tampered_unsubscribe_link_is_refused(): void
    {
        $member = $this->member();
        $other = $this->member();
        $url = str_replace('/'.$member->id.'/', '/'.$other->id.'/', MemberMail::unsubscribeUrl($member, 'tips'));

        $this->post($url)->assertForbidden();
        $this->post('/email/unsubscribe/'.$member->id.'/tips')->assertForbidden();
        $this->assertTrue(MemberMail::canReceive($other->fresh(), 'tips'));
    }

    public function test_members_change_email_settings_on_their_profile(): void
    {
        $member = $this->member();

        $this->actingAs($member)->put('/profile/privacy', ['email_birthday' => false, 'email_opt_out' => true])->assertRedirect();

        $member->refresh();
        $this->assertNotNull($member->email_opt_out_at);
        $this->assertFalse($member->profilePrivacy->email_birthday);

        $this->actingAs($member)->put('/profile/privacy', ['email_opt_out' => false]);
        $this->assertNull($member->fresh()->email_opt_out_at);
    }

    public function test_a_new_email_address_clears_a_bounce(): void
    {
        $member = $this->member(['email_bounced_at' => now()]);

        $member->update(['email' => 'fixed@example.com']);

        $this->assertNull($member->fresh()->email_bounced_at);
    }

    // Journeys

    public function test_journeys_send_nothing_until_switched_on(): void
    {
        Notification::fake();
        $this->unclaimed();

        (new SendEmailJourneys)->handle();

        Notification::assertNothingSent();
        $this->assertSame(0, EmailJourneyLog::count());
    }

    public function test_the_day_zero_welcome_then_the_profile_tip_three_days_later(): void
    {
        Notification::fake();
        Setting::set('email_journeys_enabled', '1', 'email');
        $member = $this->member(['imported' => true, 'account_claimed' => true, 'claimed_at' => now()]);

        (new SendEmailJourneys)->handle();
        $this->travel(3)->days();
        (new SendEmailJourneys)->handle();

        $steps = Notification::sent($member, JourneyEmail::class)->map->stepKey->all();
        $this->assertSame(['welcome.day0', 'welcome.day3'], $steps);
    }

    public function test_claim_reminder_goes_out_once_on_day_five(): void
    {
        Notification::fake();
        Setting::set('email_journeys_enabled', '1', 'email');
        $due = $this->unclaimed(['claim_invited_at' => now()->subDays(5)]);
        $tooSoon = $this->unclaimed(['claim_invited_at' => now()->subDays(2)]);
        $optedOut = $this->unclaimed(['claim_invited_at' => now()->subDays(5), 'email_opt_out_at' => now()]);

        (new SendEmailJourneys)->handle();
        (new SendEmailJourneys)->handle();

        Notification::assertSentToTimes($due, JourneyEmail::class, 1);
        Notification::assertSentTo($due, JourneyEmail::class, fn ($n) => $n->stepKey === 'claim.day5');
        Notification::assertNotSentTo([$tooSoon, $optedOut], JourneyEmail::class);
    }

    public function test_missed_steps_are_not_sent_late(): void
    {
        Notification::fake();
        Setting::set('email_journeys_enabled', '1', 'email');
        // Claimed 40 days ago: every welcome step's window has passed, and it is too soon to come back.
        $this->member(['imported' => true, 'account_claimed' => true, 'claimed_at' => now()->subDays(40), 'last_seen_at' => now()]);

        (new SendEmailJourneys)->handle();

        Notification::assertNothingSent();
    }

    public function test_profile_tip_is_skipped_for_a_complete_profile_and_paused_steps_are_skipped(): void
    {
        Notification::fake();
        Setting::set('email_journeys_enabled', '1', 'email');
        // Signed up themselves, so no day-0 welcome comes first.
        $complete = $this->member(['reviewed_at' => now()->subDays(3), 'avatar' => 'a.jpg', 'profession' => 'Engineer', 'city' => 'Lagos', 'id' => 1001]);
        $incomplete = $this->member(['reviewed_at' => now()->subDays(3), 'id' => 1003]);
        $paused = $this->unclaimed(['claim_invited_at' => now()->subDays(5)]);
        Setting::set(EmailJourneys::stepSettingKey('claim.day5'), '0', 'email');

        (new SendEmailJourneys)->handle();

        Notification::assertNotSentTo([$complete, $paused], JourneyEmail::class);
        Notification::assertSentTo($incomplete, JourneyEmail::class, fn ($n) => $n->stepKey === 'welcome.day3');
    }

    public function test_one_in_ten_members_is_held_out_of_the_welcome_tips(): void
    {
        Notification::fake();
        Setting::set('email_journeys_enabled', '1', 'email');
        $held = $this->member(['reviewed_at' => now()->subDays(3), 'id' => 1010]);

        (new SendEmailJourneys)->handle();

        Notification::assertNotSentTo($held, JourneyEmail::class);
        $this->assertNotNull(Setting::get('email_holdout_until'));
    }

    public function test_quiet_members_are_asked_back_after_sixty_days(): void
    {
        Notification::fake();
        Setting::set('email_journeys_enabled', '1', 'email');
        $quiet = $this->member(['last_seen_at' => now()->subDays(200)]);
        $active = $this->member(['last_seen_at' => now()->subDays(2)]);

        (new SendEmailJourneys)->handle();

        Notification::assertSentTo($quiet, JourneyEmail::class, fn ($n) => $n->stepKey === 'comeback.day60');
        Notification::assertNotSentTo($active, JourneyEmail::class);
    }

    public function test_a_click_is_recorded_and_only_ever_leads_back_into_the_site(): void
    {
        $member = $this->member();
        $log = EmailJourneyLog::create(['user_id' => $member->id, 'journey' => 'welcome', 'step' => 'day3', 'anchor' => now()->toDateString(), 'target_url' => '/profile', 'sent_at' => now()]);
        $evil = EmailJourneyLog::create(['user_id' => $member->id, 'journey' => 'welcome', 'step' => 'day8', 'anchor' => now()->toDateString(), 'target_url' => '//evil.example', 'sent_at' => now()]);

        $this->get(URL::signedRoute('email.click', ['log' => $log->id]))->assertRedirect('/profile');
        $this->assertNotNull($log->fresh()->clicked_at);

        $this->get(URL::signedRoute('email.click', ['log' => $evil->id]))->assertRedirect('/dashboard');
        $this->get('/email/go/'.$log->id)->assertForbidden();
    }

    // Monthly update

    public function test_monthly_update_is_sent_only_with_something_in_it(): void
    {
        Notification::fake();
        Setting::set('monthly_update_enabled', '1', 'email');
        $member = $this->member();

        (new SendMonthlyUpdate)->handle();
        Notification::assertNothingSent();

        Event::forceCreate(['title' => 'Reunion dinner', 'slug' => 'reunion-dinner', 'description' => 'x', 'start_at' => now()->addDays(10), 'location' => 'Lagos', 'status' => 'approved', 'created_by' => $member->id]);
        (new SendMonthlyUpdate)->handle();
        (new SendMonthlyUpdate)->handle();

        Notification::assertSentToTimes($member, MonthlyUpdateNotification::class, 1);
        $mail = (new MonthlyUpdateNotification(Notification::sent($member, MonthlyUpdateNotification::class)->first()->content))->toMail($member);
        $this->assertStringContainsString('Reunion dinner', implode(' ', $mail->introLines));
    }

    // Bringing classmates in

    public function test_an_invite_link_records_who_invited_the_new_member(): void
    {
        Setting::set('captcha_enabled', 'false');
        $inviter = $this->member();
        $code = $inviter->ensureInviteCode();

        $this->get('/join/'.$code)->assertRedirect(route('register', ['set' => $this->set->id]));

        $this->post('/register', [
            'name' => 'New Classmate', 'email' => 'new@example.com',
            'password' => 'Str0ng!Passw0rd#', 'password_confirmation' => 'Str0ng!Passw0rd#',
            'graduating_set_id' => $this->set->id, 'set_confirmed' => '1',
        ]);

        $this->assertSame($inviter->id, User::where('email', 'new@example.com')->value('invited_by_id'));
    }

    public function test_classmates_can_remind_an_unclaimed_member_once_a_month(): void
    {
        Notification::fake();
        $classmate = $this->member();
        $missing = $this->unclaimed();
        $otherSet = Set::firstOrCreate(['year' => 2001], ['name' => 'Set of 2001']);
        $stranger = $this->member(['graduating_set_id' => $otherSet->id]);

        $this->actingAs($stranger)->post(route('sets.remind', [$this->set, $missing]))->assertForbidden();

        $this->actingAs($classmate)->post(route('sets.remind', [$this->set, $missing]))->assertSessionHas('success');
        $this->actingAs($classmate)->post(route('sets.remind', [$this->set, $missing]))->assertSessionHas('error');

        Notification::assertSentToTimes($missing, ClassmateClaimReminder::class, 1);
    }

    public function test_a_claim_in_a_set_with_no_coordinator_alerts_super_admins(): void
    {
        Notification::fake();
        $admin = $this->member();
        $admin->assignRole('super_admin');
        $user = $this->unclaimed();
        $user->forceFill(['remember_token' => 'claim_ABC123_'.now()->timestamp])->save();

        $this->postJson('/claim-profile/verify', [
            'user_id' => $user->id, 'otp' => 'ABC123', 'graduating_set_id' => $this->set->id,
            'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!',
        ])->assertOk();

        Notification::assertSentTo($admin, SetNeedsCoordinatorNotification::class);
    }

    // Returned mail

    public function test_bounce_reports_are_read_correctly(): void
    {
        $report = fn (string $status, string $action = 'failed') => "Subject: Undelivered Mail Returned to Sender\nContent-Type: multipart/report; report-type=delivery-status; boundary=\"b\"\n\n--b\nContent-Type: message/delivery-status\n\nReporting-MTA: dns; mail.example\n\nFinal-Recipient: rfc822; Gone@Example.com\nAction: {$action}\nStatus: {$status}\n--b--\n";

        $hard = BounceParser::parse($report('5.1.1'));
        $this->assertSame('bounce', $hard['kind']);
        $this->assertSame([['email' => 'gone@example.com', 'hard' => true, 'status' => '5.1.1']], $hard['recipients']);

        $this->assertFalse(BounceParser::parse($report('5.7.1'))['recipients'][0]['hard']);
        $this->assertSame([], BounceParser::parse($report('4.4.1', 'delayed'))['recipients']);
        $this->assertSame('other', BounceParser::parse("Subject: Re: hello\n\nthanks")['kind']);

        $complaint = BounceParser::parse("Content-Type: multipart/report; report-type=feedback-report\n\nFeedback-Type: abuse\nOriginal-Rcpt-To: <someone@example.com>\n");
        $this->assertSame('complaint', $complaint['kind']);
        $this->assertSame('someone@example.com', $complaint['recipients'][0]['email']);
    }

    public function test_all_site_mail_returns_to_the_bounce_address(): void
    {
        config(['mail.bounce_address' => 'bounces@unikosa.test', 'mail.default' => 'array']);

        \Illuminate\Support\Facades\Mail::raw('hello', fn ($m) => $m->to('someone@example.com')->subject('Hi'));

        $sent = app('mailer')->getSymfonyTransport()->messages()->first();
        $this->assertSame('bounces@unikosa.test', $sent->getEnvelope()->getSender()->getAddress());
    }
}
