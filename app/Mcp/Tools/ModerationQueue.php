<?php

namespace App\Mcp\Tools;

use App\Models\AlumniJob;
use App\Models\BlogPost;
use App\Models\BusinessListing;
use App\Models\Event;
use App\Models\ForumPost;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Everything waiting for a moderator, limited to the areas you moderate: blog posts, forum posts, events, business listings and job posts with status pending. Decisions are still made in the admin panel.')]
class ModerationQueue extends UnikosaTool
{
    /** area => [permissions, model, title column] */
    private function areas(): array
    {
        return [
            'blog_posts' => [['manage blog', 'moderate content'], BlogPost::class, 'title'],
            'forum_posts' => [['manage forum', 'moderate content'], ForumPost::class, 'title'],
            'events' => [['manage events', 'moderate events'], Event::class, 'title'],
            'business_listings' => [['manage business listings'], BusinessListing::class, 'name'],
            'jobs' => [['manage jobs'], AlumniJob::class, 'title'],
        ];
    }

    protected function allowed(User $user): bool
    {
        foreach ($this->areas() as [$permissions]) {
            if ($user->hasAnyPermission($permissions)) {
                return true;
            }
        }

        return false;
    }

    protected function run(Request $request, User $user): Response
    {
        $queue = [];

        foreach ($this->areas() as $area => [$permissions, $model, $title]) {
            if (! $user->hasAnyPermission($permissions)) {
                continue;
            }

            $owner = $model === Event::class ? 'created_by' : 'user_id';
            $items = $model::query()->where('status', 'pending')->oldest()->limit(50)->get();
            $names = User::whereIn('id', $items->pluck($owner)->filter())->pluck('name', 'id');

            $queue[$area] = [
                'pending' => $model::where('status', 'pending')->count(),
                'items' => $items->map(fn ($i) => [
                    'id' => $i->id,
                    'title' => $i->{$title},
                    'by' => $names[$i->{$owner}] ?? null,
                    'submitted' => $i->created_at?->toIso8601String(),
                ])->values(),
            ];
        }

        return $this->json(['queue' => $queue]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
