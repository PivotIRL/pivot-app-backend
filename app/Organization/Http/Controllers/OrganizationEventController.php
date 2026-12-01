<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Http\Requests\ListOrganizationActivitiesRequest;
use App\Organization\Http\Requests\StoreOrganizationEventRequest;
use App\Organization\Http\Requests\UpdateOrganizationEventRequest;
use App\Organization\Http\Requests\UploadOrganizationActivityImageRequest;
use App\Organization\Http\Resources\OrganizationEventResource;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Services\OrganizationEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class OrganizationEventController extends Controller
{
    public function __construct(
        protected OrganizationEventService $events,
    ) {}

    public function index(ListOrganizationActivitiesRequest $request, Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewEvents', $organization);

        return OrganizationEventResource::collection($this->events->list(
            $organization,
            $request->status(),
            $request->timeframe(),
            $request->search(),
            $request->perPage(),
        ));
    }

    public function show(Organization $organization, OrganizationEvent $event): OrganizationEventResource
    {
        Gate::authorize('viewEvents', $organization);

        return OrganizationEventResource::make($this->events->show($event));
    }

    public function store(StoreOrganizationEventRequest $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manageEvents', $organization);

        $event = $this->events->create($organization, $request->attributesToSave(), $request->user());

        return OrganizationEventResource::make($event)
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        UpdateOrganizationEventRequest $request,
        Organization $organization,
        OrganizationEvent $event,
    ): OrganizationEventResource {
        Gate::authorize('manageEvents', $organization);

        return OrganizationEventResource::make(
            $this->events->update($organization, $event, $request->attributesToSave(), $request->user())
        );
    }

    public function uploadImage(
        UploadOrganizationActivityImageRequest $request,
        Organization $organization,
        OrganizationEvent $event,
    ): OrganizationEventResource {
        Gate::authorize('manageEvents', $organization);

        return OrganizationEventResource::make(
            $this->events->replaceImage($organization, $event, $request->image(), $request->user())
        );
    }

    public function destroy(Request $request, Organization $organization, OrganizationEvent $event): Response
    {
        Gate::authorize('manageEvents', $organization);

        $this->events->delete($organization, $event, $request->user());

        return response()->noContent();
    }
}
