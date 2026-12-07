<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Http\Requests\ListOrganizationActivitiesRequest;
use App\Organization\Http\Requests\UploadOrganizationActivityImageRequest;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Services\OrganizationEventInput;
use App\Organization\Services\OrganizationEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Dashboard endpoints for events. They keep the Organization Hub's contract: the policy checks (view to read,
 * updateSettings to write), string IDs, an unpaginated list and a 200 message on delete. The newer fields,
 * the show route and the image route are additions.
 */
class OrganizationEventController extends Controller
{
    public function __construct(
        protected OrganizationEventService $events,
    ) {}

    public function index(ListOrganizationActivitiesRequest $request, Organization $organization): JsonResponse
    {
        Gate::authorize('view', $organization);

        $events = $this->events->all($organization, $request->status(), $request->timeframe(), $request->search());

        return response()->json([
            'data' => $events->map(fn (OrganizationEvent $event) => $event->toDashboardArray())->values(),
        ]);
    }

    public function show(Organization $organization, OrganizationEvent $event): JsonResponse
    {
        Gate::authorize('view', $organization);

        return $this->respond($this->events->show($event));
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('updateSettings', $organization);

        $event = $this->events->create($organization, OrganizationEventInput::forCreate($request), $request->user());

        return $this->respond($event, 201);
    }

    public function update(Request $request, Organization $organization, OrganizationEvent $event): JsonResponse
    {
        Gate::authorize('updateSettings', $organization);

        return $this->respond(
            $this->events->update($organization, $event, OrganizationEventInput::forUpdate($request), $request->user())
        );
    }

    public function uploadImage(
        UploadOrganizationActivityImageRequest $request,
        Organization $organization,
        OrganizationEvent $event,
    ): JsonResponse {
        Gate::authorize('updateSettings', $organization);

        return $this->respond($this->events->replaceImage($organization, $event, $request->image(), $request->user()));
    }

    public function destroy(Request $request, Organization $organization, OrganizationEvent $event): JsonResponse
    {
        Gate::authorize('updateSettings', $organization);

        $this->events->delete($organization, $event, $request->user());

        return response()->json(['message' => 'Event deleted.']);
    }

    private function respond(OrganizationEvent $event, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $event->toDashboardArray()], $status);
    }
}
