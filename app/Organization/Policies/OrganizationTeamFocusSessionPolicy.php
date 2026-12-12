<?php

namespace App\Organization\Policies;

use App\Models\User;
use App\Organization\Enums\OrganizationPermission;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamFocusSession;
use App\Organization\Services\OrganizationAccessService;

class OrganizationTeamFocusSessionPolicy
{
    public function __construct(
        protected OrganizationAccessService $access,
    ) {}

    public function viewForTeam(User $user, OrganizationTeam $team): bool
    {
        $organization = $team->organization;
        if (! $organization) {
            return false;
        }

        if ($this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_MANAGE, $organization)) {
            return true;
        }

        return $this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_VIEW, $organization)
            && $team->hasMember($user->id);
    }

    public function createForTeam(User $user, OrganizationTeam $team): bool
    {
        $organization = $team->organization;
        if (! $organization) {
            return false;
        }

        if ($this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_MANAGE, $organization)) {
            return true;
        }

        return $this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_VIEW, $organization)
            && $team->hasLeader($user->id);
    }

    public function view(User $user, OrganizationTeamFocusSession $session): bool
    {
        $organization = $session->organization;
        if (! $organization) {
            return false;
        }

        if ($this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_MANAGE, $organization)) {
            return true;
        }

        if (! $this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_VIEW, $organization)) {
            return false;
        }

        return $session->participants()->where('user_id', $user->id)->exists()
            || ($session->team !== null && $session->team->hasMember($user->id));
    }

    public function manage(User $user, OrganizationTeamFocusSession $session): bool
    {
        $organization = $session->organization;
        if (! $organization) {
            return false;
        }

        if ($this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_MANAGE, $organization)) {
            return true;
        }

        if (! $this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_VIEW, $organization)) {
            return false;
        }

        return (int) $session->created_by === (int) $user->id
            || ($session->team !== null && $session->team->hasLeader($user->id));
    }

    public function participate(User $user, OrganizationTeamFocusSession $session): bool
    {
        $organization = $session->organization;
        if (! $organization) {
            return false;
        }

        if (! $this->access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_VIEW, $organization)) {
            return false;
        }

        return $session->participants()->where('user_id', $user->id)->exists();
    }
}
