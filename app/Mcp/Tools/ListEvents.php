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
#[Description('Events with status, dates, place, organiser, capacity and RSVP counts (going / maybe / not going). Filter upcoming, past or all, and by status (pending events await moderation).')]
class ListEvents extends UnikosaTool
{
    protected function allowed(User $user): bool
    {
        return $user->hasAnyPermission(['manage events', 'moderate events']);
    }

    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'when' => 'nullable|in:upcoming,past,all',
            'status' => 'nullable|in:pending,approved,rejected',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);
        $when = $data['when'] ?? 'upcoming';

        $events = Event::query()
            ->with(['chapter:id,name', 'creator:id,name'])
            ->withCount([
                'rsvps as going' => fn ($q) => $q->where('event_rsvps.status', 'going'),
                'rsvps as maybe' => fn ($q) => $q->where('event_rsvps.status', 'maybe'),
                'rsvps as not_going' => fn ($q) => $q->where('event_rsvps.status', 'not_going'),
            ])
            ->when(! empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when($when === 'upcoming', fn ($q) => $q->where('start_at', '>=', now())->orderBy('start_at'))
            ->when($when === 'past', fn ($q) => $q->where('start_at', '<', now())->orderByDesc('start_at'))
            ->when($when === 'all', fn ($q) => $q->orderByDesc('start_at'))
            ->limit($this->limit($request))
            ->get();

        return $this->json([
            'events' => $events->map(fn (Event $e) => [
                'id' => $e->id,
                'title' => $e->title,
                'status' => $e->status,
                'starts' => $e->start_at?->toIso8601String(),
                'ends' => $e->end_at?->toIso8601String(),
                'where' => $e->is_virtual ? 'online' : $e->location,
                'chapter' => $e->chapter?->name,
                'organiser' => $e->creator?->name,
                'capacity' => $e->capacity,
                'paid' => (bool) $e->is_paid,
                'rsvps' => ['going' => $e->going, 'maybe' => $e->maybe, 'not_going' => $e->not_going],
            ]),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'when' => $schema->string()->enum(['upcoming', 'past', 'all'])->default('upcoming'),
            'status' => $schema->string()->enum(['pending', 'approved', 'rejected']),
            'limit' => $schema->integer()->min(1)->max(100)->default(25),
        ];
    }
}
