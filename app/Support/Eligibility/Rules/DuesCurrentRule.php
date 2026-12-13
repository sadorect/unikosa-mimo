<?php

namespace App\Support\Eligibility\Rules;

use App\Models\Due;
use App\Models\Payment;
use App\Models\User;
use App\Services\DuesLedger;
use App\Support\Eligibility\RuleInterface;

/**
 * config: { due_ids?: int[] }
 *
 * Passes when the member owes nothing on their annual-dues ledger (balance
 * zero or in credit) and, if due_ids is given, has also paid each of those
 * one-off levies. Other levies on the Due list do not count unless named.
 */
class DuesCurrentRule implements RuleInterface
{
    public function passes(User $user, array $config): bool
    {
        $ledger = app(DuesLedger::class);
        $ledger->sync($user);

        if ($ledger->balance($user) > 0) {
            return false;
        }

        if (empty($config['due_ids'])) {
            return true;
        }

        $applicableDueIds = Due::applicableTo($user)->whereIn('id', $config['due_ids'])->pluck('id');

        $paidDueIds = Payment::where('user_id', $user->id)
            ->where('payable_type', Due::class)
            ->whereIn('payable_id', $applicableDueIds)
            ->where('status', 'successful')
            ->pluck('payable_id');

        return $applicableDueIds->diff($paidDueIds)->isEmpty();
    }
}
