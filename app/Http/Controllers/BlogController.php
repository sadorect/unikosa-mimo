<?php

namespace App\Http\Controllers;

use App\Models\BlogPost;
use App\Models\BlogCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class BlogController extends Controller
{
    public function index(Request $request)
    {
        $query = BlogPost::with(['author:id,name,avatar', 'categories'])
            ->where('status', 'published')
            ->latest('published_at');

        if ($categoryId = $request->input('category')) {
            $query->whereHas('categories', fn ($q) => $q->where('blog_categories.id', $categoryId));
        }

        return Inertia::render('Blog/Index', [
            'posts' => $query->paginate(10),
            'categories' => BlogCategory::withCount('posts')->orderBy('name')->get(),
            'activeCategory' => $categoryId,
        ]);
    }

    public function show(BlogPost $post)
    {
        $viewer = auth()->user();
        abort_unless(
            $post->status === 'published'
                || ($viewer && ($post->user_id === $viewer->id || $viewer->canAny(['manage blog', 'moderate content']))),
            404
        );

        $post->load(['author:id,name,avatar', 'categories']);

        $seen = session()->get('viewed_blog_posts', []);
        if (! in_array($post->id, $seen, true)) {
            $post->increment('views_count');
            session()->put('viewed_blog_posts', [...$seen, $post->id]);
        }

        // An unpublished preview has no date, so it has no neighbours.
        $prev = $post->published_at === null ? null : BlogPost::where('status', 'published')
            ->where('published_at', '<', $post->published_at)
            ->orderByDesc('published_at')
            ->first(['id', 'title', 'slug']);

        $next = $post->published_at === null ? null : BlogPost::where('status', 'published')
            ->where('published_at', '>', $post->published_at)
            ->orderBy('published_at')
            ->first(['id', 'title', 'slug']);

        return Inertia::render('Blog/Show', [
            'post' => $post,
            'prev' => $prev,
            'next' => $next,
        ]);
    }

    public function create()
    {
        return Inertia::render('Blog/Create', [
            'categories' => BlogCategory::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'excerpt' => 'nullable|string|max:500',
            'body' => 'required|string',
            'featured_image' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:5120',
            'categories' => 'nullable|array',
            'categories.*' => 'exists:blog_categories,id',
        ]);

        if ($request->hasFile('featured_image')) {
            $disk = config('filesystems.media_disk');
            $validated['featured_image'] = Storage::disk($disk)->url($request->file('featured_image')->store('blog', $disk));
        } else {
            unset($validated['featured_image']);
        }

        $validated['body'] = $this->memberBody($validated['body']);
        $validated['slug'] = Str::slug($validated['title']);
        $validated['user_id'] = $request->user()->id;
        $validated['status'] = 'pending';

        $categories = $validated['categories'] ?? [];
        unset($validated['categories']);

        $post = BlogPost::create($validated);

        if (!empty($categories)) {
            $post->categories()->sync($categories);
        }

        return redirect()->route('blog.index')->with('success', 'Blog post submitted for review.');
    }

    /** Upload one picture for use inside a post body; returns its URL. */
    public function image(Request $request)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpg,jpeg,png,webp,gif|max:5120',
        ]);

        $disk = config('filesystems.media_disk');
        $path = $request->file('image')->store('blog/inline', $disk);

        return response()->json(['url' => Storage::disk($disk)->url($path)]);
    }

    /**
     * Members write plain text with ![alt](url) markers where pictures go.
     * Turn that into paragraphs and <img> tags; the model's sanitizer then
     * drops any image that is not one of this site's own uploads. A body that
     * already contains HTML blocks is left to the sanitizer untouched.
     */
    private function memberBody(string $text): string
    {
        if (preg_match('/<\s*(p|div|ul|ol|h[1-4]|blockquote|figure)\b/i', $text)) {
            return $text;
        }

        $html = [];
        foreach (preg_split('/\R{2,}/', trim($text)) as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }
            $escaped = nl2br(e($block), false);
            $escaped = preg_replace_callback(
                '/!\[([^\]]*)\]\(([^)\s]+)\)/',
                fn ($m) => '<img src="'.$m[2].'" alt="'.$m[1].'">',
                $escaped
            );
            $html[] = str_starts_with($escaped, '<img') && substr_count($escaped, '<img') === 1 && ! preg_match('/>\s*\S/', substr($escaped, strpos($escaped, '>') + 1))
                ? '<figure>'.$escaped.'</figure>'
                : '<p>'.$escaped.'</p>';
        }

        return implode("\n", $html);
    }
}
