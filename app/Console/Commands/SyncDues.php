<?php

namespace App\Console\Commands;

use App\Services\DuesLedger;
use Illuminate\Console\Command;

class SyncDues extends Command
{
    protected $signature = 'dues:sync';

    protected $description = 'Bring every member\'s generated dues charges in line with the rules (new year, new approvals, set changes, rate changes).';

    public function handle(DuesLedger $ledger): int
    {
        $count = $ledger->syncAll();
        $this->info("Synced dues for {$count} members.");

        return self::SUCCESS;
    }
}
