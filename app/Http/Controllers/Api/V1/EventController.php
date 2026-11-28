<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Event;
use App\Models\EventRsvp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $events = Event::with('chapter')
            ->where('status', 'approved')
            ->where('start_at', '>=', now())
            ->latest('start_at')
            ->paginate(20);

        return response()->json($events);
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        // Same rule as the web page.
        abort_unless(
            $event->status === 'approved'
                || $event->created_by === $request->user()->id
                || $request->user()->can('moderate events'),
            404
        );

        $event->load(['chapter', 'creator:id,name']);
        $event->loadCount(['rsvps as rsvps_going_count' => fn ($query) => $query->where('event_rsvps.status', 'going')]);
        return response()->json($event);
    }

    public function rsvp(Request $request, Event $event): JsonResponse
    {
        abort_unless($event->status === 'approved', 404);

        $request->validate(['status' => 'required|in:going,maybe,not_going']);

        EventRsvp::updateOrCreate(
            ['event_id' => $event->id, 'user_id' => $request->user()->id],
            ['status' => $request->status]
        );

        return response()->json(['message' => 'RSVP updated.']);
    }
}
