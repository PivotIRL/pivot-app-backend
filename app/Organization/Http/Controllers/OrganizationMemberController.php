<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Http\Requests\ListOrganizationMembersRequest;
use App\Organization\Http\Requests\MembershipActionRequest;
use App\Organization\Http\Requests\UpdateOrganizationMemberRequest;
use App\Organization\Http\Resources\OrganizationMembershipResource;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Repositories\Contracts\OrganizationRoleAssignmentRepositoryInterface;
use App\Organization\Services\MembershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class OrganizationMemberController extends Controller
{
    public function __construct(
        protected MembershipService $memberships,
    ) {}

    public function index(ListOrganizationMembersRequest $request, Organization $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewMembers', $organization);

        return OrganizationMembershipResource::collection(
            $this->memberships->list($organization, $request->status(), $request->perPage())
        );
    }

    public function show(
        Organization $organization,
        OrganizationMembership $membership,
        OrganizationRoleAssignmentRepositoryInterface $roleAssignments,
    ): JsonResponse {
        Gate::authorize('viewMembers', $organization);

        $membership->setActiveRoles(
            $roleAssignments->activeRolesFor($membership->user_id, $organization->id),
        );

        return response()->json([
            'data' => [
                'status' => $membership->status->value,
                'joined_via' => $membership->joined_via?->value,
                'joined_at' => $membership->joined_at?->utc()->toISOString(),
                'activated_at' => $membership->activated_at?->utc()->toISOString(),
                'role' => $membership->activeRoles->first()->value,
                'seat_used' => $membership->status === MembershipStatus::ACTIVE,
                'expires_at' => $membership->expires_at?->toDateString(),
            ],
        ]);
    }

    public function suspend(
        MembershipActionRequest $request,
        Organization $organization,
        OrganizationMembership $membership,
    ): OrganizationMembershipResource {
        $this->authorizeManage($organization, $membership);

        return OrganizationMembershipResource::make(
            $this->memberships->suspend($membership, $request->reason(), $request->user())
        );
    }

    public function restore(
        Request $request,
        Organization $organization,
        OrganizationMembership $membership,
    ): OrganizationMembershipResource {
        $this->authorizeManage($organization, $membership);

        return OrganizationMembershipResource::make(
            $this->memberships->restore($membership, $request->user())
        );
    }

    public function destroy(
        MembershipActionRequest $request,
        Organization $organization,
        OrganizationMembership $membership,
    ): OrganizationMembershipResource {
        $this->authorizeManage($organization, $membership);

        return OrganizationMembershipResource::make(
            $this->memberships->deactivate($membership, $request->reason(), $request->user())
        );
    }

    public function update(
        UpdateOrganizationMemberRequest $request,
        Organization $organization,
        OrganizationMembership $membership,
    ): OrganizationMembershipResource {
        $this->authorizeManage($organization, $membership);

        return OrganizationMembershipResource::make(
            $this->memberships->updateMember($membership, $request->memberName(), $request->user())
        );
    }

    // Permanent delete of a membership in any status (roles and pending invitation revoked, audit kept).
    public function remove(
        Request $request,
        Organization $organization,
        OrganizationMembership $membership,
    ): JsonResponse {
        $this->authorizeManage($organization, $membership);

        $this->memberships->remove($membership, $request->user());

        return response()->json(['message' => 'Member removed.']);
    }

    private function authorizeManage(Organization $organization, OrganizationMembership $membership): void
    {
        $membership->setRelation('organization', $organization);

        Gate::authorize('manage', $membership);
    }
}
