<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Data\CorporateJoinResult;
use App\Organization\Http\Requests\AcceptOrganizationInvitationRequest;
use App\Organization\Http\Requests\RedeemOrganizationCodeRequest;
use App\Organization\Http\Resources\CorporateJoinResource;
use App\Organization\Services\CorporateOnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Employee-side join endpoints. They always link the signed-in Pivot account (no second account is created).
 * Failures are returned as { message, join_status } by CorporateJoinException.
 */
class CorporateJoinController extends Controller
{
    public function __construct(
        protected CorporateOnboardingService $onboarding,
    ) {}

    public function workEmail(Request $request): JsonResponse
    {
        return $this->respond($request, $this->onboarding->joinByWorkEmail($request->user()));
    }

    public function redeemCode(RedeemOrganizationCodeRequest $request): JsonResponse
    {
        return $this->respond($request, $this->onboarding->redeemCode($request->user(), $request->code()));
    }

    public function acceptInvitation(AcceptOrganizationInvitationRequest $request): JsonResponse
    {
        return $this->respond($request, $this->onboarding->acceptInvitation(
            user: $request->user(),
            plainToken: $request->token(),
            code: $request->code(),
            invitationId: $request->invitationId(),
        ));
    }

    public function pendingInvitations(Request $request): JsonResponse
    {
        $invitations = $this->onboarding->pendingInvitationsFor($request->user());

        return response()->json([
            'data' => $invitations->map(fn ($invitation) => [
                'id' => $invitation->id,
                'organization_id' => (int) $invitation->organization_id,
                'organization_name' => $invitation->organization->name,
                'organization_type' => $invitation->organization->organization_type->value,
                'email' => $invitation->email,
                'role' => $invitation->role->value,
                'token' => $invitation->token_encrypted,
                'code' => $invitation->code_encrypted,
                'expires_at' => $invitation->expires_at,
            ])->values()->all(),
        ]);
    }

    public function declineInvitation(Request $request, int $invitation): JsonResponse
    {
        $this->onboarding->declineInvitation($request->user(), $invitation);

        return response()->json([
            'status' => 'declined',
            'message' => 'Invitation declined.',
        ]);
    }

    // 201 when a seat was taken now, 200 when the user was already a member.
    private function respond(Request $request, CorporateJoinResult $result): JsonResponse
    {
        $result->membership?->loadMissing(['organization', 'user:id,name,email']);

        return CorporateJoinResource::make($result)
            ->response($request)
            ->setStatusCode($result->status->httpStatus());
    }
}
