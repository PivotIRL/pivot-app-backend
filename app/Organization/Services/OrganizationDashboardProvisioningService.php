<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Repositories\Contracts\OrganizationDashboardAccountRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Creates dashboard accounts for eligible users and sends their first-time sign-in email.
 */
class OrganizationDashboardProvisioningService
{
    public function __construct(
        protected OrganizationDashboardAccountRepositoryInterface $accounts,
        protected OrganizationDashboardPasswordService $passwords,
        protected OrganizationAccessService $access,
        protected OrganizationSignInDetailsService $signInDetails,
    ) {}

    /**
     * Safe to call inside a transaction: the email is only sent after it commits, and a mail
     * failure never fails the role change. The user can still use forgot-password.
     *
     * An account that has no password yet gets:
     * - its sign-in details (email and a generated password) when an organization and a dashboard role
     *   are given, as when an organization role is assigned or an admin invitation is accepted;
     * - otherwise the setup link, as before (Pivot staff roles and the provisioning command).
     * An account that already has a password, or is disabled, gets no email.
     */
    public function provision(
        User $user,
        ?Organization $organization = null,
        ?OrganizationRole $role = null,
        ?User $actor = null,
    ): ?OrganizationDashboardAccount {
        $account = $this->accounts->firstOrCreateForUser($user);

        if (! $account) {
            Log::warning('Organization Dashboard account not created: the email is used by another account.', [
                'user_id' => $user->id,
            ]);

            return null;
        }

        if (! $account->hasPassword() && ! $account->isDisabled()) {
            $sendSignInDetails = $organization !== null && $role !== null && $role->isAdministrative();

            DB::afterCommit(fn () => rescue(fn () => $sendSignInDetails
                ? $this->signInDetails->sendDashboardDetails($account, $organization, $role, $actor)
                : $this->passwords->sendLink($account)));
        }

        return $account;
    }

    /**
     * Provisions users who already hold a dashboard role. Users who currently have no dashboard
     * access are skipped, and accounts awaiting setup are only re-sent a link with $resend.
     *
     * @return array{provisioned: int, skipped_no_access: int, skipped_existing: int, failed: int}
     */
    public function provisionExisting(bool $dryRun = false, bool $resend = false): array
    {
        $counts = ['provisioned' => 0, 'skipped_no_access' => 0, 'skipped_existing' => 0, 'failed' => 0];

        $this->accounts->eachEligibleUser(function (User $user) use (&$counts, $dryRun, $resend) {
            // Members are not provisioned here: they set their password with an emailed code (forgot-password).
            if (! $this->access->hasAdministrativeDashboardAccess($user)) {
                $counts['skipped_no_access']++;

                return;
            }

            $existing = $this->accounts->findByUserId($user->id);

            if ($existing && ($existing->hasPassword() || $existing->isDisabled() || ! $resend)) {
                $counts['skipped_existing']++;

                return;
            }

            if ($dryRun) {
                $counts['provisioned']++;

                return;
            }

            $counts[$this->provision($user) ? 'provisioned' : 'failed']++;
        });

        return $counts;
    }
}
