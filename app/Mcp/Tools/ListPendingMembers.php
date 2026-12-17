<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\MemberReview;
use App\Support\JoinRoute;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Sign-ups waiting for your decision, oldest first: name, email, phone, set, chapter, when they registered, how they joined and who invited them. Super admins see every pending sign-up; coordinators only their own sets.')]
class ListPendingMembers extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return app(MemberReview::class)->isReviewer($user);
    }

    protected function run(Request $request, User $user): Response
    {
        $query = app(MemberReview::class)->pendingFor($user)
            ->with(['graduatingSet:id,name', 'chapter:id,name', 'invitedBy:id,name,graduating_set_id', 'invitedBy.graduatingSet:id,name']);

        $total = (clone $query)->count();

        return $this->json([
            'total_pending' => $total,
            'members' => $query->limit($this->limit($request, 50))->get()->map(fn (User $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'phone' => $m->phone,
                'set' => $m->graduatingSet?->name,
                'chapter' => $m->chapter?->name,
                'registered' => $m->created_at?->toIso8601String(),
                'joined' => JoinRoute::describe($m),
                'invited_by' => $m->invitedBy ? $m->invitedBy->name.' ('.($m->invitedBy->graduatingSet?->name ?? 'no set').')' : null,
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(100)->default(50)];
    }
}
