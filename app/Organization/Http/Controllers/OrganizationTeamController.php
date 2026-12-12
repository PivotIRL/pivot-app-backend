<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Enums\OrganizationPermission;
use App\Organization\Enums\TeamMemberRole;
use App\Organization\Http\Requests\AddOrganizationTeamMembersRequest;
use App\Organization\Http\Requests\StoreOrganizationTeamRequest;
use App\Organization\Http\Requests\UpdateOrganizationTeamMemberRoleRequest;
use App\Organization\Http\Requests\UpdateOrganizationTeamRequest;
use App\Organization\Http\Resources\OrganizationTeamResource;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Services\OrganizationAccessService;
use App\Organization\Services\OrganizationTeamFocusService;
use App\Organization\Services\OrganizationTeamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrganizationTeamController extends Controller
{
    public function __construct(
        protected OrganizationTeamService $teams,
        protected OrganizationTeamFocusService $focusSessions,
        protected OrganizationAccessService $access,
    ) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewAny', [OrganizationTeam::class, $organization]);

        $user = $request->user();
        $isOrgAdmin = $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $organization);
        $onlyForUserId = $isOrgAdmin ? null : (int) $user->id;

        $teams = $this->teams->list($organization, $onlyForUserId, $request->query('search'));

        // Sync any due active session on each team so the list reflects authoritative live state.
        foreach ($teams as $team) {
            if ($team->activeFocusSession) {
                $synced = $this->focusSessions->syncSessionState($team->activeFocusSession);
                $team->setRelation('activeFocusSession', $synced->isActive() ? $synced : null);
            }
        }

        return response()->json([
            'data' => $teams->map(fn (OrganizationTeam $team) => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $user->id,
                isOrgAdmin: $isOrgAdmin,
                includeRoster: false,
            ))->toArray($request))->values(),
        ]);
    }

    public function show(Request $request, Organization $organization, OrganizationTeam $team): JsonResponse
    {
        $team->setRelation('organization', $organization);
        Gate::authorize('view', $team);

        $team = $this->teams->loadWithRoster($team);
        if ($team->activeFocusSession) {
            $synced = $this->focusSessions->syncSessionState($team->activeFocusSession);
            $team->setRelation('activeFocusSession', $synced->isActive() ? $synced : null);
        }

        $user = $request->user();
        $isOrgAdmin = $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $organization);

        return response()->json([
            'data' => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $user->id,
                isOrgAdmin: $isOrgAdmin,
                includeRoster: true,
            ))->toArray($request),
        ]);
    }

    public function store(StoreOrganizationTeamRequest $request, Organization $organization): JsonResponse
    {
        Gate::authorize('create', [OrganizationTeam::class, $organization]);

        $team = $this->teams->create(
            organization: $organization,
            name: (string) $request->validated('name'),
            description: $request->validated('description'),
            actor: $request->user(),
            initialMembers: $request->validated('members', []),
        );

        return response()->json([
            'data' => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $request->user()->id,
                isOrgAdmin: true,
                includeRoster: true,
            ))->toArray($request),
        ], 201);
    }

    public function update(
        UpdateOrganizationTeamRequest $request,
        Organization $organization,
        OrganizationTeam $team,
    ): JsonResponse {
        $team->setRelation('organization', $organization);
        Gate::authorize('update', $team);

        $team = $this->teams->update(
            organization: $organization,
            team: $team,
            name: $request->has('name') ? (string) $request->validated('name') : null,
            description: $request->has('description') ? (string) ($request->validated('description') ?? '') : null,
            actor: $request->user(),
        );

        return response()->json([
            'data' => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $request->user()->id,
                isOrgAdmin: true,
                includeRoster: true,
            ))->toArray($request),
        ]);
    }

    public function destroy(Request $request, Organization $organization, OrganizationTeam $team): JsonResponse
    {
        $team->setRelation('organization', $organization);
        Gate::authorize('delete', $team);

        $this->teams->delete($organization, $team, $request->user());

        return response()->json(['message' => 'Team deleted.']);
    }

    public function addMembers(
        AddOrganizationTeamMembersRequest $request,
        Organization $organization,
        OrganizationTeam $team,
    ): JsonResponse {
        $team->setRelation('organization', $organization);
        Gate::authorize('manageMembers', $team);

        $team = $this->teams->addMembers(
            organization: $organization,
            team: $team,
            members: $request->validated('members'),
            actor: $request->user(),
        );

        return response()->json([
            'data' => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $request->user()->id,
                isOrgAdmin: true,
                includeRoster: true,
            ))->toArray($request),
        ]);
    }

    public function updateMemberRole(
        UpdateOrganizationTeamMemberRoleRequest $request,
        Organization $organization,
        OrganizationTeam $team,
        int $userId,
    ): JsonResponse {
        $team->setRelation('organization', $organization);
        Gate::authorize('manageMembers', $team);

        $team = $this->teams->updateMemberRole(
            organization: $organization,
            team: $team,
            userId: $userId,
            role: TeamMemberRole::from((string) $request->validated('role')),
            actor: $request->user(),
        );

        return response()->json([
            'data' => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $request->user()->id,
                isOrgAdmin: true,
                includeRoster: true,
            ))->toArray($request),
        ]);
    }

    public function removeMember(
        Request $request,
        Organization $organization,
        OrganizationTeam $team,
        int $userId,
    ): JsonResponse {
        $team->setRelation('organization', $organization);
        Gate::authorize('manageMembers', $team);

        $team = $this->teams->removeMember(
            organization: $organization,
            team: $team,
            userId: $userId,
            actor: $request->user(),
        );

        return response()->json([
            'data' => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $request->user()->id,
                isOrgAdmin: true,
                includeRoster: true,
            ))->toArray($request),
        ]);
    }
}
