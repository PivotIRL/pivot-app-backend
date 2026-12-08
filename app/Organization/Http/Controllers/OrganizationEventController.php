<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Http\Requests\ListOrganizationActivitiesRequest;
use App\Organization\Http\Requests\UploadOrganizationActivityImageRequest;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Services\OrganizationAccessService;
use App\Organization\Services\OrganizationEventInput;
use App\Organization\Services\OrganizationEventService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Dashboard endpoints for events. They keep the Organization Hub's contract: the policy checks (readEvents,
 * which still allows everyone with organization.view, to read; updateSettings to write), string IDs, an
 * unpaginated list and a 200 message on delete. The newer fields, the show route and the image route are additions.
 *
 * Members (read-only access) only reach index and show. They see no drafts, no event hidden from the Hub
 * and no creator; a hidden event answers 404 exactly like a missing one.
 */
class OrganizationEventController extends Controller
{
    public function __construct(
        protected OrganizationEventService $events,
        protected OrganizationAccessService $access,
    ) {}

    public function index(ListOrganizationActivitiesRequest $request, Organization $organization): JsonResponse
    {
        Gate::authorize('readEvents', $organization);

        $membersView = $this->access->hasMemberAccessOnly($request->user(), $organization);

        $events = $this->events->all($organization, $request->status(), $request->timeframe(), $request->search(), $membersView);

        return response()->json([
            'data' => $events->map(fn (OrganizationEvent $event) => $event->toDashboardArray(withCreator: ! $membersView))->values(),
        ]);
    }

    public function show(Request $request, Organization $organization, OrganizationEvent $event): JsonResponse
    {
        Gate::authorize('readEvents', $organization);

        $membersView = $this->access->hasMemberAccessOnly($request->user(), $organization);

        if ($membersView && ! $event->isReadableByMembers()) {
            throw (new ModelNotFoundException)->setModel(OrganizationEvent::class, [$event->getKey()]);
        }

        return response()->json(['data' => $this->events->show($event)->toDashboardArray(withCreator: ! $membersView)]);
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
