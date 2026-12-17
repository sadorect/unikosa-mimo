<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\User;
use App\Services\DuesLedger;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('One member\'s dues statement: every charge, payment and adjustment with a running balance, and what they owe now. Positive = owed, negative = in credit. Same visibility rules as the admin Dues balances page.')]
class MemberDues extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return $user->can('view dues balances') || $user->can('manage dues')
            || ($user->can('view set dues balances') && $user->coordinatedSets()->exists());
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate(['member_id' => 'required|integer']);
        $member = User::with('graduatingSet:id,name')->find($data['member_id']);
        $ledger = app(DuesLedger::class);

        if (! $member || ! ($user->can('manage dues') || $ledger->canView($user, $member))) {
            return Response::error('No member with that id whose dues you can see.');
        }

        return $this->json([
            'member' => ['id' => $member->id, 'name' => $member->name, 'set' => $member->graduatingSet?->name],
            'balance' => Scope::naira($ledger->balance($member)),
            'statement' => $ledger->statement($member)->map(fn ($e) => [
                'year' => $e['year'],
                'kind' => $e['kind'],
                'description' => $e['description'],
                'amount' => Scope::naira($e['amount']),
                'balance_after' => Scope::naira($e['balance']),
                'paid_on' => $e['paid_on'],
                'method' => $e['method'],
                'reference' => $e['reference'],
                'recorded_by' => $e['recorded_by'],
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['member_id' => $schema->integer()->required()];
    }
}
