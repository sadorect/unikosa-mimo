<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\Set;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Graduating sets with their ids and membership figures: approved members, how many have actually joined (a real person holds the account), unclaimed imported records, pending sign-ups and coordinators. Coordinators see only their own sets.')]
class ListSets extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return Scope::canSeeMembers($user) || $user->can('manage sets');
    }

    protected function run(Request $request, User $user): Response
    {
        $ids = $user->can('manage sets') ? null : Scope::setIds($user);
        $joined = fn (Builder $q) => $q->where('status', 'approved')->where(fn ($w) => $w->where('imported', false)->orWhere('account_claimed', true));

        $sets = Set::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->withCount([
                'members as approved' => fn ($q) => $q->where('status', 'approved'),
                'members as joined' => $joined,
                'members as pending' => fn ($q) => $q->where('status', 'pending'),
            ])
            ->with('coordinators:id,name')
            ->orderBy('year')
            ->get();

        return $this->json([
            'sets' => $sets->map(fn (Set $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'year' => $s->year,
                'approved_members' => $s->approved,
                'joined' => $s->joined,
                'not_joined_yet' => $s->approved - $s->joined,
                'pending_signups' => $s->pending,
                'coordinators' => $s->coordinators->pluck('name'),
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
