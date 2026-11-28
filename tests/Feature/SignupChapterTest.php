<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Set;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SignupChapterTest extends TestCase
{
    use RefreshDatabase;

    private Set $set;

    private Chapter $chapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Setting::set('captcha_enabled', 'false');
        Notification::fake();
        Mail::fake();
        $this->set = Set::factory()->create();
        $this->chapter = Chapter::create(['name' => 'Lagos', 'country' => 'Nigeria']);
    }

    private function details(array $extra = []): array
    {
        return $extra + [
            'name' => 'New Person', 'email' => 'new@example.com', 'graduating_set_id' => $this->set->id,
            'password' => 'a-Long-passw0rd!', 'password_confirmation' => 'a-Long-passw0rd!',
        ];
    }

    public function test_the_form_offers_chapters(): void
    {
        $this->get('/register')->assertInertia(fn ($page) => $page->where('chapters.0.name', 'Lagos'));
    }

    public function test_web_and_api_signup_save_the_chosen_chapter(): void
    {
        $this->post('/register', $this->details(['chapter_id' => $this->chapter->id]))->assertSessionHasNoErrors();
        auth()->logout();
        $this->postJson('/api/v1/register', $this->details(['email' => 'api@example.com', 'chapter_id' => $this->chapter->id]))->assertCreated();

        foreach (['new@example.com', 'api@example.com'] as $email) {
            $user = User::where('email', $email)->first();
            $this->assertSame($this->chapter->id, $user->chapter_id);
            $this->assertSame('pending', $user->status);
        }
    }

    public function test_the_chapter_is_optional(): void
    {
        $this->post('/register', $this->details(['chapter_id' => '']))->assertSessionHasNoErrors();
        auth()->logout();
        $this->postJson('/api/v1/register', $this->details(['email' => 'api@example.com']))->assertCreated();

        $this->assertSame(2, User::whereNull('chapter_id')->whereIn('email', ['new@example.com', 'api@example.com'])->count());
    }

    public function test_missing_and_deleted_chapters_are_refused(): void
    {
        $deleted = Chapter::create(['name' => 'Gone', 'country' => 'X']);
        $deleted->delete();

        foreach ([999, $deleted->id] as $bad) {
            $this->post('/register', $this->details(['chapter_id' => $bad]))->assertSessionHasErrors('chapter_id');
            $this->postJson('/api/v1/register', $this->details(['chapter_id' => $bad]))->assertJsonValidationErrors('chapter_id');
        }
    }
}
