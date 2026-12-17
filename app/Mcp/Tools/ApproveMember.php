<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('Approve a pending sign-up. The member gets the approval email and full access. Give both the id and the exact name from list_pending_members; a mismatch changes nothing. Confirm with the person you are helping before approving.')]
class ApproveMember extends UnikosaTool
{
    use DecidesSignups;

    protected function run(Request $request, User $user): Response
    {
        return $this->decide($request, $user, 'approved');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->required(),
            'member_name' => $schema->string()->required()->description('The member\'s name exactly as listed, as a check.'),
        ];
    }
}
