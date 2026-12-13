<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Notifications\JourneyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailLogoTest extends TestCase
{
    use RefreshDatabase;

    public function test_emails_carry_the_site_logo_above_the_site_name(): void
    {
        Setting::set('site_name', 'UNIKOSA');
        Setting::set('logo_path', 'branding/crest.jpeg');
        $member = User::factory()->create(['status' => 'approved']);

        $html = (string) (new JourneyEmail('welcome.day3'))->toMail($member)->render();

        $this->assertMatchesRegularExpression('#<img src="[^"]*branding/crest\.jpeg" alt="UNIKOSA"#', $html);
        $this->assertStringContainsString('UNIKOSA</span>', $html);
    }

    public function test_without_a_logo_the_name_alone_is_shown(): void
    {
        Setting::set('site_name', 'UNIKOSA');
        $member = User::factory()->create(['status' => 'approved']);

        $html = (string) (new JourneyEmail('welcome.day3'))->toMail($member)->render();

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('UNIKOSA</span>', $html);
    }

    public function test_a_template_that_greets_is_not_preceded_by_a_second_greeting(): void
    {
        $member = User::factory()->create(['status' => 'approved', 'name' => 'Ada Okafor']);

        $mail = (new JourneyEmail('welcome.day3'))->toMail($member);

        $this->assertSame('Hello Ada,', $mail->greeting);
        $this->assertStringNotContainsString('Hello', $mail->introLines[0]);

        $welcome = (new JourneyEmail('welcome.day0'))->toMail($member);
        $this->assertSame('Hello Ada,', $welcome->greeting);
    }
}
