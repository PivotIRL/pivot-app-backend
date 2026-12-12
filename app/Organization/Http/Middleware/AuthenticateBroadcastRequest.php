<?php

namespace App\Organization\Http\Middleware;

use App\Models\User;
use App\Models\Users;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Services\OrganizationAccessService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates Laravel Reverb / broadcasting channel auth requests for BOTH:
 *   1. Mobile app tokens (sanctum guard -> App\Models\User / App\Models\Users)
 *   2. Corporate dashboard tokens (organization-dashboard guard -> OrganizationDashboardAccount -> App\Models\User)
 */
class AuthenticateBroadcastRequest
{
    public function __construct(
        protected OrganizationAccessService $access,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $mobileUser = Auth::guard('sanctum')->user();
        if ($mobileUser instanceof Users) {
            $corporateUser = User::query()->find($mobileUser->getKey());
            if ($corporateUser) {
                $corporateUser->withAccessToken($mobileUser->currentAccessToken());
                Auth::shouldUse('sanctum');
                Auth::setUser($corporateUser);
                $request->setUserResolver(fn () => $corporateUser);

                return $next($request);
            }
        } elseif ($mobileUser instanceof User) {
            Auth::shouldUse('sanctum');
            Auth::setUser($mobileUser);
            $request->setUserResolver(fn () => $mobileUser);

            return $next($request);
        }

        $dashboardAccount = Auth::guard(OrganizationDashboardAccount::GUARD)->user();
        if ($dashboardAccount instanceof OrganizationDashboardAccount
            && $dashboardAccount->tokenCan(OrganizationDashboardAccount::TOKEN_ABILITY)
            && ! $dashboardAccount->isDisabled()
            && $dashboardAccount->user
            && $this->access->hasDashboardAccess($dashboardAccount->user)) {
            $user = $dashboardAccount->user;
            $user->withAccessToken($dashboardAccount->currentAccessToken());
            Auth::shouldUse(OrganizationDashboardAccount::GUARD);
            Auth::setUser($user);
            $request->setUserResolver(fn () => $user);

            $response = $next($request);

            Auth::setUser($dashboardAccount);

            return $response;
        }

        throw new AuthenticationException('Unauthenticated.');
    }
}
