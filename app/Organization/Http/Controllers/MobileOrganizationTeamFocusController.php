<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationPermission;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Http\Requests\CancelTeamFocusSessionRequest;
use App\Organization\Http\Requests\CreateTeamFocusSessionRequest;
use App\Organization\Http\Requests\ReassignUrgentContactRequest;
use App\Organization\Http\Requests\UpdateTeamFocusParticipantRequest;
use App\Organization\Http\Resources\OrganizationTeamFocusSessionResource;
use App\Organization\Http\Resources\OrganizationTeamResource;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamFocusSession;
use App\Organization\Services\OrganizationAccessService;
use App\Organization\Services\OrganizationTeamFocusService;
use App\Organization\Services\OrganizationTeamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mobile employee endpoints (sanctum guard) for Organization Teams & Team Focus Sessions.
 * Resolves the signed-in user's active organization automatically, mirroring OrganizationHubController.
 */
class MobileOrganizationTeamFocusController extends Controller
{
    public function __construct(
        protected OrganizationTeamService $teams,
        protected OrganizationTeamFocusService $focusSessions,
        protected OrganizationAccessService $access,
    ) {}

    public function teams(Request $request): JsonResponse
    {
        $user = $request->user();
        $organization = $this->requireActiveOrganization($request);

        $isOrgAdmin = $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $organization);
        $teams = $this->teams->list(
            organization: $organization,
            onlyForUserId: $isOrgAdmin ? null : (int) $user->id,
            search: $request->query('search'),
        );

        foreach ($teams as $team) {
            if ($team->activeFocusSession) {
                $synced = $this->focusSessions->syncSessionState($team->activeFocusSession);
                $team->setRelation('activeFocusSession', $synced->isActive() ? $synced : null);
            }
        }

        return response()->json([
            'data' => $teams->map(fn (OrganizationTeam $team) => (new OrganizationTeamResource(
                $team,
                viewerUserId: (int) $user->id,
                isOrgAdmin: $isOrgAdmin,
                includeRoster: false,
            ))->toArray($request))->values(),
        ]);
    }

    public function showTeam(Request $request, OrganizationTeam $team): JsonResponse
    {
        $organization = $this->requireActiveOrganization($request);
        $this->assertTeamInOrganization($team, $organization);
        $team->setRelation('organization', $organization);

        Gate::authorize('view', $team);

        $team = $this->teams->loadWithRoster($team);
        if ($team->activeFocusSession) {
            $synced = $this->focusSessions->syncSessionState($team->activeFocusSession);
            $team->setRelation('activeFocusSession', $synced->isActive() ? $synced : null);
        }

        $history = $this->focusSessions->listHistoryForTeam($team, 10);
        $user = $request->user();
        $isOrgAdmin = $this->access->hasPermission($user, OrganizationPermission::TEAMS_MANAGE, $organization);

        $teamPayload = (new OrganizationTeamResource(
            $team,
            viewerUserId: (int) $user->id,
            isOrgAdmin: $isOrgAdmin,
            includeRoster: true,
        ))->toArray($request);

        $teamPayload['recent_focus_sessions'] = collect($history->items())
            ->map(fn (OrganizationTeamFocusSession $s) => $this->serializeSession($request, $s))
            ->values();

        return response()->json(['data' => $teamPayload]);
    }

    public function activities(Request $request): JsonResponse
    {
        $this->requireActiveOrganization($request);

        $paginator = $this->focusSessions->browseFocusActivities($request->query());

        return response()->json([
            'data' => ActivityResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function activeSession(Request $request): JsonResponse
    {
        $user = $request->user();
        $organization = $this->requireActiveOrganization($request);

        $session = $this->focusSessions->activeSessionForUser($organization, $user);

        return response()->json([
            'data' => $session ? $this->serializeSession($request, $session) : null,
        ]);
    }

    public function storeSession(CreateTeamFocusSessionRequest $request, OrganizationTeam $team): JsonResponse
    {
        $organization = $this->requireActiveOrganization($request);
        $this->assertTeamInOrganization($team, $organization);
        $team->setRelation('organization', $organization);

        Gate::authorize('createForTeam', [OrganizationTeamFocusSession::class, $team]);

        $session = $this->focusSessions->createAndStart(
            organization: $organization,
            team: $team,
            actor: $request->user(),
            data: $request->validated(),
        );

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ], 201);
    }

    public function showSession(Request $request, OrganizationTeamFocusSession $focusSession): JsonResponse
    {
        $organization = $this->requireActiveOrganization($request);
        $this->assertSessionInOrganization($focusSession, $organization);
        $focusSession->setRelation('organization', $organization);

        Gate::authorize('view', $focusSession);

        $session = $this->focusSessions->syncSessionState($focusSession);

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    public function joinSession(
        UpdateTeamFocusParticipantRequest $request,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
        $organization = $this->requireActiveOrganization($request);
        $this->assertSessionInOrganization($focusSession, $organization);
        $focusSession->setRelation('organization', $organization);

        Gate::authorize('participate', $focusSession);

        $session = $this->focusSessions->join(
            session: $focusSession,
            user: $request->user(),
            dndMode: $request->validated('dnd_mode'),
        );

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    public function heartbeatSession(
        UpdateTeamFocusParticipantRequest $request,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
        $organization = $this->requireActiveOrganization($request);
        $this->assertSessionInOrganization($focusSession, $organization);
        $focusSession->setRelation('organization', $organization);

        Gate::authorize('participate', $focusSession);

        $session = $this->focusSessions->heartbeat(
            session: $focusSession,
            user: $request->user(),
            dndMode: $request->validated('dnd_mode'),
        );

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    public function leaveSession(Request $request, OrganizationTeamFocusSession $focusSession): JsonResponse
    {
        $organization = $this->requireActiveOrganization($request);
        $this->assertSessionInOrganization($focusSession, $organization);
        $focusSession->setRelation('organization', $organization);

        Gate::authorize('participate', $focusSession);

        $session = $this->focusSessions->leave($focusSession, $request->user());

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    public function reassignUrgentContact(
        ReassignUrgentContactRequest $request,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
        $organization = $this->requireActiveOrganization($request);
        $this->assertSessionInOrganization($focusSession, $organization);
        $focusSession->setRelation('organization', $organization);

        Gate::authorize('manage', $focusSession);

        $validated = $request->validated();
        if (isset($validated['urgent_contact_user_ids']) && is_array($validated['urgent_contact_user_ids'])) {
            $urgentContactIds = array_map('intval', $validated['urgent_contact_user_ids']);
        } elseif (! empty($validated['urgent_contact_user_id'])) {
            $urgentContactIds = [(int) $validated['urgent_contact_user_id']];
        } else {
            $urgentContactIds = [];
        }

        $session = $this->focusSessions->reassignUrgentContact(
            session: $focusSession,
            newUrgentContactUserIds: $urgentContactIds,
            actor: $request->user(),
            urgentInstructions: $validated['urgent_instructions'] ?? null,
            updateInstructions: $request->exists('urgent_instructions'),
        );

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    public function cancelSession(
        CancelTeamFocusSessionRequest $request,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
        $organization = $this->requireActiveOrganization($request);
        $this->assertSessionInOrganization($focusSession, $organization);
        $focusSession->setRelation('organization', $organization);

        Gate::authorize('manage', $focusSession);

        $session = $this->focusSessions->cancel(
            session: $focusSession,
            actor: $request->user(),
            reason: $request->validated('reason'),
        );

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSession(Request $request, OrganizationTeamFocusSession $session): array
    {
        $user = $request->user();
        $canManage = Gate::forUser($user)->allows('manage', $session);

        return (new OrganizationTeamFocusSessionResource(
            $session,
            viewerUserId: (int) $user->id,
            canManage: $canManage,
        ))->toArray($request);
    }

    private function requireActiveOrganization(Request $request): Organization
    {
        $organization = $this->activeOrganizationFor((int) $request->user()->id);
        if (! $organization) {
            throw new AccessDeniedHttpException('An active organization membership is required.');
        }

        return $organization;
    }

    private function assertTeamInOrganization(OrganizationTeam $team, Organization $organization): void
    {
        if ((int) $team->organization_id !== (int) $organization->id) {
            throw new NotFoundHttpException('Team not found.');
        }
    }

    private function assertSessionInOrganization(OrganizationTeamFocusSession $session, Organization $organization): void
    {
        if ((int) $session->organization_id !== (int) $organization->id) {
            throw new NotFoundHttpException('Team Focus Session not found.');
        }
    }

    private function activeOrganizationFor(int $userId): ?Organization
    {
        $now = now();
        $membership = OrganizationMembership::query()
            ->with('organization')
            ->where('user_id', $userId)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->latest('activated_at')
            ->first();

        $org = $membership?->organization;
        if (! $org || $org->trashed() || $org->status !== OrganizationStatus::ACTIVE) {
            return null;
        }
        if ($org->contract_end_at && $org->contract_end_at->lessThanOrEqualTo($now)) {
            return null;
        }

        return $org;
    }
}
