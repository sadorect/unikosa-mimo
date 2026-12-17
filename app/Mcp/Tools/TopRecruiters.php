<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\User;
use App\Services\BadgeAwards;
use App\Support\Badges;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Members who brought classmates in through their invite link, ranked by approved invitees, with their badge, pending invitees and the next badge. This admin view includes members who have not opted into the public Top recruiters board (flagged). Coordinators see their own sets only.')]
class TopRecruiters extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return Scope::canSeeMembers($user);
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate(['set_id' => 'nullable|integer', 'limit' => 'nullable|integer|min:1|max:100']);

        if (! empty($data['set_id']) && ! Scope::canSeeSet($user, (int) $data['set_id'])) {
            return Response::error('You cannot see that set.');
        }

        $rows = Scope::members($user)
            ->whereHas('invitees', fn ($q) => $q->whereIn('status', ['approved', 'pending']))
            ->when(! empty($data['set_id']), fn ($q) => $q->where('graduating_set_id', $data['set_id']))
            ->withCount([
                'invitees as approved_invitees' => fn ($q) => $q->where('status', 'approved'),
                'invitees as pending_invitees' => fn ($q) => $q->where('status', 'pending'),
            ])
            ->with(['graduatingSet:id,name', 'badges', 'profilePrivacy'])
            ->orderByDesc('approved_invitees')->orderBy('name')
            ->limit($this->limit($request))
            ->get();

        $awards = app(BadgeAwards::class);

        return $this->json([
            'badge_tiers' => Badges::recruiterTiers()->map(fn ($t) => $t['icon'].' '.$t['name'].' = '.$t['threshold'])->values(),
            'recruiters' => $rows->map(function (User $m) use ($awards) {
                $next = Badges::nextRecruiterTier($m->approved_invitees);

                return [
                    'id' => $m->id,
                    'name' => $m->name,
                    'set' => $m->graduatingSet?->name,
                    'approved_invitees' => $m->approved_invitees,
                    'pending_invitees' => $m->pending_invitees,
                    'badge' => array_column($awards->displayFor($m), 'name')[0] ?? null,
                    'next_badge' => $next ? $next['name'].' in '.($next['threshold'] - $m->approved_invitees) : null,
                    'on_public_board' => (bool) $m->profilePrivacy?->show_on_leaderboard,
                ];
            }),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'set_id' => $schema->integer()->description('Only this set.'),
            'limit' => $schema->integer()->min(1)->max(100)->default(25),
        ];
    }
}
