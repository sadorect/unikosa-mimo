<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpAccess;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Every UNIKOSA tool: listed only to people allowed to use it, checked again
 * when called (a client may call a tool it was never shown), and written to
 * the activity log ('mcp') with its arguments so admins can see what an
 * assistant did in their name.
 */
abstract class UnikosaTool extends Tool
{
    /** Whether this person may use the tool at all. */
    abstract protected function allowed(User $user): bool;

    abstract protected function run(Request $request, User $user): Response|ResponseFactory;

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && McpAccess::allowed($user) && $this->allowed($user);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user();

        if (! $user instanceof User || ! McpAccess::allowed($user) || ! $this->allowed($user)) {
            return Response::error('You do not have permission to use this tool.');
        }

        activity('mcp')
            ->causedBy($user)
            ->withProperties(['tool' => $this->name(), 'arguments' => $request->all()])
            ->log('tool:'.$this->name());

        return $this->run($request, $user);
    }

    /** Clamp a requested page size. */
    protected function limit(Request $request, int $default = 25, int $max = 100): int
    {
        return max(1, min($max, (int) ($request->get('limit') ?: $default)));
    }

    protected function json(array $data): Response
    {
        return Response::json($data);
    }
}
