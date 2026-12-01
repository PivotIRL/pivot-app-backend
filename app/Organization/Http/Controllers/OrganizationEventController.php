<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrganizationEventController extends Controller
{
    public function index(Organization $organization): JsonResponse
    {
        Gate::authorize('view', $organization);

        $events = $organization->events()
            ->orderBy('starts_at')
            ->get();

        $counts = DB::table('organization_event_rsvps')
            ->whereIn('event_id', $events->pluck('id'))
            ->selectRaw('event_id, COUNT(*) as total')
            ->groupBy('event_id')
            ->pluck('total', 'event_id');

        return response()->json([
            'data' => $events->map(
                fn (OrganizationEvent $event) => $event->toApiArray(rsvpCount: (int) ($counts[$event->id] ?? 0))
            )->values(),
        ]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('updateSettings', $organization);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'url', 'max:500'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $event = $organization->events()->create([
            'title' => trim($data['title']),
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'location' => isset($data['location']) ? trim($data['location']) : null,
            'meeting_url' => $data['meeting_url'] ?? null,
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $request->user()?->id,
        ]);

        return response()->json(['data' => $event->toApiArray(rsvpCount: 0)], 201);
    }

    public function update(Request $request, Organization $organization, OrganizationEvent $event): JsonResponse
    {
        Gate::authorize('updateSettings', $organization);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'url', 'max:500'],
            'starts_at' => ['sometimes', 'required', 'date'],
            'ends_at' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $event->fill($data)->save();

        $count = DB::table('organization_event_rsvps')->where('event_id', $event->id)->count();

        return response()->json(['data' => $event->fresh()->toApiArray(rsvpCount: $count)]);
    }

    public function destroy(Organization $organization, OrganizationEvent $event): JsonResponse
    {
        Gate::authorize('updateSettings', $organization);

        $event->delete();

        return response()->json(['message' => 'Event deleted.']);
    }
}
