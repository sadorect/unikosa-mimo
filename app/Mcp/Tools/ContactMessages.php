<?php

namespace App\Mcp\Tools;

use App\Models\ContactMessage;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Messages sent through the public Contact page, newest first: who, email, subject, message and whether an admin has read it. Super admins only. Reading here does not mark them read.')]
class ContactMessages extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return $user->hasRole('super_admin');
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate(['unread_only' => 'nullable|boolean', 'limit' => 'nullable|integer|min:1|max:100']);

        $messages = ContactMessage::query()
            ->when(! empty($data['unread_only']), fn ($q) => $q->whereNull('read_at'))
            ->latest()->limit($this->limit($request, 20))->get();

        return $this->json([
            'unread' => ContactMessage::whereNull('read_at')->count(),
            'messages' => $messages->map(fn (ContactMessage $m) => [
                'id' => $m->id,
                'from' => $m->name,
                'email' => $m->email,
                'subject' => $m->subject,
                'message' => $m->message,
                'received' => $m->created_at?->toIso8601String(),
                'read' => $m->read_at !== null,
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'unread_only' => $schema->boolean()->default(false),
            'limit' => $schema->integer()->min(1)->max(100)->default(20),
        ];
    }
}
