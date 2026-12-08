<?php

namespace App\Organization\Policies;

use App\Models\User;
use App\Organization\Enums\OrganizationPermission;
use App\Organization\Models\Organization;
use App\Organization\Services\OrganizationAccessService;
use Illuminate\Auth\Access\Response;

/**
 * One ability per Corporate action. The role → permission matrix lives on PivotRole and OrganizationRole.
 */
class OrganizationPolicy
{
    public function __construct(
        protected OrganizationAccessService $access
    ) {}

    // Pivot-controlled abilities.

    public function viewAny(User $user): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATIONS_VIEW_ANY);
    }

    public function create(User $user): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_CREATE);
    }

    public function manageContract(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_MANAGE_CONTRACT, $organization);
    }

    public function manageAuthSettings(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_MANAGE_AUTH_SETTINGS, $organization);
    }

    public function manageReportingSettings(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_MANAGE_REPORTING_SETTINGS, $organization);
    }

    public function suspend(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_SUSPEND, $organization);
    }

    public function reactivate(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_SUSPEND, $organization);
    }

    public function override(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_OVERRIDE, $organization);
    }

    public function delete(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_REMOVE, $organization);
    }

    // Delegated abilities.

    public function view(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_VIEW, $organization);
    }

    public function updateSettings(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::ORGANIZATION_UPDATE_SETTINGS, $organization);
    }

    public function viewMembers(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::MEMBERS_VIEW, $organization);
    }

    public function manageMembers(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::MEMBERS_MANAGE, $organization);
    }

    public function manageInvitations(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::INVITATIONS_MANAGE, $organization);
    }

    public function manageDomains(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::DOMAINS_MANAGE, $organization);
    }

    public function manageCodes(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::CODES_MANAGE, $organization);
    }

    public function viewEvents(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::EVENTS_VIEW, $organization);
    }

    /**
     * Reading the event list and an event. Kept from the Organization Hub contract: organization.view
     * (Owner, Admin, Analyst, Pivot staff) still allows it; events.view adds members (read only).
     */
    public function readEvents(User $user, Organization $organization): Response
    {
        if ($this->access->hasPermission($user, OrganizationPermission::ORGANIZATION_VIEW, $organization)) {
            return Response::allow();
        }

        return $this->allows($user, OrganizationPermission::EVENTS_VIEW, $organization);
    }

    public function manageEvents(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::EVENTS_MANAGE, $organization);
    }

    public function viewWorkshops(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::WORKSHOPS_VIEW, $organization);
    }

    public function manageWorkshops(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::WORKSHOPS_MANAGE, $organization);
    }

    /**
     * Reading notices. organization.view (Owner, Admin, Analyst, Pivot staff) still allows it, as before;
     * notices.view adds members (read only). A refusal keeps the message it always had.
     */
    public function readNotices(User $user, Organization $organization): Response
    {
        return $this->access->hasPermission($user, OrganizationPermission::ORGANIZATION_VIEW, $organization)
            || $this->access->hasPermission($user, OrganizationPermission::NOTICES_VIEW, $organization)
                ? Response::allow()
                : Response::deny(OrganizationPermission::ORGANIZATION_VIEW->deniedMessage());
    }

    /**
     * Creating, editing and deleting notices. notices.manage is held by exactly the roles that hold
     * organization.settings.update (Super Admin, Owner, Admin), which these routes used before. A refusal
     * keeps the settings message the routes always returned.
     */
    public function manageNotices(User $user, Organization $organization): Response
    {
        return $this->access->hasPermission($user, OrganizationPermission::NOTICES_MANAGE, $organization)
            ? Response::allow()
            : Response::deny(OrganizationPermission::ORGANIZATION_UPDATE_SETTINGS->deniedMessage());
    }

    public function viewReports(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::REPORTS_VIEW, $organization);
    }

    public function viewAuditLogs(User $user, Organization $organization): Response
    {
        return $this->allows($user, OrganizationPermission::AUDIT_LOGS_VIEW, $organization);
    }

    private function allows(User $user, OrganizationPermission $permission, ?Organization $organization = null): Response
    {
        return $this->access->hasPermission($user, $permission, $organization)
            ? Response::allow()
            : Response::deny($permission->deniedMessage());
    }
}
