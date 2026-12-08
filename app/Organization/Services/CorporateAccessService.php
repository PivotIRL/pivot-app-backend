<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Data\CorporateAccessSummary;
use App\Organization\Data\CorporateOrganizationAccess;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Repositories\Contracts\OrganizationRepositoryInterface;

/**
 * Builds the "who am I on the dashboard?" summary. All access rules stay in OrganizationAccessService.
 */
class CorporateAccessService
{
    public function __construct(
        protected OrganizationRepositoryInterface $organizations,
        protected OrganizationAccessService $access,
    ) {}

    public function summaryFor(User $user, OrganizationDashboardAccount $account): CorporateAccessSummary
    {
        $organizations = $this->organizations->connectedToUser($user->id);

        return new CorporateAccessSummary(
            user: $user,
            account: $account,
            pivotRole: $user->pivot_role,
            pivotPermissions: $user->pivot_role?->permissions() ?? [],
            organizations: $organizations
                ->filter(fn ($organization) => $this->access->canUseDashboard($user, $organization))
                ->map(fn ($organization) => new CorporateOrganizationAccess(
                    organization: $organization,
                    membership: $organization->memberships->first(),
                    roles: $this->rolesFor($user, $organization),
                    permissions: $this->access->permissionsIn($user, $organization),
                    canAccessDashboard: true,
                ))->values()->all(),
            memberships: $organizations
                ->filter(fn ($organization) => $organization->memberships->isNotEmpty())
                ->map(fn ($organization) => $organization->memberships->first()->setRelation('organization', $organization))
                ->values()
                ->all(),
        );
    }

    /**
     * Usable roles, highest first. A member with read-only access usually has no ORG_MEMBER assignment
     * (the active membership is what makes them a member), so it is listed here explicitly.
     *
     * @return list<OrganizationRole>
     */
    private function rolesFor(User $user, Organization $organization): array
    {
        $roles = $this->access->rolesIn($user, $organization);

        if ($this->access->hasMemberAccessOnly($user, $organization) && ! $roles->contains(OrganizationRole::ORG_MEMBER)) {
            $roles = $roles->push(OrganizationRole::ORG_MEMBER);
        }

        return $roles->sortByDesc(fn (OrganizationRole $role) => $role->rank())->values()->all();
    }
}
