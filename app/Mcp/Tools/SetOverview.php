<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\Set;
use App\Models\User;
use App\Services\BadgeAwards;
use App\Support\EmailJourneys;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('One graduating set in detail: joined vs total, coordinators and public representative, pending sign-ups, classmates who have not joined yet (imported records nobody claimed, with whether they can be emailed), recent sign-ups and the set\'s top recruiters.')]
class SetOverview extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return Scope::canSeeMembers($user);
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate(['set_id' => 'required|integer']);

        $set = Set::with(['coordinators:id,name', 'rep:id,name'])->find($data['set_id']);

        if (! $set || ! Scope::canSeeSet($user, $set->id)) {
            return Response::error('No set with that id that you can see. Use list_sets.');
        }

        $members = User::where('graduating_set_id', $set->id);

        $notJoined = (clone $members)->where('status', 'approved')->where('imported', true)->where('account_claimed', false)
            ->orderBy('name')->get(['id', 'name', 'email', 'phone', 'email_opt_out_at', 'email_bounced_at']);

        $recruiters = (clone $members)->where('status', 'approved')
            ->whereHas('invitees', fn ($q) => $q->where('status', 'approved'))
            ->withCount(['invitees as brought_in' => fn ($q) => $q->where('status', 'approved')])
            ->orderByDesc('brought_in')->limit(10)->get(['id', 'name']);

        $awards = app(BadgeAwards::class);

        return $this->json([
            'set' => ['id' => $set->id, 'name' => $set->name, 'year' => $set->year],
            'progress' => EmailJourneys::setProgress($set->id),
            'coordinators' => $set->coordinators->pluck('name'),
            'public_representative' => $set->rep?->name,
            'pending_signups' => (clone $members)->where('status', 'pending')->orderBy('created_at')->get(['id', 'name', 'email', 'created_at'])
                ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'email' => $m->email, 'registered' => $m->created_at?->toDateString()]),
            'not_joined_yet' => [
                'count' => $notJoined->count(),
                'people' => $notJoined->take(200)->map(fn ($m) => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'has_email' => (bool) $m->email,
                    'can_be_emailed' => $m->email && ! $m->email_opt_out_at && ! $m->email_bounced_at,
                    'has_phone' => (bool) $m->phone,
                ])->values(),
            ],
            'recent_signups' => (clone $members)->where('imported', false)->where('created_at', '>=', now()->subDays(30))
                ->latest()->get(['id', 'name', 'status', 'created_at'])
                ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'status' => $m->status, 'registered' => $m->created_at?->toDateString()]),
            'top_recruiters' => $recruiters->map(fn ($m) => [
                'id' => $m->id, 'name' => $m->name, 'brought_in' => $m->brought_in,
                'badge' => array_column($awards->displayFor($m), 'name')[0] ?? null,
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['set_id' => $schema->integer()->required()->description('Set id from list_sets.')];
    }
}
