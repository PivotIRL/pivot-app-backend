<?php

use App\Models\GroupChallengeParticipant;
use App\Models\User;
use App\Organization\Enums\OrganizationPermission;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamFocusSession;
use App\Organization\Services\OrganizationAccessService;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('user.{userId}', function ($user, int $userId) {
    return (int) $user->id === $userId;
});

Broadcast::channel('session.{sessionId}', function ($user, int $sessionId) {
    return GroupChallengeParticipant::where('session_id', $sessionId)
        ->where('user_id', $user->id)
        ->exists();
});

Broadcast::channel('org-team.{teamId}', function ($user, int $teamId) {
    if (! $user instanceof User) {
        return false;
    }

    $team = OrganizationTeam::query()->with('organization')->find($teamId);
    if (! $team || ! $team->organization) {
        return false;
    }

    /** @var OrganizationAccessService $access */
    $access = app(OrganizationAccessService::class);

    if ($access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $team->organization)) {
        return true;
    }

    return $access->hasPermission($user, OrganizationPermission::TEAMS_VIEW, $team->organization)
        && $team->hasMember((int) $user->id);
});

Broadcast::channel('org-focus-session.{sessionId}', function ($user, int $sessionId) {
    if (! $user instanceof User) {
        return false;
    }

    $session = OrganizationTeamFocusSession::query()->with(['organization', 'team'])->find($sessionId);
    if (! $session || ! $session->organization) {
        return false;
    }

    /** @var OrganizationAccessService $access */
    $access = app(OrganizationAccessService::class);

    if ($access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_MANAGE, $session->organization)) {
        return true;
    }

    if (! $access->hasPermission($user, OrganizationPermission::FOCUS_SESSIONS_VIEW, $session->organization)) {
        return false;
    }

    return $session->participants()->where('user_id', $user->id)->exists()
        || ($session->team !== null && $session->team->hasMember((int) $user->id));
});
