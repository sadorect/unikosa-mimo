<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneOrphanBlogImagesTest extends TestCase
{
    use RefreshDatabase;

    private function file(string $path, int $hoursOld): void
    {
        Storage::disk('public')->put($path, 'x');
        touch(Storage::disk('public')->path($path), now()->subHours($hoursOld)->getTimestamp());
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['filesystems.media_disk' => 'public']);
    }

    public function test_unused_old_pictures_go_and_everything_else_stays(): void
    {
        $author = User::factory()->create();
        $this->file('blog/inline/used-in-body.png', 100);
        $this->file('blog/featured-used.jpg', 100);
        $this->file('blog/inline/used-by-deleted-post.webp', 100);
        $this->file('blog/inline/orphan.png', 100);
        $this->file('blog/orphan-featured.jpg', 100);
        $this->file('blog/inline/fresh-upload.png', 1);
        $this->file('blog/readme.txt', 100);

        BlogPost::create(['user_id' => $author->id, 'title' => 'One', 'slug' => 'one', 'status' => 'draft',
            'body' => '<p>Hi <img src="'.url('/storage/blog/inline/used-in-body.png').'"></p>',
            'featured_image' => url('/storage/blog/featured-used.jpg')]);
        BlogPost::create(['user_id' => $author->id, 'title' => 'Two', 'slug' => 'two', 'status' => 'published',
            'body' => '<p><img src="'.url('/storage/blog/inline/used-by-deleted-post.webp').'"></p>'])->delete();

        $this->artisan('blog:prune-orphan-images')->assertSuccessful();

        $disk = Storage::disk('public');
        $this->assertFalse($disk->exists('blog/inline/orphan.png'));
        $this->assertFalse($disk->exists('blog/orphan-featured.jpg'));
        foreach (['blog/inline/used-in-body.png', 'blog/featured-used.jpg', 'blog/inline/used-by-deleted-post.webp', 'blog/inline/fresh-upload.png', 'blog/readme.txt'] as $kept) {
            $this->assertTrue($disk->exists($kept), "{$kept} should stay");
        }
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $this->file('blog/inline/orphan.png', 100);

        $this->artisan('blog:prune-orphan-images --dry-run')->expectsOutputToContain('would delete blog/inline/orphan.png')->assertSuccessful();

        $this->assertTrue(Storage::disk('public')->exists('blog/inline/orphan.png'));
    }

    public function test_it_is_scheduled_daily(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => $e->description === 'prune-orphan-blog-images');

        $this->assertNotNull($event);
        $this->assertSame('50 3 * * *', $event->expression);
    }
}
