<?php

namespace App\Notifications\Concerns;

/**
 * A mail server that says "try later" (4xx) is retried with growing gaps
 * instead of failing after three quick attempts.
 */
trait RetriesMailDeferrals
{
    public int $tries = 5;

    public function backoff(): array
    {
        return [60, 300, 900, 1800];
    }
}
