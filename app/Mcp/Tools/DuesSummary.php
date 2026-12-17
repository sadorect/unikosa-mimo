<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\DuesOpeningRecord;
use App\Models\Set;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Dues ledger position: total outstanding, members owing and in credit, a per-set breakdown, the biggest balances, and how many 2022/23 list matches are waiting for finance to confirm. Finance admins see every set; coordinators with the set dues permission see their own sets.')]
class DuesSummary extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return $user->can('view dues balances') || $user->can('manage dues')
            || ($user->can('view set dues balances') && $user->coordinatedSets()->exists());
    }

    /** Set ids limited to, or null for all. */
    private function sets(User $user): ?array
    {
        return ($user->can('view dues balances') || $user->can('manage dues')) ? null : $user->coordinatedSets()->pluck('sets.id')->all();
    }

    protected function run(Request $request, User $user): Response
    {
        $sets = $this->sets($user);

        $balances = DB::table('dues_ledger_entries')
            ->join('users', 'users.id', '=', 'dues_ledger_entries.user_id')
            ->whereNull('users.deleted_at')
            ->when($sets !== null, fn ($q) => $q->whereIn('users.graduating_set_id', $sets))
            ->groupBy('users.id', 'users.name', 'users.graduating_set_id')
            ->select('users.id', 'users.name', 'users.graduating_set_id', DB::raw('sum(dues_ledger_entries.amount) as balance'))
            ->get()
            ->each(fn ($r) => $r->balance = (int) $r->balance); // Postgres sums arrive as strings

        $setNames = Set::pluck('name', 'id');
        $owing = $balances->where('balance', '>', 0);

        return $this->json([
            'scope' => $sets === null ? 'all sets' : 'your coordinated sets',
            'total_outstanding' => Scope::naira((int) $owing->sum('balance')),
            'members_owing' => $owing->count(),
            'members_in_credit' => $balances->where('balance', '<', 0)->count(),
            'members_settled' => $balances->where('balance', 0)->count(),
            'by_set' => $owing->groupBy('graduating_set_id')->map(fn ($rows, $setId) => [
                'set' => $setNames[$setId] ?? 'no set',
                'members_owing' => $rows->count(),
                'outstanding' => Scope::naira((int) $rows->sum('balance')),
            ])->sortBy('set')->values(),
            'largest_balances' => $owing->sortByDesc('balance')->take(10)->map(fn ($r) => [
                'member_id' => $r->id, 'name' => $r->name, 'set' => $setNames[$r->graduating_set_id] ?? null, 'owes' => Scope::naira((int) $r->balance),
            ])->values(),
            'list_matches_awaiting_confirmation' => $sets === null
                ? DuesOpeningRecord::whereNull('user_id')->whereNotNull('suggested_user_id')->count()
                : null,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
