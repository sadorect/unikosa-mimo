<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\Setting;
use App\Models\User;
use App\Support\Seo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoMetaTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_page_ships_share_tags_in_the_first_response(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        // Crawlers do not run JavaScript, so these must be in the raw HTML.
        $this->assertStringContainsString('property="og:image" content="'.Seo::origin().'/images/og-default.png"', $html);
        $this->assertStringContainsString('name="twitter:card" content="summary_large_image"', $html);
        $this->assertStringContainsString('property="og:title"', $html);
        $this->assertStringContainsString('<link data-inertia="canonical" rel="canonical" href="'.Seo::origin().'">', $html);
        $this->assertStringContainsString('"@type":"Organization"', $html);
        $this->assertStringContainsString('content="index, follow', $html);
    }

    public function test_share_image_is_a_real_1200_by_630_png(): void
    {
        [$w, $h, $type] = getimagesize(public_path('images/og-default.png'));

        $this->assertSame([1200, 630, IMAGETYPE_PNG], [$w, $h, $type]);
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')));
    }

    public function test_admin_can_override_the_share_image(): void
    {
        Setting::set('og_image', 'branding/custom-card.png');

        $this->assertStringEndsWith('/branding/custom-card.png', Seo::defaultImage());
        $this->assertStringStartsWith('http', Seo::defaultImage());
    }

    public function test_blog_post_uses_its_own_title_description_and_image(): void
    {
        $author = User::factory()->create(['status' => 'approved']);
        $post = BlogPost::create([
            'user_id' => $author->id, 'title' => 'Reunion Recap', 'slug' => 'reunion-recap',
            'excerpt' => 'What a weekend it was.', 'body' => 'Body', 'status' => 'published',
            'published_at' => now(), 'featured_image' => '/storage/blog/cover.jpg',
        ]);

        $html = $this->get(route('blog.show', $post->slug))->assertOk()->getContent();

        $this->assertStringContainsString('property="og:title" content="Reunion Recap ·', $html);
        $this->assertStringContainsString('content="What a weekend it was."', $html);
        $this->assertStringContainsString('property="og:image" content="'.Seo::origin().'/storage/blog/cover.jpg"', $html);
        $this->assertStringContainsString('property="og:type" content="article"', $html);
        $this->assertStringContainsString('"@type":"BlogPosting"', $html);
    }

    public function test_member_only_and_auth_pages_are_noindex(): void
    {
        $this->get('/login')->assertOk()->assertSee('content="noindex, nofollow"', false);

        $member = User::factory()->create(['status' => 'approved']);
        $this->actingAs($member)->get('/dashboard')->assertOk()->assertSee('content="noindex, nofollow"', false);
    }

    public function test_canonical_ignores_the_query_string(): void
    {
        $this->get('/blog?page=2&category=3')->assertOk()
            ->assertSee('rel="canonical" href="'.Seo::origin().'/blog"', false);
    }

    public function test_robots_txt_keeps_private_areas_out_and_names_the_sitemap(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));

        foreach (['/admin', '/api/', '/dashboard', '/directory'] as $path) {
            $this->assertStringContainsString("Disallow: {$path}", $robots);
        }
        $this->assertStringContainsString('Sitemap: https://unikosa.org/sitemap.xml', $robots);
    }

    public function test_sitemap_lists_public_pages_and_post_dates(): void
    {
        $author = User::factory()->create(['status' => 'approved']);
        BlogPost::create(['user_id' => $author->id, 'title' => 'T', 'slug' => 't-post', 'body' => 'B', 'status' => 'published', 'published_at' => now()]);

        $this->get('/sitemap.xml')->assertOk()
            ->assertSee(route('claim-profile.show'), false)
            ->assertSee(route('blog.show', 't-post'), false)
            ->assertSee('<lastmod>', false);
    }
}
