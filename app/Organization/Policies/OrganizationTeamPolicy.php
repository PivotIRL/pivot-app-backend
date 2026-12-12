<?php

namespace App\Organization\Policies;

use App\Models\User;
use App\Organization\Enums\OrganizationPermission;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Services\OrganizationAccessService;

class OrganizationTeamPolicy
{
    public function __construct(
        protected OrganizationAccessService $access,
    ) {}

    public function viewAny(User $user, Organization $organization): bool
    {
        return $this->access->hasPermission($user, OrganizationPermission::TEAMS_VIEW, $organization);
    }

    public function view(User $user, OrganizationTeam $team): bool
    {
        $organization = $team->organization;
        if (! $organization) {
            return false;
        }

        if ($this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $organization)) {
            return true;
        }

        return $this->access->hasPermission($user, OrganizationPermission::TEAMS_VIEW, $organization)
            && $team->hasMember($user->id);
    }

    public function create(User $user, Organization $organization): bool
    {
        return $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $organization);
    }

    public function update(User $user, OrganizationTeam $team): bool
    {
        return $team->organization !== null
            && $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $team->organization);
    }

    public function delete(User $user, OrganizationTeam $team): bool
    {
        return $team->organization !== null
            && $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $team->organization);
    }

    public function manageMembers(User $user, OrganizationTeam $team): bool
    {
        return $team->organization !== null
            && $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $team->organization);
    }
}
