<?php

namespace App\Organization\Http\Resources;

use App\Organization\Enums\TeamFocusParticipantRole;
use App\Organization\Enums\TeamMemberRole;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrganizationTeam */
class OrganizationTeamResource extends JsonResource
{
    public function __construct(
        $resource,
        protected ?int $viewerUserId = null,
        protected bool $isOrgAdmin = false,
        protected bool $includeRoster = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewerId = $this->viewerUserId ?? $request->user()?->getKey();
        $members = $this->relationLoaded('members') ? $this->members : collect();
        $activeSession = $this->relationLoaded('activeFocusSession') ? $this->activeFocusSession : null;
        $activeParticipantsByUser = $activeSession && $activeSession->relationLoaded('participants')
            ? $activeSession->participants->keyBy('user_id')
            : collect();

        $myMembership = $viewerId !== null
            ? $members->firstWhere('user_id', (int) $viewerId)
            : null;
        $isTeamLeader = $myMembership?->role === TeamMemberRole::LEADER;

        $leaders = $members
            ->filter(fn (OrganizationTeamMember $m) => $m->role === TeamMemberRole::LEADER)
            ->map(fn (OrganizationTeamMember $m) => [
                'user_id' => $m->user_id,
                'name' => $m->user?->name,
                'email' => $m->user?->email,
                'avatar_url' => $m->user?->avatar_url ?? null,
            ])
            ->values()
            ->all();

        $data = [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'description' => $this->description,
            'member_count' => $this->members_count ?? $members->count(),
            'leaders' => $leaders,
            'my_team_role' => $myMembership?->role?->value,
            'can_start_focus_session' => $this->isOrgAdmin || $isTeamLeader,
            'can_manage_team' => $this->isOrgAdmin,
            'active_focus_session' => $activeSession
                ? (new OrganizationTeamFocusSessionResource(
                    $activeSession,
                    viewerUserId: $viewerId !== null ? (int) $viewerId : null,
                    canManage: $this->isOrgAdmin || $isTeamLeader || (int) $activeSession->created_by === (int) $viewerId,
                ))->toArray($request)
                : null,
            'created_at' => $this->created_at?->utc()->toISOString(),
            'updated_at' => $this->updated_at?->utc()->toISOString(),
        ];

        if ($this->includeRoster) {
            $data['members'] = $members->map(function (OrganizationTeamMember $member) use ($activeSession, $activeParticipantsByUser) {
                $participant = $activeParticipantsByUser->get($member->user_id);
                $isUrgentContact = $activeSession !== null && (
                    $participant?->isUrgentContact() === true
                    || ($activeSession->urgent_contact_user_id !== null && (int) $activeSession->urgent_contact_user_id === (int) $member->user_id)
                );

                return [
                    'id' => $member->id,
                    'user_id' => $member->user_id,
                    'name' => $member->user?->name,
                    'email' => $member->user?->email,
                    'avatar_url' => $member->user?->avatar_url ?? null,
                    'team_role' => $member->role->value,
                    'team_role_label' => $member->role->label(),
                    'joined_at' => $member->joined_at?->utc()->toISOString(),
                    'is_urgent_contact' => $isUrgentContact,
                    'urgent_contact_badge' => $isUrgentContact ? TeamFocusParticipantRole::URGENT_CONTACT->badge() : null,
                    'active_focus_status' => $participant?->status?->value,
                ];
            })->values()->all();
        }

        return $data;
    }
}
