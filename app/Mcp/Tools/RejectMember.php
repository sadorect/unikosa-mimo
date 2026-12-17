<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[Description('Reject a pending sign-up (someone who is not a genuine member of the set). The person is emailed that their request was declined. Give both the id and the exact name from list_pending_members; a mismatch changes nothing. Always confirm with the person you are helping first.')]
class RejectMember extends UnikosaTool
{
    use DecidesSignups;

    protected function run(Request $request, User $user): Response
    {
        return $this->decide($request, $user, 'rejected');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->required(),
            'member_name' => $schema->string()->required()->description('The member\'s name exactly as listed, as a check.'),
        ];
    }
}
