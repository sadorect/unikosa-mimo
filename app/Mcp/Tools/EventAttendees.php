<?php

namespace App\Mcp\Tools;

use App\Models\Event;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Everyone who responded to one event: name, set, RSVP (going / maybe / not going), whether they paid, and when they responded.')]
class EventAttendees extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return $user->hasAnyPermission(['manage events', 'moderate events']);
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate(['event_id' => 'required|integer']);
        $event = Event::find($data['event_id']);

        if (! $event) {
            return Response::error('No event with that id. Use list_events.');
        }

        $people = $event->rsvps()->with('graduatingSet:id,name')->orderBy('name')->get();

        return $this->json([
            'event' => ['id' => $event->id, 'title' => $event->title, 'starts' => $event->start_at?->toIso8601String()],
            'responses' => $people->map(fn (User $u) => [
                'member_id' => $u->id,
                'name' => $u->name,
                'set' => $u->graduatingSet?->name,
                'rsvp' => $u->pivot->status,
                'paid' => (bool) $u->pivot->paid,
                'responded' => $u->pivot->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['event_id' => $schema->integer()->required()];
    }
}
