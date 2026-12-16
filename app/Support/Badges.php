<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Every badge a member can earn. Defined here, not in the database, so the
 * wording and thresholds ship with the code and tests can rely on them.
 *
 * Recruiter badges count invitees who were APPROVED, so a pending or rejected
 * sign-up never counts and a burst of fake sign-ups earns nothing.
 */
class Badges
{
    public const FAMILY_RECRUITER = 'recruiter';

    /** key => definition. Recruiter tiers in rising order. */
    public const ALL = [
        'recruiter_connector' => [
            'family' => self::FAMILY_RECRUITER,
            'name' => 'Connector',
            'icon' => '🤝',
            'threshold' => 1,
            'description' => 'Brought their first classmate onto the platform.',
        ],
        'recruiter_recruiter' => [
            'family' => self::FAMILY_RECRUITER,
            'name' => 'Recruiter',
            'icon' => '📣',
            'threshold' => 5,
            'description' => 'Brought 5 classmates onto the platform.',
        ],
        'recruiter_champion' => [
            'family' => self::FAMILY_RECRUITER,
            'name' => 'Champion',
            'icon' => '🏆',
            'threshold' => 10,
            'description' => 'Brought 10 classmates onto the platform.',
        ],
        'recruiter_ambassador' => [
            'family' => self::FAMILY_RECRUITER,
            'name' => 'Ambassador',
            'icon' => '🌟',
            'threshold' => 25,
            'description' => 'Brought 25 classmates onto the platform.',
        ],
    ];

    public static function find(string $key): ?array
    {
        return isset(self::ALL[$key]) ? ['key' => $key] + self::ALL[$key] : null;
    }

    /** @return Collection<int, array> recruiter tiers, lowest first */
    public static function recruiterTiers(): Collection
    {
        return collect(self::ALL)
            ->filter(fn ($b) => $b['family'] === self::FAMILY_RECRUITER)
            ->map(fn ($b, $key) => ['key' => $key] + $b)
            ->sortBy('threshold')
            ->values();
    }

    /** The highest recruiter tier reached by this many approved invitees, or null. */
    public static function recruiterTierFor(int $approved): ?array
    {
        return self::recruiterTiers()->filter(fn ($t) => $approved >= $t['threshold'])->last();
    }

    /** The next recruiter tier to aim for, or null at the top. */
    public static function nextRecruiterTier(int $approved): ?array
    {
        return self::recruiterTiers()->first(fn ($t) => $approved < $t['threshold']);
    }

    /**
     * What to show for a set of held badge keys: within a family only the
     * highest tier, since the lower ones are implied.
     *
     * @param  iterable<string>  $keys
     * @return array<int, array{key: string, name: string, icon: string, description: string}>
     */
    public static function display(iterable $keys): array
    {
        $held = collect($keys)->map(fn ($k) => self::find($k))->filter();

        return $held->groupBy('family')
            ->map(fn (Collection $family) => $family->sortBy('threshold')->last())
            ->values()
            ->map(fn ($b) => ['key' => $b['key'], 'name' => $b['name'], 'icon' => $b['icon'], 'description' => $b['description']])
            ->all();
    }
}
