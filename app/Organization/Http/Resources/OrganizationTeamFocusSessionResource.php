<?php

namespace App\Organization\Http\Resources;

use App\Organization\Enums\TeamFocusParticipantRole;
use App\Organization\Models\OrganizationTeamFocusParticipant;
use App\Organization\Models\OrganizationTeamFocusSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrganizationTeamFocusSession */
class OrganizationTeamFocusSessionResource extends JsonResource
{
    public function __construct(
        $resource,
        protected ?int $viewerUserId = null,
        protected bool $canManage = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $now = now()->utc();
        $viewerId = $this->viewerUserId ?? $request->user()?->getKey();
        $participants = $this->relationLoaded('participants') ? $this->participants : collect();

        $serializedParticipants = $participants->map(
            fn (OrganizationTeamFocusParticipant $p) => self::formatParticipant($p)
        )->values()->all();

        $myParticipant = $viewerId !== null
            ? $participants->firstWhere('user_id', (int) $viewerId)
            : null;

        $urgentContactUser = $this->relationLoaded('urgentContact') ? $this->urgentContact : null;
        $creatorUser = $this->relationLoaded('creator') ? $this->creator : null;
        $activity = $this->relationLoaded('activity') ? $this->activity : null;

        $urgentContacts = $participants
            ->filter(fn (OrganizationTeamFocusParticipant $p) => $p->isUrgentContact())
            ->map(function (OrganizationTeamFocusParticipant $p) {
                $user = $p->relationLoaded('user') ? $p->user : null;

                return [
                    'user_id' => $p->user_id,
                    'name' => $user?->name,
                    'email' => $user?->email,
                    'avatar_url' => $user?->avatar_url ?? null,
                    'badge' => TeamFocusParticipantRole::URGENT_CONTACT->badge(),
                ];
            })
            ->values()
            ->all();

        if ($urgentContacts === [] && $this->urgent_contact_user_id !== null) {
            $urgentContacts = [[
                'user_id' => $this->urgent_contact_user_id,
                'name' => $urgentContactUser?->name,
                'email' => $urgentContactUser?->email,
                'avatar_url' => $urgentContactUser?->avatar_url ?? null,
                'badge' => TeamFocusParticipantRole::URGENT_CONTACT->badge(),
            ]];
        }

        $primaryUrgentContact = $urgentContacts[0] ?? [
            'user_id' => $this->urgent_contact_user_id,
            'name' => $urgentContactUser?->name,
            'email' => $urgentContactUser?->email,
            'avatar_url' => $urgentContactUser?->avatar_url ?? null,
            'badge' => TeamFocusParticipantRole::URGENT_CONTACT->badge(),
        ];

        $isViewerUrgentContact = $viewerId !== null && (
            $myParticipant?->isUrgentContact() === true
            || collect($urgentContacts)->contains(fn (array $uc) => (int) $uc['user_id'] === (int) $viewerId)
        );

        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'team_id' => $this->organization_team_id,
            'team_name' => $this->relationLoaded('team') ? $this->team?->name : null,
            'title' => $this->title,
            'status' => $this->status->value,
            'phase' => $this->phase->value,
            'version' => $this->version,
            'focus_duration_minutes' => $this->focus_duration_minutes,
            'activity_duration_minutes' => $this->activity_duration_minutes,
            'started_at' => $this->started_at?->utc()->toISOString(),
            'focus_ends_at' => $this->focus_ends_at?->utc()->toISOString(),
            'activity_started_at' => $this->activity_started_at?->utc()->toISOString(),
            'activity_ends_at' => $this->activity_ends_at?->utc()->toISOString(),
            'completed_at' => $this->completed_at?->utc()->toISOString(),
            'cancelled_at' => $this->cancelled_at?->utc()->toISOString(),
            'cancellation_reason' => $this->cancellation_reason,
            'server_time' => $now->toISOString(),
            'remaining_seconds' => $this->remainingSeconds($now),
            'created_by' => $creatorUser ? [
                'id' => $creatorUser->id,
                'name' => $creatorUser->name,
                'email' => $creatorUser->email,
                'avatar_url' => $creatorUser->avatar_url ?? null,
            ] : ['id' => $this->created_by],
            'urgent_contact' => $primaryUrgentContact,
            'urgent_contacts' => $urgentContacts,
            'urgent_instructions' => $isViewerUrgentContact ? $this->urgent_instructions : null,
            'activity' => $activity ? [
                'id' => $activity->id,
                'activity_title' => $activity->activity_title,
                'description' => $activity->description,
                'instruction' => $activity->instruction,
                'duration_minutes' => $activity->duration_minutes,
                'subcategory' => $activity->subcategory,
                'location' => $activity->location,
                'energy_level' => $activity->energy_level,
                'sensory_tags' => $activity->sensory_tags,
                'neurodivergent_friendly' => $activity->neurodivergent_friendly,
                'neurodivergent_notes' => $activity->neurodivergent_notes,
                'outcome_tag' => $activity->outcome_tag,
                'social_type' => $activity->social_type,
                'hobby' => $activity->relationLoaded('hobby') && $activity->hobby ? [
                    'id' => $activity->hobby->id,
                    'name' => $activity->hobby->name,
                    'image_url' => $activity->hobby->image_url,
                ] : null,
            ] : null,
            'participants' => $serializedParticipants,
            'my_participant' => $myParticipant ? self::formatParticipant($myParticipant) : null,
            'can_manage' => $this->canManage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function formatParticipant(OrganizationTeamFocusParticipant $participant): array
    {
        $user = $participant->relationLoaded('user') ? $participant->user : null;

        return [
            'id' => $participant->id,
            'user_id' => $participant->user_id,
            'name' => $user?->name,
            'email' => $user?->email,
            'avatar_url' => $user?->avatar_url ?? null,
            'role' => $participant->role->value,
            'is_urgent_contact' => $participant->isUrgentContact(),
            'badge' => $participant->role->badge(),
            'status' => $participant->status->value,
            'notifications_silenced' => $participant->notifications_silenced,
            'dnd_mode' => $participant->dnd_mode->value,
            'joined_at' => $participant->joined_at?->utc()->toISOString(),
            'last_seen_at' => $participant->last_seen_at?->utc()->toISOString(),
            'left_at' => $participant->left_at?->utc()->toISOString(),
            'completed_at' => $participant->completed_at?->utc()->toISOString(),
        ];
    }
}
