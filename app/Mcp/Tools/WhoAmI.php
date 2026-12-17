<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Scope;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Who you are signed in as on UNIKOSA: your roles, the graduating sets you coordinate and your permissions. Call this first to understand what you can see and do.')]
class WhoAmI extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return true;
    }

    protected function run(Request $request, User $user): Response
    {
        $sets = Scope::setIds($user);

        return $this->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames()->values(),
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values(),
            'coordinated_sets' => $user->coordinatedSets()->orderBy('year')->get(['sets.id', 'sets.name'])->map->only('id', 'name'),
            'member_scope' => $sets === null ? 'all members' : (count($sets) ? 'members of your coordinated sets only' : 'no members (you coordinate no sets)'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
