<?php

namespace App\Organization\Services;

use App\Models\Activity;
use App\Models\FocusSessionLogs;
use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\AuditActorType;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationCategoryScope;
use App\Organization\Enums\TeamFocusDndMode;
use App\Organization\Enums\TeamFocusParticipantRole;
use App\Organization\Enums\TeamFocusParticipantStatus;
use App\Organization\Enums\TeamFocusPhase;
use App\Organization\Enums\TeamFocusSessionStatus;
use App\Organization\Events\TeamFocusParticipantUpdated;
use App\Organization\Events\TeamFocusPhaseChanged;
use App\Organization\Events\TeamFocusSessionCancelled;
use App\Organization\Events\TeamFocusSessionCompleted;
use App\Organization\Events\TeamFocusSessionStarted;
use App\Organization\Events\TeamFocusUrgentContactUpdated;
use App\Organization\Http\Resources\OrganizationTeamFocusSessionResource;
use App\Organization\Jobs\AdvanceTeamFocusSessionJob;
use App\Organization\Jobs\SendTeamFocusNotificationJob;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamFocusParticipant;
use App\Organization\Models\OrganizationTeamFocusSession;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OrganizationTeamFocusService
{
    public const DEFAULT_FOCUS_DURATION_MINUTES = 45;

    public const MIN_ACTIVITY_DURATION_MINUTES = 15;

    public const MAX_ACTIVITY_DURATION_MINUTES = 20;

    public const HEARTBEAT_STALE_SECONDS = 90;

    public function __construct(
        protected AuditLogger $audit,
        protected OrganizationCategoryService $organizationCategories,
    ) {}

    /**
     * @param  array{
     *   title?: ?string,
     *   focus_duration_minutes?: int,
     *   activity_duration_minutes?: int,
     *   activity_id: int,
     *   urgent_contact_user_id?: ?int,
     *   urgent_contact_user_ids?: list<int>,
     *   urgent_instructions?: ?string,
     *   participant_user_ids: list<int>
     * }  $data
     */
    public function createAndStart(
        Organization $organization,
        OrganizationTeam $team,
        User $actor,
        array $data,
    ): OrganizationTeamFocusSession {
        $focusMinutes = (int) ($data['focus_duration_minutes'] ?? self::DEFAULT_FOCUS_DURATION_MINUTES);
        $activityMinutes = (int) ($data['activity_duration_minutes'] ?? self::MIN_ACTIVITY_DURATION_MINUTES);
        $urgentContactIds = array_values(array_unique(array_filter(
            array_map(
                'intval',
                isset($data['urgent_contact_user_ids']) && is_array($data['urgent_contact_user_ids']) && $data['urgent_contact_user_ids'] !== []
                    ? $data['urgent_contact_user_ids']
                    : [(int) ($data['urgent_contact_user_id'] ?? 0)]
            ),
            fn (int $id) => $id > 0,
        )));

        $primaryUrgentContactId = $urgentContactIds[0] ?? null;
        $urgentInstructions = isset($data['urgent_instructions']) && trim((string) $data['urgent_instructions']) !== ''
            ? trim((string) $data['urgent_instructions'])
            : null;
        $activityId = (int) $data['activity_id'];

        $participantIds = array_values(array_unique(array_merge(
            array_map('intval', $data['participant_user_ids']),
            $urgentContactIds,
            [(int) $actor->id],
        )));

        // If the actor is an Org Admin who is not a roster member of this team, only require roster
        // membership for the explicitly selected participants + urgent contacts.
        $teamMemberIds = $team->members()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $requiredTeamMemberIds = array_values(array_unique(array_merge(
            array_map('intval', $data['participant_user_ids']),
            $urgentContactIds,
        )));

        if (array_diff($requiredTeamMemberIds, $teamMemberIds) !== []) {
            throw ValidationException::withMessages([
                'participant_user_ids' => ['All selected participants and Urgent Contacts must belong to this team.'],
            ]);
        }

        if (! in_array((int) $actor->id, $teamMemberIds, true)) {
            $participantIds = $requiredTeamMemberIds;
        }

        // Verify all participants hold active organization memberships.
        $activeOrgUserIds = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->whereIn('user_id', $participantIds)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (array_diff($participantIds, $activeOrgUserIds) !== []) {
            throw ValidationException::withMessages([
                'participant_user_ids' => ['All participants and Urgent Contacts must be active members of the organization.'],
            ]);
        }

        // Sync any stale active session on this team first so an already-finished session does not block starting a new one.
        $existingActive = OrganizationTeamFocusSession::query()
            ->where('organization_team_id', $team->id)
            ->where('status', TeamFocusSessionStatus::ACTIVE->value)
            ->first();

        if ($existingActive) {
            $existingActive = $this->syncSessionState($existingActive);
            if ($existingActive->isActive()) {
                throw new ConflictHttpException('This team already has an active Team Focus Session.');
            }
        }

        $activity = Activity::query()->with('hobby')->find($activityId);
        if (! $activity) {
            throw ValidationException::withMessages([
                'activity_id' => ['Selected follow-up activity was not found.'],
            ]);
        }

        if (! $this->organizationCategories->isActivityAllowedForFocusSession($organization, $activity)) {
            throw ValidationException::withMessages([
                'activity_id' => ['Selected follow-up activity is not available for this organization\'s focus sessions.'],
            ]);
        }

        $now = now()->utc();
        $focusEndsAt = $now->copy()->addMinutes($focusMinutes);
        $title = isset($data['title']) && trim((string) $data['title']) !== ''
            ? trim((string) $data['title'])
            : "{$team->name} Focus Session";

        try {
            $session = DB::transaction(function () use (
                $organization,
                $team,
                $actor,
                $primaryUrgentContactId,
                $urgentContactIds,
                $urgentInstructions,
                $activity,
                $title,
                $focusMinutes,
                $activityMinutes,
                $now,
                $focusEndsAt,
                $participantIds,
            ) {
                $session = OrganizationTeamFocusSession::query()->create([
                    'organization_id' => $organization->id,
                    'organization_team_id' => $team->id,
                    'created_by' => $actor->id,
                    'urgent_contact_user_id' => $primaryUrgentContactId,
                    'urgent_instructions' => $urgentInstructions,
                    'activity_id' => $activity->id,
                    'title' => $title,
                    'status' => TeamFocusSessionStatus::ACTIVE,
                    'phase' => TeamFocusPhase::FOCUS,
                    'focus_duration_minutes' => $focusMinutes,
                    'activity_duration_minutes' => $activityMinutes,
                    'started_at' => $now,
                    'focus_ends_at' => $focusEndsAt,
                    'version' => 1,
                ]);

                foreach ($participantIds as $userId) {
                    $isUrgent = in_array($userId, $urgentContactIds, true);
                    $isCreator = $userId === (int) $actor->id;

                    OrganizationTeamFocusParticipant::query()->create([
                        'focus_session_id' => $session->id,
                        'user_id' => $userId,
                        'role' => $isUrgent
                            ? TeamFocusParticipantRole::URGENT_CONTACT
                            : TeamFocusParticipantRole::PARTICIPANT,
                        'status' => $isCreator
                            ? TeamFocusParticipantStatus::ACTIVE
                            : TeamFocusParticipantStatus::NOTIFIED,
                        'notifications_silenced' => false,
                        'dnd_mode' => $isUrgent
                            ? TeamFocusDndMode::EXEMPT_URGENT_CONTACT
                            : TeamFocusDndMode::PENDING,
                        'joined_at' => $isCreator ? $now : null,
                        'last_seen_at' => $isCreator ? $now : null,
                    ]);
                }

                $this->audit->record(
                    action: AuditAction::TEAM_FOCUS_SESSION_STARTED,
                    organization: $organization,
                    target: $session,
                    metadata: [
                        'team_id' => $team->id,
                        'team_name' => $team->name,
                        'focus_duration_minutes' => $focusMinutes,
                        'activity_duration_minutes' => $activityMinutes,
                        'activity_id' => $activity->id,
                        'urgent_contact_user_id' => $primaryUrgentContactId,
                        'urgent_contact_user_ids' => $urgentContactIds,
                        'has_urgent_instructions' => $urgentInstructions !== null,
                        'participant_count' => count($participantIds),
                    ],
                    actor: $actor,
                );

                return $session;
            });
        } catch (QueryException $e) {
            if ($this->isActiveSessionConflict($e)) {
                throw new ConflictHttpException('This team already has an active Team Focus Session.');
            }
            throw $e;
        }

        $session = $this->loadFullSession($session);

        $this->dispatchJobSafely(
            fn () => AdvanceTeamFocusSessionJob::dispatch($session->id)->delay($focusEndsAt),
            AdvanceTeamFocusSessionJob::class,
        );

        $payload = $this->serializeForBroadcast($session);
        $this->dispatchBroadcastSafely(new TeamFocusSessionStarted(
            teamId: $team->id,
            participantUserIds: $participantIds,
            payload: $payload,
        ));

        $this->queueStartNotifications($session, $actor);

        return $session;
    }

    /**
     * Atomically advances a session's phase if its server-authoritative end timestamp has elapsed.
     */
    public function syncSessionState(OrganizationTeamFocusSession $session): OrganizationTeamFocusSession
    {
        if (! $session->isActive()) {
            return $this->loadFullSession($session);
        }

        $now = now()->utc();
        $needsFocusTransition = $session->phase === TeamFocusPhase::FOCUS
            && $session->focus_ends_at !== null
            && $now->greaterThanOrEqualTo($session->focus_ends_at);
        $needsActivityCompletion = $session->phase === TeamFocusPhase::ACTIVITY
            && $session->activity_ends_at !== null
            && $now->greaterThanOrEqualTo($session->activity_ends_at);

        if (! $needsFocusTransition && ! $needsActivityCompletion) {
            return $this->loadFullSession($session);
        }

        $transitionedToActivity = false;
        $transitionedToCompleted = false;
        $activityEndsAtForJob = null;

        $updated = DB::transaction(function () use (
            $session,
            $now,
            &$transitionedToActivity,
            &$transitionedToCompleted,
            &$activityEndsAtForJob,
        ) {
            /** @var OrganizationTeamFocusSession|null $locked */
            $locked = OrganizationTeamFocusSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();

            if (! $locked || ! $locked->isActive()) {
                return $locked ?? $session;
            }

            if ($locked->phase === TeamFocusPhase::FOCUS && $locked->focus_ends_at && $now->greaterThanOrEqualTo($locked->focus_ends_at)) {
                $activityStartedAt = $locked->focus_ends_at->copy()->utc();
                $activityEndsAt = $activityStartedAt->copy()->addMinutes($locked->activity_duration_minutes);

                $locked->forceFill([
                    'phase' => TeamFocusPhase::ACTIVITY,
                    'activity_started_at' => $activityStartedAt,
                    'activity_ends_at' => $activityEndsAt,
                    'version' => $locked->version + 1,
                ])->save();

                $transitionedToActivity = true;
                $activityEndsAtForJob = $activityEndsAt;

                $this->audit->record(
                    action: AuditAction::TEAM_FOCUS_SESSION_PHASE_CHANGED,
                    organization: $locked->organization_id,
                    target: $locked,
                    metadata: ['phase' => TeamFocusPhase::ACTIVITY->value],
                    actor: null,
                    actorType: AuditActorType::SYSTEM,
                );
            }

            // If enough time elapsed that even the activity phase already finished, complete immediately in the same lock.
            if ($locked->phase === TeamFocusPhase::ACTIVITY && $locked->activity_ends_at && $now->greaterThanOrEqualTo($locked->activity_ends_at)) {
                $completedAt = $locked->activity_ends_at->copy()->utc();

                $locked->forceFill([
                    'status' => TeamFocusSessionStatus::COMPLETED,
                    'phase' => TeamFocusPhase::COMPLETED,
                    'completed_at' => $completedAt,
                    'version' => $locked->version + 1,
                ])->save();

                OrganizationTeamFocusParticipant::query()
                    ->where('focus_session_id', $locked->id)
                    ->whereIn('status', [
                        TeamFocusParticipantStatus::NOTIFIED->value,
                        TeamFocusParticipantStatus::ACTIVE->value,
                        TeamFocusParticipantStatus::DISCONNECTED->value,
                    ])
                    ->update([
                        'status' => TeamFocusParticipantStatus::COMPLETED->value,
                        'completed_at' => $completedAt,
                        'notifications_silenced' => false,
                    ]);

                $this->recordFocusSessionLogs($locked, $completedAt);

                $transitionedToCompleted = true;
                $transitionedToActivity = false;

                $this->audit->record(
                    action: AuditAction::TEAM_FOCUS_SESSION_COMPLETED,
                    organization: $locked->organization_id,
                    target: $locked,
                    metadata: ['team_id' => $locked->organization_team_id],
                    actor: null,
                    actorType: AuditActorType::SYSTEM,
                );
            }

            return $locked;
        });

        $updated = $this->loadFullSession($updated);
        $payload = $this->serializeForBroadcast($updated);

        if ($transitionedToActivity && $activityEndsAtForJob !== null) {
            $this->dispatchJobSafely(
                fn () => AdvanceTeamFocusSessionJob::dispatch($updated->id)->delay($activityEndsAtForJob),
                AdvanceTeamFocusSessionJob::class,
            );

            $this->dispatchBroadcastSafely(new TeamFocusPhaseChanged(
                sessionId: $updated->id,
                teamId: $updated->organization_team_id,
                payload: $payload,
            ));

            $activeUserIds = $updated->participants
                ->whereNotIn('status', [TeamFocusParticipantStatus::LEFT])
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $activityTitle = $updated->activity?->activity_title ?? 'IRL Recovery Activity';
            $this->dispatchJobSafely(
                fn () => SendTeamFocusNotificationJob::dispatch(
                    userIds: $activeUserIds,
                    title: 'Focus Complete — Time for IRL Activity',
                    body: "Transitioning directly to {$activityTitle} ({$updated->activity_duration_minutes} min).",
                    data: [
                        'type' => 'ORG_FOCUS_PHASE_CHANGED',
                        'session_id' => $updated->id,
                        'team_id' => $updated->organization_team_id,
                        'phase' => TeamFocusPhase::ACTIVITY->value,
                    ],
                    tag: "org_focus_{$updated->id}",
                ),
                SendTeamFocusNotificationJob::class,
            );
        }

        if ($transitionedToCompleted) {
            $this->dispatchBroadcastSafely(new TeamFocusSessionCompleted(
                sessionId: $updated->id,
                teamId: $updated->organization_team_id,
                payload: $payload,
            ));

            $completedUserIds = $updated->participants
                ->where('status', TeamFocusParticipantStatus::COMPLETED)
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $this->dispatchJobSafely(
                fn () => SendTeamFocusNotificationJob::dispatch(
                    userIds: $completedUserIds,
                    title: 'Team Focus Session Completed',
                    body: 'Great work! Your session has ended — notifications are restored and you can return to normal work.',
                    data: [
                        'type' => 'ORG_FOCUS_SESSION_COMPLETED',
                        'session_id' => $updated->id,
                        'team_id' => $updated->organization_team_id,
                        'phase' => TeamFocusPhase::COMPLETED->value,
                    ],
                    tag: "org_focus_{$updated->id}",
                ),
                SendTeamFocusNotificationJob::class,
            );
        }

        return $updated;
    }

    public function join(
        OrganizationTeamFocusSession $session,
        User $user,
        ?string $dndMode = null,
    ): OrganizationTeamFocusSession {
        $session = $this->syncSessionState($session);
        if (! $session->isActive()) {
            throw new ConflictHttpException('This Team Focus Session is no longer active.');
        }

        $participant = $this->requireParticipant($session, $user);
        $now = now()->utc();

        [$resolvedDndMode, $silenced] = $this->resolveDndUpdate($participant, $dndMode);

        $participant->forceFill([
            'status' => TeamFocusParticipantStatus::ACTIVE,
            'joined_at' => $participant->joined_at ?? $now,
            'last_seen_at' => $now,
            'left_at' => null,
            'dnd_mode' => $resolvedDndMode,
            'notifications_silenced' => $silenced,
        ])->save();

        $session->increment('version');
        $session = $this->loadFullSession($session->fresh());

        $this->broadcastParticipantUpdate($session, $participant->fresh('user'));

        return $session;
    }

    public function heartbeat(
        OrganizationTeamFocusSession $session,
        User $user,
        ?string $dndMode = null,
    ): OrganizationTeamFocusSession {
        $session = $this->syncSessionState($session);
        if (! $session->isActive()) {
            return $session;
        }

        $participant = $this->requireParticipant($session, $user);
        $now = now()->utc();

        $previousStatus = $participant->status;
        $previousDnd = $participant->dnd_mode;
        [$resolvedDndMode, $silenced] = $this->resolveDndUpdate($participant, $dndMode);

        $nextStatus = $participant->status === TeamFocusParticipantStatus::LEFT
            ? TeamFocusParticipantStatus::LEFT
            : TeamFocusParticipantStatus::ACTIVE;

        $participant->forceFill([
            'status' => $nextStatus,
            'joined_at' => $participant->joined_at ?? ($nextStatus === TeamFocusParticipantStatus::ACTIVE ? $now : null),
            'last_seen_at' => $now,
            'dnd_mode' => $resolvedDndMode,
            'notifications_silenced' => $silenced,
        ])->save();

        if ($previousStatus !== $nextStatus || $previousDnd !== $resolvedDndMode) {
            $session->increment('version');
            $session = $this->loadFullSession($session->fresh());
            $this->broadcastParticipantUpdate($session, $participant->fresh('user'));

            return $session;
        }

        return $this->loadFullSession($session);
    }

    public function leave(OrganizationTeamFocusSession $session, User $user): OrganizationTeamFocusSession
    {
        $session = $this->syncSessionState($session);
        if (! $session->isActive()) {
            return $session;
        }

        $participant = $this->requireParticipant($session, $user);
        $now = now()->utc();

        $participant->forceFill([
            'status' => TeamFocusParticipantStatus::LEFT,
            'left_at' => $now,
            'notifications_silenced' => false,
        ])->save();

        $session->increment('version');
        $session = $this->loadFullSession($session->fresh());

        $this->broadcastParticipantUpdate($session, $participant->fresh('user'));

        return $session;
    }

    /**
     * @param  list<int>|int  $newUrgentContactUserIds
     */
    public function reassignUrgentContact(
        OrganizationTeamFocusSession $session,
        array|int $newUrgentContactUserIds,
        User $actor,
        ?string $urgentInstructions = null,
        bool $updateInstructions = false,
    ): OrganizationTeamFocusSession {
        $session = $this->syncSessionState($session);
        if (! $session->isActive()) {
            throw new ConflictHttpException('Cannot reassign Urgent Contact on an inactive session.');
        }

        $targetIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($newUrgentContactUserIds) ? $newUrgentContactUserIds : [$newUrgentContactUserIds]),
            fn (int $id) => $id > 0,
        )));

        if ($targetIds !== []) {
            $teamMemberIds = $session->team()->first()?->members()->pluck('user_id')->map(fn ($id) => (int) $id)->all() ?? [];
            if (array_diff($targetIds, $teamMemberIds) !== []) {
                throw ValidationException::withMessages([
                    'urgent_contact_user_ids' => ['Every nominated Urgent Contact must be a member of this team.'],
                ]);
            }
        }

        $previousUrgentIds = OrganizationTeamFocusParticipant::query()
            ->where('focus_session_id', $session->id)
            ->where('role', TeamFocusParticipantRole::URGENT_CONTACT->value)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $normalizedInstructions = $urgentInstructions !== null && trim($urgentInstructions) !== ''
            ? trim($urgentInstructions)
            : null;
        $instructionsChanged = $updateInstructions && $normalizedInstructions !== $session->urgent_instructions;
        $primaryUrgentId = $targetIds[0] ?? null;

        DB::transaction(function () use (
            $session,
            $previousUrgentIds,
            $targetIds,
            $primaryUrgentId,
            $normalizedInstructions,
            $updateInstructions,
            $actor,
        ) {
            $demotedIds = array_values(array_diff($previousUrgentIds, $targetIds));
            if ($demotedIds !== []) {
                OrganizationTeamFocusParticipant::query()
                    ->where('focus_session_id', $session->id)
                    ->whereIn('user_id', $demotedIds)
                    ->update([
                        'role' => TeamFocusParticipantRole::PARTICIPANT->value,
                        'dnd_mode' => TeamFocusDndMode::PENDING->value,
                    ]);
            }

            foreach ($targetIds as $targetUserId) {
                $existing = OrganizationTeamFocusParticipant::query()
                    ->where('focus_session_id', $session->id)
                    ->where('user_id', $targetUserId)
                    ->first();

                if ($existing) {
                    $existing->forceFill([
                        'role' => TeamFocusParticipantRole::URGENT_CONTACT,
                        'dnd_mode' => TeamFocusDndMode::EXEMPT_URGENT_CONTACT,
                        'notifications_silenced' => false,
                        'status' => $existing->status === TeamFocusParticipantStatus::LEFT
                            ? TeamFocusParticipantStatus::NOTIFIED
                            : $existing->status,
                        'left_at' => null,
                    ])->save();
                } else {
                    OrganizationTeamFocusParticipant::query()->create([
                        'focus_session_id' => $session->id,
                        'user_id' => $targetUserId,
                        'role' => TeamFocusParticipantRole::URGENT_CONTACT,
                        'status' => TeamFocusParticipantStatus::NOTIFIED,
                        'notifications_silenced' => false,
                        'dnd_mode' => TeamFocusDndMode::EXEMPT_URGENT_CONTACT,
                    ]);
                }
            }

            $updates = [
                'urgent_contact_user_id' => $primaryUrgentId,
                'version' => $session->version + 1,
            ];
            if ($updateInstructions) {
                $updates['urgent_instructions'] = $normalizedInstructions;
            }
            $session->forceFill($updates)->save();

            $this->audit->record(
                action: AuditAction::TEAM_FOCUS_URGENT_CONTACT_REASSIGNED,
                organization: $session->organization_id,
                target: $session,
                metadata: [
                    'previous_urgent_contact_user_ids' => $previousUrgentIds,
                    'urgent_contact_user_id' => $primaryUrgentId,
                    'urgent_contact_user_ids' => $targetIds,
                    'has_urgent_instructions' => $session->urgent_instructions !== null,
                ],
                actor: $actor,
            );
        });

        $session = $this->loadFullSession($session->fresh());

        $this->dispatchBroadcastSafely(new TeamFocusUrgentContactUpdated(
            sessionId: $session->id,
            teamId: $session->organization_team_id,
            newUrgentContactUserIds: $targetIds,
            payload: $this->serializeForBroadcast($session),
        ));

        // Notify newly nominated Urgent Contacts — or all current Urgent Contacts if urgent instructions were updated.
        $newlyAssignedIds = array_values(array_diff($targetIds, $previousUrgentIds));
        $notifyUserIds = $instructionsChanged
            ? $targetIds
            : ($newlyAssignedIds !== [] ? $newlyAssignedIds : $targetIds);

        if ($notifyUserIds !== []) {
            $effectiveInstructions = $session->urgent_instructions;
            $notificationBody = $effectiveInstructions !== null
                ? "Urgent instructions for {$session->title}: {$effectiveInstructions}"
                : "You have been nominated as an Urgent Contact for {$session->title}. Keep your notifications enabled.";

            $notificationData = [
                'type' => 'ORG_FOCUS_URGENT_CONTACT_ASSIGNED',
                'session_id' => $session->id,
                'team_id' => $session->organization_team_id,
                'is_urgent_contact' => 'true',
            ];
            if ($effectiveInstructions !== null) {
                $notificationData['urgent_instructions'] = $effectiveInstructions;
            }

            $this->dispatchJobSafely(
                fn () => SendTeamFocusNotificationJob::dispatch(
                    userIds: $notifyUserIds,
                    title: $instructionsChanged && $effectiveInstructions !== null
                        ? 'Urgent Matter Instructions'
                        : 'You Are Now Handling Urgent Matters',
                    body: $notificationBody,
                    data: $notificationData,
                    tag: "org_focus_{$session->id}",
                ),
                SendTeamFocusNotificationJob::class,
            );
        }

        return $session;
    }

    public function cancel(
        OrganizationTeamFocusSession $session,
        User $actor,
        ?string $reason = null,
    ): OrganizationTeamFocusSession {
        $session = $this->syncSessionState($session);
        if (! $session->isActive()) {
            throw new ConflictHttpException('This Team Focus Session has already ended.');
        }

        $now = now()->utc();

        DB::transaction(function () use ($session, $actor, $reason, $now) {
            $session->forceFill([
                'status' => TeamFocusSessionStatus::CANCELLED,
                'phase' => TeamFocusPhase::CANCELLED,
                'cancelled_at' => $now,
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'version' => $session->version + 1,
            ])->save();

            OrganizationTeamFocusParticipant::query()
                ->where('focus_session_id', $session->id)
                ->update(['notifications_silenced' => false]);

            $this->audit->record(
                action: AuditAction::TEAM_FOCUS_SESSION_CANCELLED,
                organization: $session->organization_id,
                target: $session,
                metadata: [
                    'team_id' => $session->organization_team_id,
                    'reason' => $session->cancellation_reason,
                ],
                actor: $actor,
            );
        });

        $session = $this->loadFullSession($session->fresh());

        $this->dispatchBroadcastSafely(new TeamFocusSessionCancelled(
            sessionId: $session->id,
            teamId: $session->organization_team_id,
            payload: $this->serializeForBroadcast($session),
        ));

        $notifyUserIds = $session->participants
            ->where('user_id', '!=', $actor->id)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($notifyUserIds !== []) {
            $this->dispatchJobSafely(
                fn () => SendTeamFocusNotificationJob::dispatch(
                    userIds: $notifyUserIds,
                    title: 'Team Focus Session Cancelled',
                    body: "{$actor->name} cancelled {$session->title}. Your notifications have been restored.",
                    data: [
                        'type' => 'ORG_FOCUS_SESSION_CANCELLED',
                        'session_id' => $session->id,
                        'team_id' => $session->organization_team_id,
                    ],
                    tag: "org_focus_{$session->id}",
                ),
                SendTeamFocusNotificationJob::class,
            );
        }

        return $session;
    }

    public function activeSessionForUser(Organization $organization, User $user): ?OrganizationTeamFocusSession
    {
        $session = OrganizationTeamFocusSession::query()
            ->where('organization_id', $organization->id)
            ->where('status', TeamFocusSessionStatus::ACTIVE->value)
            ->whereHas('participants', fn ($q) => $q
                ->where('user_id', $user->id)
                ->where('status', '!=', TeamFocusParticipantStatus::LEFT->value))
            ->latest('started_at')
            ->first();

        if (! $session) {
            return null;
        }

        $synced = $this->syncSessionState($session);

        return $synced->isActive() ? $synced : null;
    }

    public function listHistoryForTeam(OrganizationTeam $team, int $perPage = 15): LengthAwarePaginator
    {
        return OrganizationTeamFocusSession::query()
            ->where('organization_team_id', $team->id)
            ->whereIn('status', [
                TeamFocusSessionStatus::COMPLETED->value,
                TeamFocusSessionStatus::CANCELLED->value,
            ])
            ->with(['team', 'creator', 'urgentContact', 'activity.hobby', 'participants.user'])
            ->latest('started_at')
            ->paginate(min(max($perPage, 1), 50));
    }

    public function advanceDueSessions(): int
    {
        $now = now()->utc();
        $due = OrganizationTeamFocusSession::query()
            ->where('status', TeamFocusSessionStatus::ACTIVE->value)
            ->where(function ($q) use ($now) {
                $q->where(fn ($f) => $f
                    ->where('phase', TeamFocusPhase::FOCUS->value)
                    ->where('focus_ends_at', '<=', $now))
                    ->orWhere(fn ($a) => $a
                        ->where('phase', TeamFocusPhase::ACTIVITY->value)
                        ->where('activity_ends_at', '<=', $now));
            })
            ->get();

        $count = 0;
        foreach ($due as $session) {
            $beforeVersion = $session->version;
            $after = $this->syncSessionState($session);
            if ($after->version !== $beforeVersion) {
                $count++;
            }
        }

        return $count;
    }

    public function sweepStaleParticipants(): int
    {
        $cutoff = now()->utc()->subSeconds(self::HEARTBEAT_STALE_SECONDS);

        $stale = OrganizationTeamFocusParticipant::query()
            ->where('status', TeamFocusParticipantStatus::ACTIVE->value)
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '<', $cutoff)
            ->whereHas('session', fn ($q) => $q->where('status', TeamFocusSessionStatus::ACTIVE->value))
            ->with(['session', 'user'])
            ->get();

        $count = 0;
        foreach ($stale as $participant) {
            $participant->forceFill(['status' => TeamFocusParticipantStatus::DISCONNECTED])->save();
            if ($participant->session) {
                $participant->session->increment('version');
                $this->broadcastParticipantUpdate($participant->session->fresh(), $participant);
            }
            $count++;
        }

        return $count;
    }

    /**
     * Browse Pivot's existing Activity database for follow-up IRL activities (prioritizing 15-20 min),
     * scoped to the categories assigned to this organization for focus sessions.
     */
    public function browseFocusActivities(Organization $organization, array $filters): LengthAwarePaginator
    {
        $allowedHobbyIds = $this->organizationCategories->allowedHobbyIdsForOrganization(
            $organization,
            OrganizationCategoryScope::FOCUS_SESSION,
        );

        $query = Activity::query()
            ->with('hobby')
            ->whereIn('hobby_id', $allowedHobbyIds ?: [-1]);

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            if (DB::getDriverName() === 'pgsql') {
                $query->where('activity_title', 'ilike', "%{$search}%");
            } else {
                $query->whereRaw('LOWER(activity_title) LIKE ?', ['%'.strtolower($search).'%']);
            }
        }

        if (! empty($filters['hobby_id'])) {
            $query->where('hobby_id', (int) $filters['hobby_id']);
        }

        $includeAllDurations = filter_var($filters['include_all_durations'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $includeAllDurations) {
            $minDuration = isset($filters['min_duration']) ? (int) $filters['min_duration'] : self::MIN_ACTIVITY_DURATION_MINUTES;
            $maxDuration = isset($filters['max_duration']) ? (int) $filters['max_duration'] : self::MAX_ACTIVITY_DURATION_MINUTES;

            if (DB::getDriverName() === 'pgsql') {
                $query->whereRaw("duration_minutes ~ '^[0-9]+(\\.[0-9]+)?$'")
                    ->whereRaw('CAST(duration_minutes AS NUMERIC) BETWEEN ? AND ?', [$minDuration, $maxDuration]);
            } else {
                $query->whereRaw('CAST(duration_minutes AS INTEGER) BETWEEN ? AND ?', [$minDuration, $maxDuration]);
            }
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 100);

        return $query->orderBy('activity_title')->paginate($perPage);
    }

    public function loadFullSession(OrganizationTeamFocusSession $session): OrganizationTeamFocusSession
    {
        return $session->load([
            'team',
            'creator',
            'urgentContact',
            'activity.hobby',
            'participants.user',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeForBroadcast(OrganizationTeamFocusSession $session): array
    {
        $session = $this->loadFullSession($session);
        $resource = new OrganizationTeamFocusSessionResource($session);

        return $resource->toArray(new Request);
    }

    private function broadcastParticipantUpdate(
        OrganizationTeamFocusSession $session,
        OrganizationTeamFocusParticipant $participant,
    ): void {
        $this->dispatchBroadcastSafely(new TeamFocusParticipantUpdated(
            sessionId: $session->id,
            payload: [
                'session_id' => $session->id,
                'team_id' => $session->organization_team_id,
                'version' => $session->version,
                'server_time' => now()->utc()->toISOString(),
                'participant' => OrganizationTeamFocusSessionResource::formatParticipant($participant),
            ],
        ));
    }

    private function dispatchBroadcastSafely(object $event): void
    {
        try {
            event($event);
        } catch (\Throwable $e) {
            Log::warning('Team Focus broadcast failed; continuing without realtime event.', [
                'event' => $event::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function dispatchJobSafely(callable $dispatcher, string $jobClass): void
    {
        try {
            $dispatcher();
        } catch (\Throwable $e) {
            Log::warning('Team Focus background job dispatch failed.', [
                'job' => $jobClass,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function queueStartNotifications(OrganizationTeamFocusSession $session, User $actor): void
    {
        $urgentUserIds = $session->participants
            ->filter(fn (OrganizationTeamFocusParticipant $p) => $p->isUrgentContact())
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $regularUserIds = $session->participants
            ->filter(fn (OrganizationTeamFocusParticipant $p) => (int) $p->user_id !== (int) $actor->id && ! in_array((int) $p->user_id, $urgentUserIds, true))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $activityTitle = $session->activity?->activity_title ?? 'IRL Activity';

        if ($regularUserIds !== []) {
            $this->dispatchJobSafely(
                fn () => SendTeamFocusNotificationJob::dispatch(
                    userIds: $regularUserIds,
                    title: "{$session->team?->name}: Team Focus Session Started",
                    body: "{$actor->name} started a {$session->focus_duration_minutes}-min focus session followed by {$activityTitle} ({$session->activity_duration_minutes} min). Silence notifications and join.",
                    data: [
                        'type' => 'ORG_FOCUS_SESSION_STARTED',
                        'session_id' => $session->id,
                        'team_id' => $session->organization_team_id,
                        'is_urgent_contact' => 'false',
                    ],
                    tag: "org_focus_{$session->id}",
                ),
                SendTeamFocusNotificationJob::class,
            );
        }

        $urgentNotifyIds = array_values(array_filter(
            $urgentUserIds,
            fn (int $id) => $id !== (int) $actor->id,
        ));

        if ($urgentNotifyIds !== []) {
            $instructions = $session->urgent_instructions;
            $urgentBody = $instructions !== null
                ? "{$actor->name} nominated you to handle urgent matters during {$session->title}. Instructions: {$instructions}"
                : "{$actor->name} nominated you to handle urgent matters during {$session->title}. Keep your notifications enabled.";

            $urgentData = [
                'type' => 'ORG_FOCUS_SESSION_STARTED',
                'session_id' => $session->id,
                'team_id' => $session->organization_team_id,
                'is_urgent_contact' => 'true',
            ];
            if ($instructions !== null) {
                $urgentData['urgent_instructions'] = $instructions;
            }

            $this->dispatchJobSafely(
                fn () => SendTeamFocusNotificationJob::dispatch(
                    userIds: $urgentNotifyIds,
                    title: 'Urgent Contact · Team Focus Session Started',
                    body: $urgentBody,
                    data: $urgentData,
                    tag: "org_focus_{$session->id}",
                ),
                SendTeamFocusNotificationJob::class,
            );
        }
    }

    /**
     * Record completed focus minutes into focus_session_logs so OrganizationMetricsAggregator reflects
     * Organization Team Focus Sessions in corporate engagement & productivity reports.
     */
    private function recordFocusSessionLogs(OrganizationTeamFocusSession $session, \Carbon\CarbonInterface $completedAt): void
    {
        $eligibleUserIds = OrganizationTeamFocusParticipant::query()
            ->where('focus_session_id', $session->id)
            ->where('status', TeamFocusParticipantStatus::COMPLETED->value)
            ->pluck('user_id')
            ->all();

        if ($eligibleUserIds === []) {
            return;
        }

        $focusEndedAt = $session->focus_ends_at ?? $completedAt;
        $now = now()->utc();
        $rows = [];

        foreach ($eligibleUserIds as $userId) {
            $rows[] = [
                'user_id' => $userId,
                'started_at' => $session->started_at,
                'ended_at' => $focusEndedAt,
                'duration_minutes' => $session->focus_duration_minutes,
                'completed' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        FocusSessionLogs::query()->insert($rows);
    }

    /**
     * @return array{0: TeamFocusDndMode, 1: bool}
     */
    private function resolveDndUpdate(OrganizationTeamFocusParticipant $participant, ?string $dndMode): array
    {
        if ($participant->isUrgentContact()) {
            return [TeamFocusDndMode::EXEMPT_URGENT_CONTACT, false];
        }

        $parsed = $dndMode !== null ? TeamFocusDndMode::tryFrom($dndMode) : null;
        if ($parsed === null || $parsed === TeamFocusDndMode::EXEMPT_URGENT_CONTACT) {
            return [$participant->dnd_mode, $participant->notifications_silenced];
        }

        $silenced = in_array($parsed, [
            TeamFocusDndMode::AUTO_MOBILE,
            TeamFocusDndMode::MANUAL_ACKNOWLEDGED,
        ], true);

        return [$parsed, $silenced];
    }

    private function requireParticipant(
        OrganizationTeamFocusSession $session,
        User $user,
    ): OrganizationTeamFocusParticipant {
        $participant = OrganizationTeamFocusParticipant::query()
            ->where('focus_session_id', $session->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $participant) {
            throw ValidationException::withMessages([
                'session' => ['You are not a participant in this Team Focus Session.'],
            ]);
        }

        return $participant;
    }

    private function isActiveSessionConflict(QueryException $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'org_team_focus_one_active_per_team')
            || str_contains((string) $e->getCode(), '23505');
    }
}
