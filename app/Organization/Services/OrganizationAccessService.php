<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationPermission;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Models\Organization;
use App\Organization\Repositories\Contracts\OrganizationMembershipRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationRoleAssignmentRepositoryInterface;
use Illuminate\Support\Collection;

/**
 * Answers "who can do this?" for the Corporate module.
 * Global Pivot roles apply everywhere; organization roles apply only inside their own organization.
 */
class OrganizationAccessService
{
    public function __construct(
        protected OrganizationRoleAssignmentRepositoryInterface $roleAssignments,
        protected OrganizationMembershipRepositoryInterface $memberships,
        protected OrganizationRepositoryInterface $organizations,
    ) {}

    /**
     * @return Collection<int, OrganizationRole>
     */
    public function rolesIn(User $user, Organization $organization): Collection
    {
        // A member who is not active keeps their role assignments but cannot use them until restored.
        // A role with no membership row stays usable: the first-owner flow assigns ORG_OWNER before joining.
        $membership = $this->memberships->findFor($organization->id, $user->id);

        if ($membership && $membership->status !== MembershipStatus::ACTIVE) {
            return collect();
        }

        return $this->roleAssignments->activeRolesFor($user->id, $organization->id);
    }

    /**
     * Whether the user has any link to the organization: a membership row in any status, or an active role.
     * Users with no link are told the organization was not found, so they cannot learn which IDs exist.
     */
    public function hasAnyRelationshipWith(User $user, Organization $organization): bool
    {
        return $this->memberships->findFor($organization->id, $user->id) !== null
            || $this->roleAssignments->activeRolesFor($user->id, $organization->id)->isNotEmpty();
    }

    public function highestRoleIn(User $user, Organization $organization): ?OrganizationRole
    {
        return $this->rolesIn($user, $organization)
            ->sortByDesc(fn (OrganizationRole $role) => $role->rank())
            ->first();
    }

    /**
     * The highest role the user holds, even while their membership is suspended (used to rank targets).
     */
    public function highestAssignedRoleIn(User $user, Organization $organization): ?OrganizationRole
    {
        return $this->roleAssignments->activeRolesFor($user->id, $organization->id)
            ->sortByDesc(fn (OrganizationRole $role) => $role->rank())
            ->first();
    }

    public function hasPermission(User $user, OrganizationPermission $permission, ?Organization $organization = null): bool
    {
        if ($user->pivot_role?->grants($permission)) {
            return true;
        }

        if ($organization === null || ! $this->allowsDelegatedAdministration($organization)) {
            return false;
        }

        return $this->permissionRolesIn($user, $organization)
            ->contains(fn (OrganizationRole $role) => $role->grants($permission));
    }

    /**
     * Read-only member access: an active member who is not Pivot staff and holds no administrative role
     * here. Such a user may only use the member routes (events, workshops and notices, read only), sees no
     * drafts, no creator details, and only published, unexpired notices.
     */
    public function hasMemberAccessOnly(User $user, Organization $organization): bool
    {
        if ($user->isPivotStaff() || ! $this->memberships->isActiveMember($organization->id, $user->id)) {
            return false;
        }

        return ! $this->rolesIn($user, $organization)
            ->contains(fn (OrganizationRole $role) => $role->isAdministrative());
    }

    /**
     * Should the workshop list show only published workshops, without creator details? True for anyone
     * who may read workshops but cannot manage them and is not Pivot staff (a member, an analyst).
     */
    public function hasPublishedWorkshopsOnly(User $user, Organization $organization): bool
    {
        return ! $user->isPivotStaff()
            && ! $this->hasPermission($user, OrganizationPermission::WORKSHOPS_MANAGE, $organization);
    }

    /**
     * Can the user enter this organization's admin scope at all (before any action-level policy check)?
     */
    public function canEnterTenant(User $user, Organization $organization): bool
    {
        if ($user->isPivotStaff()) {
            return true;
        }

        return $this->rolesIn($user, $organization)
            ->contains(fn (OrganizationRole $role) => $role->isAdministrative());
    }

    /**
     * Only active or pending organizations have delegated rights. Suspended, expired and removed
     * organizations lose them until reactivated or renewed. Pivot staff keep theirs.
     */
    public function allowsDelegatedAdministration(Organization $organization): bool
    {
        return in_array($organization->status, [OrganizationStatus::ACTIVE, OrganizationStatus::PENDING], true)
            && ! $organization->trashed();
    }

    /**
     * Would the tenant middleware let this user into the organization's dashboard routes right now?
     * Administrators get every route their permissions allow; members only the read-only member routes.
     */
    public function canUseDashboard(User $user, Organization $organization): bool
    {
        return $this->canAdministerInDashboard($user, $organization)
            || $this->canUseMemberDashboard($user, $organization);
    }

    /**
     * Can the user use the Organization Dashboard at all right now? Checked at login and on every request.
     */
    public function hasDashboardAccess(User $user): bool
    {
        return $this->hasAdministrativeDashboardAccess($user) || $this->hasMemberDashboardAccess($user);
    }

    /**
     * Dashboard access through a Pivot role or an administrative organization role (Owner, Admin, Analyst).
     * These are the users who are sent sign-in details or setup links.
     */
    public function hasAdministrativeDashboardAccess(User $user): bool
    {
        if ($user->isPivotStaff()) {
            return true;
        }

        return $this->organizations->withAdministrativeRoleHeldBy($user->id)
            ->contains(fn (Organization $organization) => $this->canAdministerInDashboard($user, $organization));
    }

    /**
     * Read-only member access to the dashboard. A user is active in at most one organization.
     */
    public function hasMemberDashboardAccess(User $user): bool
    {
        $organization = $this->memberships->findActiveForUser($user->id)?->organization;

        return $organization !== null && $this->canUseMemberDashboard($user, $organization);
    }

    private function canAdministerInDashboard(User $user, Organization $organization): bool
    {
        if ($user->isPivotStaff()) {
            return true;
        }

        return $this->allowsDelegatedAdministration($organization) && $this->canEnterTenant($user, $organization);
    }

    private function canUseMemberDashboard(User $user, Organization $organization): bool
    {
        return $this->allowsDelegatedAdministration($organization) && $this->hasMemberAccessOnly($user, $organization);
    }

    /**
     * Every permission hasPermission() would grant in this organization, without a query per permission.
     *
     * @return list<OrganizationPermission>
     */
    public function permissionsIn(User $user, Organization $organization): array
    {
        $roles = $this->allowsDelegatedAdministration($organization)
            ? $this->permissionRolesIn($user, $organization)
            : collect();

        return array_values(array_filter(
            OrganizationPermission::cases(),
            fn (OrganizationPermission $permission) => $user->pivot_role?->grants($permission)
                || $roles->contains(fn (OrganizationRole $role) => $role->grants($permission)),
        ));
    }

    /**
     * The roles whose permissions apply here. Anyone holding an administrative role keeps exactly those
     * roles' permissions, so an ORG_MEMBER assignment or the membership itself adds nothing to an Owner,
     * Admin or Analyst. Otherwise an active member gets ORG_MEMBER's read-only permissions; ORG_MEMBER is
     * usually not stored as an assignment, the active membership is what makes someone a member.
     *
     * @return Collection<int, OrganizationRole>
     */
    private function permissionRolesIn(User $user, Organization $organization): Collection
    {
        $administrative = $this->rolesIn($user, $organization)
            ->filter(fn (OrganizationRole $role) => $role->isAdministrative())
            ->values();

        if ($administrative->isNotEmpty()) {
            return $administrative;
        }

        return $this->memberships->isActiveMember($organization->id, $user->id)
            ? collect([OrganizationRole::ORG_MEMBER])
            : collect();
    }
}
