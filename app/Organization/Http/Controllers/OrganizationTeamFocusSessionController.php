<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Organization\Http\Requests\CancelTeamFocusSessionRequest;
use App\Organization\Http\Requests\CreateTeamFocusSessionRequest;
use App\Organization\Http\Requests\ReassignUrgentContactRequest;
use App\Organization\Http\Requests\UpdateTeamFocusParticipantRequest;
use App\Organization\Http\Resources\OrganizationTeamFocusSessionResource;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamFocusSession;
use App\Organization\Services\OrganizationTeamFocusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrganizationTeamFocusSessionController extends Controller
{
    public function __construct(
        protected OrganizationTeamFocusService $focusSessions,
    ) {}

    public function index(Request $request, Organization $organization, OrganizationTeam $team): JsonResponse
    {
        $team->setRelation('organization', $organization);
        Gate::authorize('viewForTeam', [OrganizationTeamFocusSession::class, $team]);

        $active = $team->activeFocusSession()->first();
        if ($active) {
            $active = $this->focusSessions->syncSessionState($active);
            if (! $active->isActive()) {
                $active = null;
            }
        }

        $history = $this->focusSessions->listHistoryForTeam($team, (int) $request->query('per_page', 15));
        $user = $request->user();

        return response()->json([
            'data' => [
                'active_session' => $active ? $this->serializeSession($request, $active) : null,
                'history' => collect($history->items())
                    ->map(fn (OrganizationTeamFocusSession $s) => $this->serializeSession($request, $s))
                    ->values(),
            ],
            'meta' => [
                'current_page' => $history->currentPage(),
                'last_page' => $history->lastPage(),
                'per_page' => $history->perPage(),
                'total' => $history->total(),
            ],
        ]);
    }

    public function store(
        CreateTeamFocusSessionRequest $request,
        Organization $organization,
        OrganizationTeam $team,
    ): JsonResponse {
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

    public function show(
        Request $request,
        Organization $organization,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
        $focusSession->setRelation('organization', $organization);
        Gate::authorize('view', $focusSession);

        $session = $this->focusSessions->syncSessionState($focusSession);

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    public function join(
        UpdateTeamFocusParticipantRequest $request,
        Organization $organization,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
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

    public function heartbeat(
        UpdateTeamFocusParticipantRequest $request,
        Organization $organization,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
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

    public function leave(
        Request $request,
        Organization $organization,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
        $focusSession->setRelation('organization', $organization);
        Gate::authorize('participate', $focusSession);

        $session = $this->focusSessions->leave($focusSession, $request->user());

        return response()->json([
            'data' => $this->serializeSession($request, $session),
        ]);
    }

    public function reassignUrgentContact(
        ReassignUrgentContactRequest $request,
        Organization $organization,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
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

    public function cancel(
        CancelTeamFocusSessionRequest $request,
        Organization $organization,
        OrganizationTeamFocusSession $focusSession,
    ): JsonResponse {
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

    public function activities(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewAny', [OrganizationTeam::class, $organization]);

        $paginator = $this->focusSessions->browseFocusActivities($organization, $request->query());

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
}
