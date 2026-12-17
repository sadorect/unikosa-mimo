<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\User;
use App\Services\BadgeAwards;
use App\Services\DuesLedger;
use App\Support\JoinRoute;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Full admin view of one member by id: contact details, set, chapter, status and who reviewed them, how they joined and who invited them, people they brought in, badges, and their dues balance if you may see it.')]
class GetMember extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return Scope::canSeeMembers($user);
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate(['member_id' => 'required|integer']);

        $m = Scope::members($user)->with(['graduatingSet:id,name', 'chapter:id,name', 'invitedBy:id,name', 'reviewedBy:id,name', 'roles:id,name'])
            ->find($data['member_id']);

        if (! $m) {
            return Response::error('No member with that id among the members you can see.');
        }

        $awards = app(BadgeAwards::class);
        $ledger = app(DuesLedger::class);

        return $this->json([
            'id' => $m->id,
            'name' => $m->name,
            'email' => $m->email,
            'phone' => $m->phone,
            'gender' => $m->gender,
            'set' => $m->graduatingSet?->name,
            'chapter' => $m->chapter?->name,
            'country' => $m->country,
            'city' => $m->city,
            'profession' => $m->profession,
            'status' => $m->status,
            'reviewed_by' => $m->reviewedBy?->name,
            'reviewed_at' => $m->reviewed_at?->toIso8601String(),
            'roles' => $m->roles->pluck('name'),
            'imported' => (bool) $m->imported,
            'claimed' => (bool) $m->account_claimed,
            'joined' => JoinRoute::describe($m),
            'invited_by' => $m->invitedBy ? ['id' => $m->invitedBy->id, 'name' => $m->invitedBy->name] : null,
            'brought_in_approved' => $awards->approvedInviteCount($m),
            'brought_in_pending' => $m->invitees()->where('status', 'pending')->count(),
            'badges' => array_column($awards->displayFor($m), 'name'),
            'last_seen' => $m->last_seen_at?->toIso8601String(),
            'registered' => $m->created_at?->toIso8601String(),
            'email_opted_out' => $m->email_opt_out_at !== null,
            'email_bounced' => $m->email_bounced_at !== null,
            'dues_balance' => ($user->can('manage dues') || $ledger->canView($user, $m)) ? Scope::naira($ledger->balance($m)).' owed' : 'not visible to you',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['member_id' => $schema->integer()->required()->description('Member id from search_members or list_pending_members.')];
    }
}
