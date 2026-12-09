<?php

namespace App\Console\Commands;

use App\Support\AlumniRegistrationImport;
use Illuminate\Console\Command;

class ImportAlumniRegistrations extends Command
{
    protected $signature = 'members:import-registrations
        {file : The registration form export (.xlsx or .csv)}
        {--commit : Write to the database. Without it nothing is changed.}
        {--report= : Where to write the per-row CSV report}';

    protected $description = 'Import alumni registration form responses as approved, unclaimed members (dry run unless --commit)';

    public function handle(): int
    {
        $file = $this->argument('file');
        if (! is_readable($file)) {
            $this->error("Cannot read {$file}");

            return self::FAILURE;
        }

        $import = (new AlumniRegistrationImport($file))->plan();

        $flagged = count(array_filter($import->people, fn ($p) => $p['flags'] !== []));
        $this->info($this->option('commit') ? 'IMPORTING' : 'DRY RUN: nothing will be written');
        $this->line("Responses read:     {$import->responses}");
        $this->line('Members to create:  ' . count($import->people));
        $this->line('Rows skipped:       ' . count($import->skipped));
        $this->line("With something to check: {$flagged} (see the report)");

        $reasons = [];
        foreach ($import->skipped as $s) {
            $reasons[$s['reason']] = ($reasons[$s['reason']] ?? 0) + 1;
        }
        foreach ($reasons as $reason => $n) {
            $this->line("  skipped, {$reason}: {$n}");
        }

        $this->newLine();
        $this->table(['Chapter', 'Members'], collect($import->chapterCounts())->map(fn ($n, $name) => [$name, $n])->values());

        $report = $this->option('report') ?: storage_path('app/imports/registration-import-' . now()->format('Ymd-His') . '.csv');
        if (! is_dir(dirname($report))) {
            mkdir(dirname($report), 0770, true);
        }
        $old = umask(0007);
        $import->writeReport($report);
        umask($old);
        $this->line("Report: {$report}");

        if (! $this->option('commit')) {
            return self::SUCCESS;
        }

        $result = $import->commit();
        $this->info("Created {$result['members']} members.");
        if ($result['chapters']) {
            $this->info('New chapters: ' . implode(', ', $result['chapters']));
        }

        return self::SUCCESS;
    }
}
