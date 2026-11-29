<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Finding members, for the directory, the mobile API and the site search.
 *
 * Two rules hold everywhere in here:
 *
 *  - A field its owner has hidden is treated as empty, both for matching and
 *    for ordering. Otherwise a hidden detail can be read back by searching for
 *    it and seeing who turns up.
 *  - Words match from their start, after common endings are dropped, so that
 *    "photographer", "photography" and "photo" find one another.
 *
 * Written in plain SQL that PostgreSQL (live) and SQLite (tests) both run.
 */
class MemberSearch
{
    private const MAX_WORDS = 6;

    private const FILLER = [
        'a', 'an', 'and', 'any', 'are', 'at', 'can', 'do', 'find', 'for', 'from', 'in', 'is', 'looking',
        'me', 'my', 'need', 'of', 'on', 'or', 'our', 'some', 'somebody', 'someone', 'the', 'to', 'we', 'who', 'with',
    ];

    /** Longest first, so "planners" loses "ers" rather than only "s". */
    private const ENDINGS = ['ments', 'ancy', 'ants', 'ings', 'ists', 'ians', 'ment', 'ant', 'ing', 'ist', 'ian', 'ers', 'ors', 'ies', 'er', 'or', 's', 'y'];

    private const SEPARATORS = [',', '.', '-', '/', '\\', '"', '[', ']', '(', ')', '&', ';', ':', '|', '+', '_', "'", "\n", "\r", "\t"];

    /** A matching word counts for more in some places than others. */
    private const WEIGHTS = ['service' => 8, 'profession' => 4, 'skills' => 4, 'name' => 3, 'bio' => 1, 'city' => 1, 'country' => 1];

    /**
     * @param  array<string, mixed>  $filters  search, set_id, chapter_id, place, service, for_hire, profession, country
     */
    public static function apply(Builder $query, array $filters): Builder
    {
        $text = fn (string $key) => is_string($filters[$key] ?? null) ? trim($filters[$key]) : '';

        foreach (['set_id' => 'graduating_set_id', 'chapter_id' => 'chapter_id'] as $key => $column) {
            $id = $filters[$key] ?? null;

            if (is_scalar($id) && ctype_digit((string) $id)) {
                $query->where("users.{$column}", (int) $id);
            }
        }

        if (($service = $text('service')) !== '') {
            $query->whereHas('serviceListing', fn (Builder $listing) => $listing->live()->whereJsonContains('categories', $service));
        } elseif (filter_var($filters['for_hire'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereHas('serviceListing', fn (Builder $listing) => $listing->live());
        }

        if (($place = $text('place')) !== '') {
            self::requireEveryWord($query, self::words($place), [
                self::visible('users.city', 'show_location'),
                self::visible('users.country', 'show_location'),
                self::listing('areas'),
            ]);
        }

        if (($profession = $text('profession')) !== '') {
            self::requireEveryWord($query, self::roots($profession), [self::visible('users.profession', 'show_profession')]);
        }

        if (($country = $text('country')) !== '') {
            $query->whereRaw('LOWER('.self::visible('users.country', 'show_location').') = ?', [mb_strtolower($country)]);
        }

        if (($search = $text('search')) !== '') {
            self::requireEveryWord($query, self::roots($search), array_values(self::searchable()));
        }

        return $query;
    }

    /** Best matches first. Call after apply(), with the same search text. */
    public static function orderByRelevance(Builder $query, string $search): Builder
    {
        $parts = [];
        $bindings = [];

        foreach (self::roots($search) as $word) {
            foreach (self::searchable() as $field => $expression) {
                [$sql, $values] = self::matches($expression, $word);
                $parts[] = "CASE WHEN {$sql} THEN ".self::WEIGHTS[$field].' ELSE 0 END';
                array_push($bindings, ...$values);
            }
        }

        return $parts === [] ? $query : $query->orderByRaw('('.implode(' + ', $parts).') DESC', $bindings);
    }

    /** @return array<int, string> */
    public static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $meaningful = array_diff($words, self::FILLER);

        return array_slice(array_values(array_unique($meaningful ?: $words)), 0, self::MAX_WORDS);
    }

    /** @return array<int, string> */
    public static function roots(string $text): array
    {
        return array_values(array_unique(array_map(self::root(...), self::words($text))));
    }

    public static function root(string $word): string
    {
        if (mb_strlen($word) < 6) {
            // "events" still has to find "event"; shorter words are left alone.
            return mb_strlen($word) === 5 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss')
                ? mb_substr($word, 0, 4)
                : $word;
        }

        foreach (self::ENDINGS as $ending) {
            if (! str_ends_with($word, $ending)) {
                continue;
            }

            $stem = mb_substr($word, 0, -mb_strlen($ending));

            // "plann" from "planner" is "plan". Doubles like "sell" are real.
            if (in_array($ending, ['er', 'ers', 'ing', 'ings'], true) && preg_match('/([bdgmnprt])\1$/', $stem)) {
                return mb_substr($stem, 0, -1);
            }

            if (mb_strlen($stem) >= 4) {
                return $stem;
            }
        }

        return $word;
    }

    private static function searchable(): array
    {
        return [
            'service' => self::listing('search_text'),
            'profession' => self::visible('users.profession', 'show_profession'),
            'skills' => self::visible('CAST(users.skills AS TEXT)', 'show_skills'),
            'name' => 'users.name',
            'bio' => self::visible('users.bio', 'show_profession'),
            'city' => self::visible('users.city', 'show_location'),
            'country' => self::visible('users.country', 'show_location'),
        ];
    }

    /** The column, or nothing at all if its owner has switched it off. */
    private static function visible(string $column, string $switch): string
    {
        return "CASE WHEN EXISTS (SELECT 1 FROM profile_privacy WHERE profile_privacy.user_id = users.id AND profile_privacy.{$switch} IS FALSE) THEN '' ELSE COALESCE({$column}, '') END";
    }

    /** A column of the member's hire listing, only while it is showing. */
    private static function listing(string $column): string
    {
        return "COALESCE((SELECT service_listings.{$column} FROM service_listings WHERE service_listings.user_id = users.id AND service_listings.is_active IS TRUE AND service_listings.removed_at IS NULL), '')";
    }

    private static function requireEveryWord(Builder $query, array $words, array $expressions): void
    {
        // Something was typed but there is no word in it, so nothing matches it.
        if ($words === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        foreach ($words as $word) {
            $query->where(function (Builder $any) use ($word, $expressions) {
                foreach ($expressions as $expression) {
                    $any->orWhereRaw(...self::matches($expression, $word));
                }
            });
        }
    }

    /**
     * True when a word in the expression starts with $word. One or two letters
     * ("dj", "pr") must be the whole word, or they would match half the site.
     * $word holds only letters and digits, so it needs no LIKE escaping.
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private static function matches(string $expression, string $word): array
    {
        $sql = "LOWER({$expression})";

        foreach (self::SEPARATORS as $ignored) {
            $sql = "REPLACE({$sql}, ?, ' ')";
        }

        $pattern = mb_strlen($word) <= 2 ? "% {$word} %" : "% {$word}%";

        return ["(' ' || {$sql} || ' ') LIKE ?", [...self::SEPARATORS, $pattern]];
    }
}
