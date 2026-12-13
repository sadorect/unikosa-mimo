<?php

namespace App\Support;

use App\Models\AlumniJob;
use App\Models\BlogPost;
use App\Models\BusinessListing;
use App\Models\Campaign;
use App\Models\Election;
use App\Models\Event;
use App\Models\Set;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * What goes in one member's monthly update. The network-wide parts are worked
 * out once a run; the set and chapter parts per member. An update with nothing
 * real in it is not sent: a seasonal theme alone is not news.
 */
class MonthlyUpdate
{
    /** Month number => the year's theme. */
    public const THEMES = [
        12 => ['Homecoming season', 'Seeing classmates over the holidays? Share your invite link with anyone not yet on the platform.', 'Share my invite link', '/dashboard#invite'],
        1 => ['A new year together', 'Start the year by finding three classmates you have lost touch with.', 'Open the directory', '/directory'],
        2 => ['Work and enterprise', 'Alumni prefer to buy from people they know. Is your business listed?', 'List my business', '/business/create'],
        3 => ['Work and enterprise', 'Hiring? Post the role for fellow alumni before you advertise it anywhere else.', 'Post a job', '/jobs/create'],
        4 => ['Work and enterprise', 'Mark yourself available for hire, so members can find you by what you do.', 'Update my profile', '/profile'],
        5 => ['The set challenge', 'Which set will be the most complete by August? Remind the classmates still missing from yours.', 'See who is missing', '/sets'],
        6 => ['The set challenge', 'Halfway through the set challenge. Remind the classmates still missing from yours.', 'See who is missing', '/sets'],
        7 => ['The set challenge', 'One month left in the set challenge.', 'See who is missing', '/sets'],
        8 => ['The set challenge', 'Last month of the set challenge: the final standings are below.', 'See who is missing', '/sets'],
        9 => ['Giving back', 'Our campaigns and the transparency report show where every contribution goes.', 'See the transparency page', '/transparency'],
        10 => ['Giving back', 'Our campaigns and the transparency report show where every contribution goes.', 'See the campaigns', '/campaigns'],
        11 => ['Giving back', 'Year-end events are being planned. Has your chapter posted one?', 'See events', '/events'],
    ];

    private const GIVING_MONTHS = [9, 10, 11];

    private const CHALLENGE_MONTHS = [5, 6, 7, 8];

    public function __construct(private ?Carbon $now = null)
    {
        $this->now ??= now();
    }

    /** The parts that are the same for everyone. */
    public function shared(): array
    {
        $since = $this->now->copy()->subDays(30);
        $month = (int) $this->now->month;

        $story = BlogPost::where('status', 'published')
            ->where('published_at', '>=', $this->now->copy()->subDays(45))
            ->latest('published_at')->first(['id', 'title', 'slug', 'excerpt']);

        return [
            'month' => $this->now->format('F'),
            'jobs' => AlumniJob::where('status', 'approved')->where('created_at', '>=', $since)->latest()->limit(3)->pluck('title')->all(),
            'jobs_count' => AlumniJob::where('status', 'approved')->where('created_at', '>=', $since)->count(),
            'businesses' => BusinessListing::where('status', 'approved')->where('created_at', '>=', $since)->latest()->limit(3)->pluck('name')->all(),
            'elections' => Election::whereIn('status', ['nominations_open', 'voting_open'])->pluck('title')->all(),
            'campaigns' => in_array($month, self::GIVING_MONTHS, true)
                ? Campaign::where('is_active', true)->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $this->now))->limit(2)->pluck('title')->all()
                : [],
            'story' => $story ? ['title' => $story->title, 'excerpt' => $story->excerpt, 'url' => '/blog/'.$story->slug] : null,
            'theme' => self::THEMES[$month] ?? null,
            'fastest_set' => $this->fastestGrowingSet($since),
            'leaders' => in_array($month, self::CHALLENGE_MONTHS, true) ? $this->leaders() : [],
        ];
    }

    /** The full content for one member, or null when there is nothing worth sending. */
    public function forMember(User $member, array $shared): ?array
    {
        $since = $this->now->copy()->subDays(30);

        $newInSet = $member->graduating_set_id
            ? User::where('graduating_set_id', $member->graduating_set_id)
                ->where('status', 'approved')
                ->where('id', '!=', $member->id)
                ->where(fn ($q) => $q->where('claimed_at', '>=', $since)
                    ->orWhere(fn ($q) => $q->where('imported', false)->where('reviewed_at', '>=', $since)))
                ->orderBy('name')->pluck('name')
            : collect();

        $events = Event::where('status', 'approved')
            ->whereBetween('start_at', [$this->now, $this->now->copy()->addDays(35)])
            ->where(fn ($q) => $q->whereNull('chapter_id')->orWhere('chapter_id', $member->chapter_id))
            ->where(fn ($q) => $q->whereNull('set_id')->orWhere('set_id', $member->graduating_set_id))
            ->orderBy('start_at')->limit(3)->get(['id', 'title', 'start_at', 'location'])
            ->map(fn (Event $e) => ['title' => $e->title, 'when' => $e->start_at->format('j M'), 'where' => $e->location, 'url' => '/events/'.$e->id])
            ->all();

        $content = $shared + [
            'first_name' => strtok((string) $member->name, ' ') ?: $member->name,
            'set_name' => $member->graduatingSet?->name ?? 'your set',
            'new_in_set' => $newInSet->take(5)->all(),
            'new_in_set_count' => $newInSet->count(),
            'events' => $events,
        ];

        $hasNews = $content['new_in_set_count'] || $events || $shared['jobs_count'] || $shared['businesses']
            || $shared['elections'] || $shared['campaigns'] || $shared['story'];

        return $hasNews ? $content : null;
    }

    /** @return array{name: string, joined: int}|null the set with most members joining in the last 30 days */
    private function fastestGrowingSet(Carbon $since): ?array
    {
        $row = User::query()
            ->where('status', 'approved')
            ->whereNotNull('graduating_set_id')
            ->where(fn ($q) => $q->where('claimed_at', '>=', $since)
                ->orWhere(fn ($q) => $q->where('imported', false)->where('reviewed_at', '>=', $since)))
            ->selectRaw('graduating_set_id, count(*) as joined')
            ->groupBy('graduating_set_id')
            ->orderByDesc('joined')
            ->first();

        return $row ? ['name' => Set::find($row->graduating_set_id)?->name ?? 'A set', 'joined' => (int) $row->joined] : null;
    }

    /** The three most complete sets of five members or more. */
    private function leaders(): array
    {
        return Set::query()->get(['id', 'name'])
            ->map(fn (Set $set) => ['name' => $set->name] + EmailJourneys::setProgress($set->id))
            ->filter(fn ($s) => $s['total'] >= 5)
            ->map(fn ($s) => $s + ['percent' => (int) round($s['joined'] / $s['total'] * 100)])
            ->sortByDesc('percent')->take(3)->values()->all();
    }
}
