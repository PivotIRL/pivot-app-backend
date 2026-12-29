<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Http\Requests\OrganizationDashboardLoginRequest;
use App\Organization\Http\Requests\RequestOrganizationDashboardResetCodeRequest;
use App\Organization\Http\Requests\ResetOrganizationDashboardPasswordRequest;
use App\Organization\Http\Requests\VerifyOrganizationDashboardOtpRequest;
use App\Organization\Http\Resources\OrganizationDashboardLoginResource;
use App\Organization\Services\OrganizationDashboardAuthService;
use App\Organization\Services\OrganizationDashboardPasswordService;
use App\Organization\Services\OrganizationDashboardResetCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Organization Dashboard authentication. Separate from the mobile /auth endpoints.
 */
class OrganizationDashboardAuthController extends Controller
{
    public function __construct(
        protected OrganizationDashboardAuthService $auth,
        protected OrganizationDashboardPasswordService $passwords,
        protected OrganizationDashboardResetCodeService $resetCodes,
    ) {}

    public function login(OrganizationDashboardLoginRequest $request): OrganizationDashboardLoginResource
    {
        return OrganizationDashboardLoginResource::make(
            $this->auth->login($request->validated('email'), $request->validated('password'))
        );
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($request->user());

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function requestResetCode(RequestOrganizationDashboardResetCodeRequest $request): JsonResponse
    {
        $this->resetCodes->requestCode($request->validated('email'));

        return response()->json([
            'message' => 'If a dashboard account exists for this email, instructions have been sent.',
        ]);
    }

    public function verifyOtp(VerifyOrganizationDashboardOtpRequest $request): JsonResponse
    {
        $resetToken = $this->resetCodes->verify($request->validated('email'), $request->validated('otp'));

        return response()->json(['message' => 'OTP verified successfully.', 'reset_token' => $resetToken]);
    }

    // The request guarantees exactly one of reset_token, code and token.
    public function resetPassword(ResetOrganizationDashboardPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');
        $password = $request->validated('password');
        $code = $request->validated('code');

        if ($request->validated('reset_token') !== null) {
            $this->resetCodes->resetWithToken($email, $request->validated('reset_token'), $password);
        } elseif ($code !== null) {
            $this->resetCodes->confirm($email, $code, $password);
        } else {
            $this->passwords->resetPassword($email, $request->validated('token'), $password);
        }

        return response()->json(['message' => 'Your password has been set. Please sign in.']);
    }
}
