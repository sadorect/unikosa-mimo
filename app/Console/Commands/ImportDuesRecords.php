<?php

namespace App\Console\Commands;

use App\Models\DuesOpeningRecord;
use App\Models\User;
use App\Services\DuesLedger;
use App\Support\NameMatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the association's 2022/23 dues list (CSV: set_year,sn,name,amount_due,note,
 * amounts in naira, 0 = paid, negative = credit) and links each name to a member
 * of the same set when exactly one member matches. Everything else is left for
 * a person to link in the admin (Finance > Dues records); a close but not exact
 * name ("Tope" for "Temitope") is saved as a suggestion to confirm there.
 *
 * Safe to re-run: rows are keyed by set and serial number, and a row that is
 * already linked is never re-linked.
 */
class ImportDuesRecords extends Command
{
    protected $signature = 'dues:import-records {file : CSV of the dues list} {--dry-run : Report the matches without saving anything} {--report= : Write a CSV of every row and what happened to it}';

    protected $description = 'Import the association\'s 2022/23 dues list and link it to member accounts.';

    public function handle(DuesLedger $ledger): int
    {
        $file = $this->argument('file');
        if (! is_readable($file)) {
            $this->error("Cannot read {$file}");

            return self::FAILURE;
        }

        $rows = $this->readCsv($file);
        $dry = (bool) $this->option('dry-run');

        $members = User::query()
            ->where('status', 'approved')
            ->whereHas('graduatingSet', fn ($q) => $q->whereNotNull('year'))
            ->with('graduatingSet:id,year')
            ->get(['id', 'name', 'graduating_set_id', 'status'])
            ->groupBy(fn (User $u) => (int) $u->graduatingSet->year);

        $taken = DuesOpeningRecord::whereNotNull('user_id')->pluck('user_id')->flip();
        $plans = [];

        // First pass: who could each row be?
        foreach ($rows as $row) {
            $existing = DuesOpeningRecord::where('set_year', $row['set_year'])->where('sn', $row['sn'])->first();
            if ($existing?->user_id) {
                $plans[] = $row + ['outcome' => 'already linked', 'user_id' => $existing->user_id, 'candidates' => ''];
                continue;
            }

            $pool = ($members->get($row['set_year']) ?? collect())->reject(fn (User $u) => $taken->has($u->id));
            $candidates = $pool->filter(fn (User $u) => NameMatch::same($row['name'], $u->name))->values();
            $loose = $candidates->isEmpty();
            if ($loose) {
                $candidates = $pool->filter(fn (User $u) => NameMatch::same($row['name'], $u->name, true))->values();
            }

            $outcome = match ($candidates->count()) {
                0 => 'no match',
                1 => $loose ? 'suggested' : 'match',
                default => 'several matches',
            };

            $plans[] = $row + [
                'outcome' => $outcome,
                'user_id' => $candidates->count() === 1 ? $candidates[0]->id : null,
                'candidates' => $candidates->map(fn ($u) => "#{$u->id} {$u->name}")->implode('; '),
            ];
        }

        // A member picked by two rows is not safe to link (or suggest) for either.
        $picked = collect($plans)->whereIn('outcome', ['match', 'suggested'])->countBy('user_id');
        foreach ($plans as &$plan) {
            if (in_array($plan['outcome'], ['match', 'suggested'], true) && $picked[$plan['user_id']] > 1) {
                $plan['outcome'] = 'member matches two rows';
                $plan['user_id'] = null;
            }
        }
        unset($plan);

        if (! $dry) {
            DB::transaction(function () use ($plans) {
                foreach ($plans as $plan) {
                    DuesOpeningRecord::updateOrCreate(
                        ['set_year' => $plan['set_year'], 'sn' => $plan['sn']],
                        [
                            'name' => $plan['name'], 'amount_due' => $plan['amount_due'], 'note' => $plan['note'] ?: null,
                            'suggested_user_id' => $plan['outcome'] === 'suggested' ? $plan['user_id'] : null,
                        ],
                    );
                }
            });

            foreach ($plans as $plan) {
                if ($plan['outcome'] === 'match') {
                    $record = DuesOpeningRecord::where('set_year', $plan['set_year'])->where('sn', $plan['sn'])->first();
                    $ledger->link($record, User::find($plan['user_id']), null);
                }
            }
        }

        $counts = collect($plans)->countBy('outcome');
        $this->table(['Outcome', 'Rows'], $counts->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line(($dry ? '[dry run] ' : '') . count($plans) . ' rows read.');

        if ($path = $this->option('report')) {
            $out = fopen($path, 'w');
            fputcsv($out, ['set_year', 'sn', 'name', 'amount_due_naira', 'note', 'outcome', 'linked_user_id', 'candidates']);
            foreach ($plans as $p) {
                fputcsv($out, [$p['set_year'], $p['sn'], $p['name'], $p['amount_due'] / 100, $p['note'], $p['outcome'], $p['user_id'], $p['candidates']]);
            }
            fclose($out);
            @chmod($path, 0600);
            $this->line("Report written to {$path}");
        }

        return self::SUCCESS;
    }

    /** @return list<array{set_year:int, sn:int, name:string, amount_due:int, note:string}> */
    private function readCsv(string $file): array
    {
        $handle = fopen($file, 'r');
        $header = array_map(fn ($h) => strtolower(trim($h)), fgetcsv($handle) ?: []);
        $rows = [];

        while (($line = fgetcsv($handle)) !== false) {
            if (count(array_filter($line, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $r = array_combine($header, array_pad($line, count($header), ''));
            $rows[] = [
                'set_year' => (int) $r['set_year'],
                'sn' => (int) $r['sn'],
                'name' => trim($r['name']),
                'amount_due' => (int) round(((float) $r['amount_due']) * 100),
                'note' => trim($r['note'] ?? ''),
            ];
        }
        fclose($handle);

        return $rows;
    }

    /** Kept for callers of the old name; the rules live in NameMatch. */
    public static function sameName(string $a, string $b, bool $loose = false): bool
    {
        return NameMatch::same($a, $b, $loose);
    }
}
