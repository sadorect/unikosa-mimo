<?php

namespace App\Console\Commands;

use App\Services\BadgeAwards;
use Illuminate\Console\Command;

class SyncBadges extends Command
{
    protected $signature = 'badges:sync {--silent : Award without notifying anyone}';

    protected $description = 'Award recruiter badges every inviter has earned and does not hold yet';

    public function handle(BadgeAwards $awards): int
    {
        $awarded = $awards->syncAll(notify: ! $this->option('silent'));

        foreach ($awarded as $userId => $keys) {
            $this->line("user {$userId}: ".implode(', ', $keys));
        }

        $this->info(count($awarded).' member(s) awarded new badges.');

        return self::SUCCESS;
    }
}
