<?php

namespace App\Jobs;

use App\Models\BlogPost;
use App\Models\Set;
use App\Models\User;
use App\Notifications\BlogDigestNotification;
use App\Support\MemberMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendBlogDigest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct(public ?int $setId = null) {}

    public function handle(): void
    {
        // The monthly update carries the blog once it is switched on.
        if (\App\Models\Setting::get('monthly_update_enabled') === '1') {
            return;
        }

        $weekAgo = now()->subWeek();

        $posts = BlogPost::where('status', 'published')
            ->where('published_at', '>=', $weekAgo)
            ->with('author')
            ->latest('published_at')
            ->get();

        if ($posts->isEmpty()) return;

        $subscriberQuery = MemberMail::activeRecipients();

        if ($this->setId) {
            $subscriberQuery->where('graduating_set_id', $this->setId);
        }

        $i = 0;
        $subscriberQuery->with('profilePrivacy')->each(function (User $subscriber) use ($posts, &$i) {
            if (MemberMail::canReceive($subscriber, 'digest')) {
                $subscriber->notify((new BlogDigestNotification($posts))->delay(MemberMail::pace($i++)));
            }
        });
    }

    public static function dispatchForAllSets(): void
    {
        Set::each(fn (Set $set) => static::dispatch($set->id));
    }
}
