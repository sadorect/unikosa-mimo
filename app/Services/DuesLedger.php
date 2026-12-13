<?php

namespace App\Services;

use App\Models\DuesLedgerEntry;
use App\Models\DuesOpeningRecord;
use App\Models\DuesRate;
use App\Models\Setting;
use App\Models\User;
use App\Support\NameMatch;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Annual dues, worked out per member.
 *
 * The rule (from the association's 2022/23 dues list): a one-off registration
 * and ID fee, plus a yearly due from the year AFTER graduation up to the
 * current year, at the rate in force that year (₦200 to 2017, ₦1,000 from 2018).
 *
 * sync() writes those charges into the member's ledger and keeps them in step
 * with the rules; payments and adjustments are recorded by people and never
 * touched by it. If the member is on the 2022/23 list, one "opening" entry
 * brings their balance at the end of the list's year to exactly the figure on
 * the list, and later years then accrue as normal.
 *
 * Every approved member is charged, whether or not they have claimed their
 * account. Pending and rejected members are not.
 */
class DuesLedger
{
    /** @var array<int, int>|null from_year => kobo */
    private ?array $rates = null;

    public function startYear(User $user): ?int
    {
        $year = $user->graduatingSet?->year;

        return $year ? (int) $year + 1 : null;
    }

    public function isChargeable(User $user): bool
    {
        return $user->status === 'approved' && ! $user->trashed() && $this->startYear($user) !== null;
    }

    public function rateFor(int $year): int
    {
        $this->rates ??= DuesRate::orderBy('from_year')->pluck('annual_amount', 'from_year')->all();

        $rate = 0;
        foreach ($this->rates as $from => $amount) {
            if ($from <= $year) {
                $rate = (int) $amount;
            }
        }

        return $rate;
    }

    public function registrationFee(): int
    {
        return (int) Setting::get('dues_registration_fee', 200000);
    }

    public function recordYear(): int
    {
        return (int) Setting::get('dues_record_year', 2023);
    }

    /**
     * The charges the rules say this member should carry, keyed by charge_key.
     *
     * @return array<string, array{kind:string, year:?int, amount:int, description:string}>
     */
    public function expectedCharges(User $user, ?int $throughYear = null): array
    {
        if (! $this->isChargeable($user)) {
            return [];
        }

        $start = $this->startYear($user);
        $through = $throughYear ?? $this->currentYear();
        $charges = [];

        if ($start <= $through) {
            $charges['registration'] = [
                'kind' => 'registration', 'year' => null, 'amount' => $this->registrationFee(),
                'description' => 'Registration and ID card',
            ];
        }

        for ($year = $start; $year <= $through; $year++) {
            $charges["annual:{$year}"] = [
                'kind' => 'annual', 'year' => $year, 'amount' => $this->rateFor($year),
                'description' => "Annual dues {$year}",
            ];
        }

        return $charges;
    }

    /** Bring one member's generated charges in line with the rules. */
    public function sync(User $user): void
    {
        DB::transaction(function () use ($user) {
            // Serialise syncs of the same member (a page view racing the nightly run).
            User::whereKey($user->id)->lockForUpdate()->first();
            // Always fresh: the set may have changed since these were loaded.
            $user->load('graduatingSet', 'duesOpeningRecord');

            $expected = $this->expectedCharges($user);

            $record = $user->duesOpeningRecord;
            if ($record && $expected) {
                $upToRecord = collect($this->expectedCharges($user, $this->recordYear()))->sum('amount');
                $expected['opening'] = [
                    'kind' => 'opening', 'year' => $this->recordYear(),
                    'amount' => $record->amount_due - $upToRecord,
                    'description' => "Settled to the {$this->recordYear()} association record ({$record->statusLabel()})",
                    'dues_opening_record_id' => $record->id,
                ];
            }

            $existing = $user->duesEntries()->whereNotNull('charge_key')->get()->keyBy('charge_key');

            foreach ($existing as $key => $entry) {
                if (! isset($expected[$key])) {
                    $entry->delete();
                }
            }

            foreach ($expected as $key => $charge) {
                $entry = $existing->get($key);
                if (! $entry) {
                    $user->duesEntries()->create($charge + ['charge_key' => $key]);
                } elseif ($entry->amount !== $charge['amount'] || $entry->description !== $charge['description']) {
                    $entry->update(['amount' => $charge['amount'], 'description' => $charge['description']]);
                }
            }
        });
    }

    /** Sync every member who is or was ever charged. Returns how many were synced. */
    public function syncAll(): int
    {
        $count = 0;
        User::query()
            ->where(fn ($q) => $q->where('status', 'approved')->orWhereHas('duesEntries'))
            ->chunkById(200, function ($users) use (&$count) {
                foreach ($users as $user) {
                    $this->sync($user);
                    $count++;
                }
            });

        return $count;
    }

    public function balance(User $user): int
    {
        return (int) $user->duesEntries()->sum('amount');
    }

    /** Oldest first, with a running balance after each line. */
    public function statement(User $user): Collection
    {
        $running = 0;

        return $user->duesEntries()
            ->with('recorder:id,name')
            ->get()
            ->sortBy(fn (DuesLedgerEntry $e) => [$this->sortYear($e), $this->kindOrder($e->kind), $e->id])
            ->values()
            ->map(function (DuesLedgerEntry $entry) use (&$running) {
                $running += $entry->amount;

                return [
                    'id' => $entry->id,
                    'kind' => $entry->kind,
                    'year' => $entry->year,
                    'description' => $entry->description,
                    'amount' => $entry->amount,
                    'balance' => $running,
                    'paid_on' => $entry->paid_on?->toDateString(),
                    'method' => $entry->method ? (DuesLedgerEntry::METHODS[$entry->method] ?? $entry->method) : null,
                    'reference' => $entry->reference,
                    'recorded_by' => $entry->recorder?->name,
                ];
            });
    }

    /** Money received. $amount is kobo and must be positive. */
    public function recordPayment(User $member, int $amount, CarbonInterface|string $paidOn, string $method, ?string $reference, ?string $note, User $by): DuesLedgerEntry
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('A payment must be more than zero.');
        }
        if (! array_key_exists($method, DuesLedgerEntry::METHODS)) {
            throw new InvalidArgumentException('Unknown payment method.');
        }

        $entry = $member->duesEntries()->create([
            'kind' => 'payment',
            'year' => \Illuminate\Support\Carbon::parse($paidOn)->year,
            'amount' => -$amount,
            'description' => trim('Payment received' . ($note ? " — {$note}" : '')),
            'paid_on' => $paidOn,
            'method' => $method,
            'reference' => $reference ?: null,
            'recorded_by' => $by->id,
        ]);

        activity('dues')->performedOn($member)->causedBy($by)
            ->withProperties(['entry_id' => $entry->id, 'amount' => $amount, 'method' => $method, 'reference' => $reference])
            ->log('Recorded a dues payment');

        return $entry;
    }

    /**
     * A correction, waiver or credit. Positive $amount adds to what is owed,
     * negative takes it off. A reason is required.
     */
    public function recordAdjustment(User $member, int $amount, string $reason, User $by): DuesLedgerEntry
    {
        if ($amount === 0 || trim($reason) === '') {
            throw new InvalidArgumentException('An adjustment needs an amount and a reason.');
        }

        $entry = $member->duesEntries()->create([
            'kind' => 'adjustment',
            'year' => $this->currentYear(),
            'amount' => $amount,
            'description' => 'Adjustment — ' . trim($reason),
            'recorded_by' => $by->id,
        ]);

        activity('dues')->performedOn($member)->causedBy($by)
            ->withProperties(['entry_id' => $entry->id, 'amount' => $amount, 'reason' => $reason])
            ->log('Recorded a dues adjustment');

        return $entry;
    }

    /** Tie a name on the 2022/23 list to a member account. */
    public function link(DuesOpeningRecord $record, User $member, ?User $by): void
    {
        DB::transaction(function () use ($record, $member, $by) {
            $record = DuesOpeningRecord::whereKey($record->id)->lockForUpdate()->first();
            if ($record->user_id === $member->id) {
                return;
            }
            if ($record->user_id !== null) {
                throw new InvalidArgumentException('This record is already linked to another member. Unlink it first.');
            }
            if (DuesOpeningRecord::where('user_id', $member->id)->exists()) {
                throw new InvalidArgumentException('That member is already linked to another record on the list.');
            }

            $record->update(['user_id' => $member->id, 'linked_by' => $by?->id, 'linked_at' => now()]);
        });

        $this->sync($member->fresh());

        activity('dues')->performedOn($member)->causedBy($by)
            ->withProperties(['record_id' => $record->id, 'name' => $record->name, 'set_year' => $record->set_year, 'amount_due' => $record->amount_due])
            ->log('Linked to the association dues record');
    }

    public function unlink(DuesOpeningRecord $record, ?User $by): void
    {
        $member = $record->user;
        if (! $member) {
            return;
        }

        $record->update(['user_id' => null, 'linked_by' => null, 'linked_at' => null]);
        $this->sync($member->fresh());

        activity('dues')->performedOn($member)->causedBy($by)
            ->withProperties(['record_id' => $record->id, 'name' => $record->name])
            ->log('Unlinked from the association dues record');
    }

    /**
     * Look for this member on the 2022/23 list when they are approved, change
     * set, or claim their account. An exact name in their set that no other
     * unlinked member also matches is linked; otherwise a single close match
     * ("Tope" for "Temitope") is left as a suggestion for finance to confirm.
     *
     * @return 'linked'|'suggested'|null
     */
    public function autoMatch(User $user): ?string
    {
        $year = $user->graduatingSet()->value('year');
        if ($user->status !== 'approved' || ! $year || DuesOpeningRecord::where('user_id', $user->id)->exists()) {
            return null;
        }

        $records = DuesOpeningRecord::whereNull('user_id')->where('set_year', $year)->get();
        if ($records->isEmpty()) {
            return null;
        }

        $exact = $records->filter(fn (DuesOpeningRecord $r) => NameMatch::same($r->name, $user->name))->values();
        if ($exact->count() === 1) {
            $record = $exact[0];
            $rivals = User::where('status', 'approved')
                ->where('id', '!=', $user->id)
                ->whereHas('graduatingSet', fn ($q) => $q->where('year', $year))
                ->whereDoesntHave('duesOpeningRecord')
                ->pluck('name')
                ->filter(fn ($name) => NameMatch::same($record->name, $name));

            if ($rivals->isEmpty()) {
                try {
                    $this->link($record, $user, null);
                    $record->update(['suggested_user_id' => null]);

                    return 'linked';
                } catch (InvalidArgumentException) {
                    return null; // linked by someone else a moment ago
                }
            }
        }

        $candidates = $exact->isNotEmpty()
            ? $exact
            : $records->filter(fn (DuesOpeningRecord $r) => NameMatch::same($r->name, $user->name, true))->values();

        if ($candidates->count() === 1 && $candidates[0]->suggested_user_id === null) {
            $candidates[0]->update(['suggested_user_id' => $user->id]);
            activity('dues')->performedOn($user)
                ->withProperties(['record_id' => $candidates[0]->id, 'name' => $candidates[0]->name, 'set_year' => $year])
                ->log('Possible match on the association dues record, waiting for confirmation');

            return 'suggested';
        }

        return null;
    }

    /**
     * Who may see a member's balance: the member, anyone with "view dues
     * balances", and holders of "view set dues balances" for sets they coordinate.
     */
    public function canView(?User $viewer, User $member): bool
    {
        if (! $viewer) {
            return false;
        }
        if ($viewer->id === $member->id || $viewer->can('view dues balances')) {
            return true;
        }

        return $viewer->can('view set dues balances')
            && $member->graduating_set_id !== null
            && $viewer->coordinatedSets()->whereKey($member->graduating_set_id)->exists();
    }

    public function currentYear(): int
    {
        return (int) now()->year;
    }

    private function sortYear(DuesLedgerEntry $entry): int
    {
        return match ($entry->kind) {
            'registration' => 0,
            default => $entry->year ?? 9999,
        };
    }

    private function kindOrder(string $kind): int
    {
        return ['registration' => 0, 'annual' => 1, 'opening' => 2, 'adjustment' => 3, 'payment' => 4][$kind] ?? 5;
    }
}
