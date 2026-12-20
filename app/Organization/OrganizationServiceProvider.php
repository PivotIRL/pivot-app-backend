<?php

namespace App\Organization;

use App\Models\Admin;
use App\Organization\Console\Commands\AdvanceTeamFocusSessionsCommand;
use App\Organization\Console\Commands\AssignPivotRoleCommand;
use App\Organization\Console\Commands\ProvisionDashboardAccountsCommand;
use App\Organization\Http\Middleware\AuthenticateOrganizationRequest;
use App\Organization\Http\Middleware\EnsureOrganizationDashboardAccess;
use App\Organization\Http\Middleware\EnsureOrganizationTenant;
use App\Organization\Http\Middleware\UseCorporateUserModel;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationContract;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationDomain;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Models\OrganizationIdentityProvider;
use App\Organization\Models\OrganizationInvitation;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationRedemptionCode;
use App\Organization\Models\OrganizationRoleAssignment;
use App\Organization\Models\OrganizationScimCredential;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamFocusSession;
use App\Organization\Models\OrganizationWorkshop;
use App\Organization\Policies\OrganizationMembershipPolicy;
use App\Organization\Policies\OrganizationPolicy;
use App\Organization\Policies\OrganizationRoleAssignmentPolicy;
use App\Organization\Policies\OrganizationTeamFocusSessionPolicy;
use App\Organization\Policies\OrganizationTeamPolicy;
use App\Organization\Repositories\Contracts\OrganizationAuditLogRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationDashboardAccountRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationDashboardResetCodeRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationInvitationRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationMembershipRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationRoleAssignmentRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationDomainRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationEventRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationWorkshopRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationRedemptionCodeRepositoryInterface;
use App\Organization\Repositories\OrganizationAuditLogRepository;
use App\Organization\Repositories\OrganizationDashboardAccountRepository;
use App\Organization\Repositories\OrganizationDashboardResetCodeRepository;
use App\Organization\Repositories\OrganizationDomainRepository;
use App\Organization\Repositories\OrganizationEventRepository;
use App\Organization\Repositories\OrganizationWorkshopRepository;
use App\Organization\Repositories\OrganizationInvitationRepository;
use App\Organization\Repositories\OrganizationMembershipRepository;
use App\Organization\Repositories\OrganizationRedemptionCodeRepository;
use App\Organization\Repositories\OrganizationRepository;
use App\Organization\Repositories\OrganizationRoleAssignmentRepository;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class OrganizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OrganizationRepositoryInterface::class, OrganizationRepository::class);
        $this->app->bind(OrganizationRoleAssignmentRepositoryInterface::class, OrganizationRoleAssignmentRepository::class);
        $this->app->bind(OrganizationMembershipRepositoryInterface::class, OrganizationMembershipRepository::class);
        $this->app->bind(OrganizationAuditLogRepositoryInterface::class, OrganizationAuditLogRepository::class);
        $this->app->bind(OrganizationDomainRepositoryInterface::class, OrganizationDomainRepository::class);
        $this->app->bind(OrganizationRedemptionCodeRepositoryInterface::class, OrganizationRedemptionCodeRepository::class);
        $this->app->bind(OrganizationInvitationRepositoryInterface::class, OrganizationInvitationRepository::class);
        $this->app->bind(OrganizationDashboardAccountRepositoryInterface::class, OrganizationDashboardAccountRepository::class);
        $this->app->bind(OrganizationDashboardResetCodeRepositoryInterface::class, OrganizationDashboardResetCodeRepository::class);
        $this->app->bind(OrganizationEventRepositoryInterface::class, OrganizationEventRepository::class);
        $this->app->bind(OrganizationWorkshopRepositoryInterface::class, OrganizationWorkshopRepository::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        $this->registerPolicies();
        $this->registerMorphMap();
        $this->registerRateLimiters();
        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->commands([
                AssignPivotRoleCommand::class,
                ProvisionDashboardAccountsCommand::class,
                AdvanceTeamFocusSessionsCommand::class,
            ]);
        }
    }

    private function registerPolicies(): void
    {
        Gate::policy(Organization::class, OrganizationPolicy::class);
        Gate::policy(OrganizationRoleAssignment::class, OrganizationRoleAssignmentPolicy::class);
        Gate::policy(OrganizationMembership::class, OrganizationMembershipPolicy::class);
        Gate::policy(OrganizationTeam::class, OrganizationTeamPolicy::class);
        Gate::policy(OrganizationTeamFocusSession::class, OrganizationTeamFocusSessionPolicy::class);

        // Admin Dashboard: managing organizations needs an active admin on the configured allowlist.
        Gate::define('manage-organizations', function ($user): bool {
            return $user instanceof Admin
                && $user->status === 'active'
                && in_array(strtolower((string) $user->email), config('organization.admin_dashboard.manager_emails', []), true);
        });
    }

    // Stable audit target_type values instead of PHP class names.
    private function registerMorphMap(): void
    {
        Relation::morphMap([
            'organization' => Organization::class,
            'organization_contract' => OrganizationContract::class,
            'organization_domain' => OrganizationDomain::class,
            'organization_membership' => OrganizationMembership::class,
            'organization_role_assignment' => OrganizationRoleAssignment::class,
            'organization_invitation' => OrganizationInvitation::class,
            'organization_redemption_code' => OrganizationRedemptionCode::class,
            'organization_identity_provider' => OrganizationIdentityProvider::class,
            'organization_scim_credential' => OrganizationScimCredential::class,
            'organization_dashboard_account' => OrganizationDashboardAccount::class,
            'organization_event' => OrganizationEvent::class,
            'organization_workshop' => OrganizationWorkshop::class,
            'organization_team' => OrganizationTeam::class,
            'organization_team_focus_session' => OrganizationTeamFocusSession::class,
        ]);
    }

    // Public dashboard authentication endpoints. Counted per email and IP, and per IP alone.
    private function registerRateLimiters(): void
    {
        $emailKey = fn (Request $request) => is_string($request->input('email'))
            ? Str::lower(trim($request->input('email')))
            : '';

        RateLimiter::for('organization-dashboard-login', fn (Request $request) => [
            Limit::perMinute(5)->by($emailKey($request).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        RateLimiter::for('organization-dashboard-forgot-password', fn (Request $request) => [
            Limit::perHour(5)->by($emailKey($request).'|'.$request->ip()),
            Limit::perHour(20)->by($request->ip()),
        ]);

        RateLimiter::for('organization-dashboard-reset-password', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
        ]);

        // Password reset codes. The email alone is also counted, so changing IP address does not give
        // unlimited requests or guesses for one account. Each bucket key has its own prefix.
        RateLimiter::for('organization-dashboard-reset-code-request', fn (Request $request) => [
            Limit::perHour(5)->by('pair:'.$emailKey($request).'|'.$request->ip()),
            Limit::perHour(20)->by('ip:'.$request->ip()),
            Limit::perHour(10)->by('email:'.$emailKey($request)),
        ]);

        RateLimiter::for('organization-dashboard-reset-code-confirm', fn (Request $request) => [
            Limit::perMinute(10)->by('pair:'.$emailKey($request).'|'.$request->ip()),
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            Limit::perHour(30)->by('email:'.$emailKey($request)),
        ]);

        // Slows guessing of invitation codes (each invitation also locks its code after 5 wrong tries).
        RateLimiter::for('organization-invitation-accept', fn (Request $request) => [
            Limit::perMinute(10)->by((string) $request->user()?->getAuthIdentifier()),
        ]);

        RateLimiter::for('organization-invitation-preview', fn (Request $request) => [
            Limit::perMinute(30)->by($request->ip()),
        ]);

        // Mobile report reads: a modest per-user limit shared by all six report endpoints.
        RateLimiter::for('organization-reports', fn (Request $request) => [
            Limit::perMinute(30)->by('organization-reports:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())),
        ]);
    }

    private function registerRoutes(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('organization.auth', AuthenticateOrganizationRequest::class);
        $router->aliasMiddleware('organization.user', UseCorporateUserModel::class);
        $router->aliasMiddleware('organization.tenant', EnsureOrganizationTenant::class);
        $router->aliasMiddleware('organization.dashboard', EnsureOrganizationDashboardAccess::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware('api')
            ->prefix('api/v1')
            ->group(__DIR__.'/Routes/api.php');

        Route::middleware('web')->group(__DIR__.'/Routes/web.php');
    }
}
