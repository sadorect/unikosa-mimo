<?php

namespace Tests\Feature;

use App\Filament\Resources\BlogPostResource\Pages\CreateBlogPost;
use App\Models\BlogPost;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BlogImageUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.media_disk'));
    }

    private function submitPost(array $extra = [])
    {
        $member = User::factory()->create(['status' => 'approved']);

        return $this->actingAs($member)->post(route('blog.store'), array_merge([
            'title' => 'My Story', 'excerpt' => 'Short', 'body' => 'Long body',
        ], $extra));
    }

    public function test_member_can_attach_a_featured_image(): void
    {
        $this->submitPost(['featured_image' => UploadedFile::fake()->image('cover.jpg', 1200, 630)])
            ->assertSessionHasNoErrors()->assertRedirect(route('blog.index'));

        $post = BlogPost::where('title', 'My Story')->firstOrFail();
        $this->assertSame('pending', $post->status);
        $this->assertStringContainsString('/blog/', $post->featured_image);
        Storage::disk(config('filesystems.media_disk'))->assertExists('blog/'.basename($post->featured_image));
    }

    public function test_image_is_optional(): void
    {
        $this->submitPost()->assertSessionHasNoErrors();

        $this->assertNull(BlogPost::where('title', 'My Story')->firstOrFail()->featured_image);
    }

    public function test_non_images_and_svg_are_rejected(): void
    {
        $this->submitPost(['featured_image' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php')])
            ->assertSessionHasErrors('featured_image');
        $this->submitPost(['featured_image' => UploadedFile::fake()->create('x.svg', 5, 'image/svg+xml')])
            ->assertSessionHasErrors('featured_image');
        $this->submitPost(['featured_image' => UploadedFile::fake()->image('huge.jpg')->size(6000)])
            ->assertSessionHasErrors('featured_image');

        $this->assertSame(0, BlogPost::count());
    }

    public function test_admin_form_uploads_and_stores_a_url(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create(['status' => 'approved']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        Livewire::test(CreateBlogPost::class)
            ->fillForm([
                'title' => 'Admin Post', 'body' => '<p>Body</p>', 'status' => 'draft',
                'featured_image' => UploadedFile::fake()->image('cover.png', 1200, 630),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = BlogPost::where('title', 'Admin Post')->firstOrFail();
        $this->assertStringContainsString('/blog/', (string) $post->featured_image);
    }

    public function test_member_can_upload_pictures_for_the_body(): void
    {
        $member = User::factory()->create(['status' => 'approved']);

        $res = $this->actingAs($member)->postJson(route('blog.images'), ['image' => UploadedFile::fake()->image('one.png')])
            ->assertOk();

        $this->assertStringContainsString('/blog/inline/', $res->json('url'));
        Storage::disk(config('filesystems.media_disk'))->assertExists('blog/inline/'.basename($res->json('url')));
    }

    public function test_body_image_upload_rejects_non_images_and_guests(): void
    {
        $member = User::factory()->create(['status' => 'approved']);

        $this->actingAs($member)->postJson(route('blog.images'), ['image' => UploadedFile::fake()->create('a.php', 5, 'application/x-php')])
            ->assertStatus(422);
        auth()->logout();
        $this->postJson(route('blog.images'), ['image' => UploadedFile::fake()->image('x.png')])->assertStatus(401);
    }

    public function test_post_with_several_pictures_keeps_them_in_order(): void
    {
        $a = Storage::disk(config('filesystems.media_disk'))->url('blog/inline/a.jpg');
        $b = Storage::disk(config('filesystems.media_disk'))->url('blog/inline/b.jpg');

        $this->submitPost(['body' => "First paragraph.\n\n![one]({$a})\n\nMiddle text with\na line break.\n\n![two]({$b})\n\nThe end."])
            ->assertSessionHasNoErrors();

        $body = BlogPost::where('title', 'My Story')->firstOrFail()->body;
        $this->assertSame(2, substr_count($body, '<img'));
        $this->assertLessThan(strpos($body, 'b.jpg'), strpos($body, 'a.jpg'));
        $this->assertStringContainsString('<p>First paragraph.</p>', $body);
        $this->assertStringContainsString('line break', $body);
        $this->assertStringContainsString('<br>', $body);
        $this->assertStringNotContainsString('![', $body);
    }

    public function test_foreign_and_unsafe_images_are_dropped_from_a_body(): void
    {
        $this->submitPost(['body' => "Hi\n\n![x](https://evil.example/pixel.gif)\n\n![y](//evil.example/a.png)\n\n![z](javascript:alert(1))\n\n<b>kept text</b>"])
            ->assertSessionHasNoErrors();

        $body = BlogPost::where('title', 'My Story')->firstOrFail()->body;
        $this->assertStringNotContainsString('<img', $body);
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringNotContainsString('javascript', $body);
    }

    public function test_sanitizer_keeps_own_images_in_admin_html_and_strips_the_rest(): void
    {
        $html = '<figure><img src="/storage/blog/inline/x.jpg" alt="ok" onerror="x()" width="10" height="abc"></figure>'
            .'<img src="https://tracker.example/p.gif"><img src="data:image/png;base64,AAAA">';
        $clean = \App\Support\HtmlSanitizer::clean($html);

        $this->assertStringContainsString('src="/storage/blog/inline/x.jpg"', $clean);
        $this->assertStringContainsString('width="10"', $clean);
        $this->assertStringNotContainsString('height', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertSame(1, substr_count($clean, '<img'));
    }

    public function test_published_post_shows_its_body_pictures(): void
    {
        $author = User::factory()->create(['status' => 'approved']);
        BlogPost::create(['user_id' => $author->id, 'title' => 'Pics', 'slug' => 'pics', 'status' => 'published', 'published_at' => now(),
            'body' => '<p>Text</p><figure><img src="/storage/blog/inline/p1.jpg"></figure><figure><img src="/storage/blog/inline/p2.jpg"></figure>']);

        $body = $this->get(route('blog.show', 'pics'))->assertOk()->viewData('page')['props']['post']['body'];

        $this->assertStringContainsString('/storage/blog/inline/p1.jpg', $body);
        $this->assertStringContainsString('/storage/blog/inline/p2.jpg', $body);
    }

    public function test_write_a_post_page_is_reachable(): void
    {
        $this->get('/blog/create')->assertRedirect('/login');

        $member = User::factory()->create(['status' => 'approved']);
        $this->actingAs($member)->get('/blog/create')->assertOk();
    }
}
