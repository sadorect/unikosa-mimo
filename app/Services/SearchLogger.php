<?php

namespace App\Services;

use App\Models\SearchLog;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Throwable;

/**
 * Records who searched for what, without a row per keystroke.
 *
 * The directory searches while you type, so within a short window:
 * adding to the same search rewrites its row ("pho" becomes "photographer"),
 * deleting characters and repeating it add nothing, and later result pages
 * are not new searches.
 */
class SearchLogger
{
    private const TYPING_WINDOW_SECONDS = 30;

    public static function record(Request $request, string $source, mixed $term, array $filters, int $results): void
    {
        // A failure to log must never break the search itself.
        try {
            self::write($request, $source, $term, $filters, $results);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Each box is unchanged, or has had characters added to what was in it. */
    private static function grewFrom(array $before, array $after): bool
    {
        foreach ($before as $i => $old) {
            if ($old !== $after[$i] && ($old === '' || ! str_starts_with($after[$i], $old))) {
                return false;
            }
        }

        return true;
    }

    private static function write(Request $request, string $source, mixed $term, array $filters, int $results): void
    {
        if ((int) $request->query('page', 1) > 1) {
            return;
        }

        $term = is_string($term) ? Str::limit(Str::squish($term), 200, '') : '';
        $term = $term === '' ? null : $term;

        $filters = collect($filters)
            ->filter(fn ($value) => is_scalar($value) && (string) $value !== '' && $value !== false && $value !== '0')
            ->map(fn ($value) => Str::limit((string) $value, 100, ''))
            ->sortKeys()
            ->all();

        // Just opening a page is not a search.
        if ($term === null && $filters === []) {
            return;
        }

        $userId = $request->user()?->getKey();
        $actor = [
            'user_id' => $userId,
            'impersonator_id' => $userId && $request->hasSession() ? app(Impersonation::class)->impersonator()?->getKey() : null,
            'ip_address' => $userId ? null : $request->ip(),
        ];

        $previous = SearchLog::query()
            ->where('source', $source)
            ->where($actor)
            ->where('searched_at', '>=', now()->subSeconds(self::TYPING_WINDOW_SECONDS))
            ->orderByDesc('searched_at')
            ->orderByDesc('id')
            ->first();

        if ($previous) {
            // The two things that are typed: the search box and the place box.
            $typed = fn (?string $words, array $with) => [mb_strtolower((string) $words), mb_strtolower($with['place'] ?? '')];
            $before = $typed($previous->term, $previous->filters ?? []);
            $now = $typed($term, $filters);
            $sameChoices = Arr::except($previous->filters ?? [], 'place') == Arr::except($filters, 'place');

            if ($sameChoices && self::grewFrom($before, $now)) {
                $previous->update(['term' => $term, 'filters' => $filters ?: null, 'results_count' => $results, 'searched_at' => now()]);

                return;
            }

            // Deleting characters on the way to something else.
            if ($sameChoices && self::grewFrom($now, $before)) {
                return;
            }
        }

        SearchLog::create($actor + [
            'source' => $source,
            'term' => $term,
            'filters' => $filters ?: null,
            'results_count' => max(0, $results),
            'searched_at' => now(),
        ]);
    }
}
