<?php

namespace App\Support;

/** Deciding whether two written names are the same person. */
class NameMatch
{
    /**
     * Same person if every word of the shorter name is in the longer one and
     * they share at least two words. Word order is ignored (lists mix
     * "Ojo Wuraola" and "Wuraola Ojo"), as are case and punctuation.
     * With $loose, a word also matches its longer form ("Tope"/"Temitope",
     * "Kunle"/"Ayokunle", "Karim"/"Karimu"); those are only ever suggested.
     */
    public static function same(string $a, string $b, bool $loose = false): bool
    {
        $wa = self::words($a);
        $wb = self::words($b);
        [$short, $long] = count($wa) <= count($wb) ? [$wa, $wb] : [$wb, $wa];

        if (count($short) < 2) {
            return false;
        }

        foreach ($short as $word) {
            $found = false;
            foreach ($long as $other) {
                if ($word === $other || ($loose && self::shortForm($word, $other))) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }

    private static function shortForm(string $a, string $b): bool
    {
        [$s, $l] = strlen($a) <= strlen($b) ? [$a, $b] : [$b, $a];

        return strlen($s) >= 4 && (str_ends_with($l, $s) || str_starts_with($l, $s));
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $name = strtolower(preg_replace('/[^\p{L}\s]+/u', ' ', $name));

        return array_values(array_unique(array_filter(
            preg_split('/\s+/', $name),
            fn ($w) => strlen($w) > 1 && ! in_array($w, ['mr', 'mrs', 'miss', 'dr', 'prof', 'engr', 'chief', 'pastor', 'rev'], true),
        )));
    }
}
