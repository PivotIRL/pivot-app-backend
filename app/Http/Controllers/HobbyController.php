<?php

namespace App\Http\Controllers;

use App\Models\Hobby;
use App\Http\Requests\HobbyRequest;
use App\Http\Resources\HobbyResource;
use App\Organization\Services\OrganizationCategoryService;
use App\Services\HobbyService;
use Illuminate\Http\Request;

class HobbyController extends Controller
{
    public function __construct(
        protected HobbyService $hobbyService,
        protected OrganizationCategoryService $organizationCategories,
    ) {}

    public function index(Request $request)
    {
        $allowedIds = $this->organizationCategories->allowedHobbyIdsForUser($request->user());
        $hobbies = Hobby::query()
            ->with('activities')
            ->whereIn('id', $allowedIds ?: [-1])
            ->orderBy('id')
            ->get();

        return response()->json([
            HobbyResource::collection($hobbies)
        ]);
    }

    public function show(Request $request, Hobby $hobby)
    {
        $allowedIds = $this->organizationCategories->allowedHobbyIdsForUser($request->user());
        if (! in_array((int) $hobby->id, $allowedIds, true)) {
            abort(404);
        }

        $hobby->load('activities');

        return response()->json([
            new HobbyResource($hobby)
        ]);
    }

    public function store(HobbyRequest $request)
    {
        $hobby = $this->hobbyService->store($request->validated());

        return response()->json([
            new HobbyResource($hobby)
        ], 201);
    }

    public function update(HobbyRequest $request, Hobby $hobby)
    {
        $updatedHobby = $this->hobbyService->update(
            $hobby,
            $request->validated()
        );

        return response()->json([
            new HobbyResource($updatedHobby)
        ]);
    }

    public function destroy(Hobby $hobby)
    {
        $this->hobbyService->delete($hobby);

        return response()->json([
            'message' => 'Hobby deleted successfully'
        ]);
    }
}
