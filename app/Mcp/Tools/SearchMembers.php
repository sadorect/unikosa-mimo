<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\User;
use App\Support\JoinRoute;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Search UNIKOSA members by name, email or phone, optionally filtered by graduating set, status or how they joined. Coordinators only see members of the sets they coordinate. Returns up to `limit` matches, newest first.')]
class SearchMembers extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return Scope::canSeeMembers($user);
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'query' => 'nullable|string|max:100',
            'set_id' => 'nullable|integer',
            'status' => 'nullable|in:pending,approved,rejected',
            'joined_via' => 'nullable|in:website,invite,app,admin,import',
            'claimed' => 'nullable|boolean',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        $query = Scope::members($user)->with(['graduatingSet:id,name', 'invitedBy:id,name']);

        if ($q = trim((string) ($data['query'] ?? ''))) {
            $like = '%'.mb_strtolower($q).'%';
            // Only a query with enough digits searches phones: a name has none,
            // and "like '%%'" would match everyone with a phone number.
            $digits = preg_replace('/\D+/', '', $q);
            $query->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])
                ->orWhereRaw('lower(email) like ?', [$like])
                ->when(strlen($digits) >= 4, fn ($w) => $w->orWhere('phone', 'like', '%'.$digits.'%')));
        }

        foreach (['status', 'joined_via'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        if (! empty($data['set_id'])) {
            $query->where('graduating_set_id', $data['set_id']);
        }
        if (array_key_exists('claimed', $data) && $data['claimed'] !== null) {
            $query->where('account_claimed', (bool) $data['claimed']);
        }

        $total = (clone $query)->count();
        $members = $query->latest()->orderByDesc('id')->limit($this->limit($request))->get();

        return $this->json([
            'total_matches' => $total,
            'members' => $members->map(fn (User $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'phone' => $m->phone,
                'set' => $m->graduatingSet?->name,
                'status' => $m->status,
                'joined' => JoinRoute::describe($m),
                'claimed' => (bool) $m->account_claimed,
                'last_seen' => $m->last_seen_at?->toIso8601String(),
                'registered' => $m->created_at?->toDateString(),
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Part of a name, email address or phone number.'),
            'set_id' => $schema->integer()->description('Only this graduating set (ids from list_sets).'),
            'status' => $schema->string()->enum(['pending', 'approved', 'rejected']),
            'joined_via' => $schema->string()->enum(['website', 'invite', 'app', 'admin', 'import']),
            'claimed' => $schema->boolean()->description('true = a real person holds the account; false = imported record nobody has claimed yet.'),
            'limit' => $schema->integer()->min(1)->max(100)->default(25),
        ];
    }
}
