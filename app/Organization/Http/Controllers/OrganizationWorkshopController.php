<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Http\Requests\ListOrganizationActivitiesRequest;
use App\Organization\Http\Requests\StoreOrganizationWorkshopRequest;
use App\Organization\Http\Requests\UpdateOrganizationWorkshopRequest;
use App\Organization\Http\Requests\UploadOrganizationActivityImageRequest;
use App\Organization\Http\Resources\OrganizationWorkshopResource;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationWorkshop;
use App\Organization\Services\OrganizationWorkshopService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class OrganizationWorkshopController extends Controller
{
    public function __construct(
        protected OrganizationWorkshopService $workshops,
    ) {}

    public function index(ListOrganizationActivitiesRequest $request, Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewWorkshops', $organization);

        return OrganizationWorkshopResource::collection($this->workshops->list(
            $organization,
            $request->status(),
            $request->timeframe(),
            $request->search(),
            $request->perPage(),
        ));
    }

    public function show(Organization $organization, OrganizationWorkshop $workshop): OrganizationWorkshopResource
    {
        Gate::authorize('viewWorkshops', $organization);

        return OrganizationWorkshopResource::make($this->workshops->show($workshop));
    }

    public function store(StoreOrganizationWorkshopRequest $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manageWorkshops', $organization);

        $workshop = $this->workshops->create($organization, $request->attributesToSave(), $request->user());

        return OrganizationWorkshopResource::make($workshop)
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        UpdateOrganizationWorkshopRequest $request,
        Organization $organization,
        OrganizationWorkshop $workshop,
    ): OrganizationWorkshopResource {
        Gate::authorize('manageWorkshops', $organization);

        return OrganizationWorkshopResource::make(
            $this->workshops->update($organization, $workshop, $request->attributesToSave(), $request->user())
        );
    }

    public function uploadImage(
        UploadOrganizationActivityImageRequest $request,
        Organization $organization,
        OrganizationWorkshop $workshop,
    ): OrganizationWorkshopResource {
        Gate::authorize('manageWorkshops', $organization);

        return OrganizationWorkshopResource::make(
            $this->workshops->replaceImage($organization, $workshop, $request->image(), $request->user())
        );
    }

    public function destroy(Request $request, Organization $organization, OrganizationWorkshop $workshop): Response
    {
        Gate::authorize('manageWorkshops', $organization);

        $this->workshops->delete($organization, $workshop, $request->user());

        return response()->noContent();
    }
}
