<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Mail\OrganizationSignInDetailsMail;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Repositories\Contracts\OrganizationDashboardAccountRepositoryInterface;
use App\Organization\Support\ResetCodeMailGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use Throwable;

/**
 * Emails first-time Organization Dashboard sign-in details (email and a generated password) to someone
 * who was just given a dashboard role and has no dashboard password yet.
 *
 * Dashboard roles only. ORG_MEMBER never gets a generated password: members sign in to the app with
 * the account they already have.
 *
 * The plain password exists only in memory and in the email. The database stores its hash, and it is
 * never logged or written to audit metadata. If the email cannot be sent, the password is removed again
 * so the account stays "pending setup" and the person can still use forgot-password.
 */
class OrganizationSignInDetailsService
{
    // No I, l, 1, O or 0: they look alike in the brand font the password is shown in.
    private const PASSWORD_CHARACTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';

    private const PASSWORD_LENGTH = 14;

    // Setup and reset links share one token table, so deleting through this broker clears either kind.
    private const LINK_BROKER = 'organization_dashboard';

    public function __construct(
        protected OrganizationDashboardAccountRepositoryInterface $accounts,
        protected OrganizationDashboardPasswordService $passwords,
        protected AuditLogger $audit,
    ) {}

    /**
     * Call only after the transaction that granted the role has committed (see the provisioning service).
     *
     * Returns true only when the mailer accepted the email. Returns false, and changes nothing, when the
     * account is disabled or already has a password. When the configured mailer would write the password
     * to the logs or drop it (log or array), no password is generated and the existing setup link is sent.
     */
    public function sendDashboardDetails(
        OrganizationDashboardAccount $account,
        Organization $organization,
        OrganizationRole $role,
        ?User $actor = null,
    ): bool {
        if (! $role->isAdministrative()) {
            throw new InvalidArgumentException('Sign-in details are only sent for dashboard roles.');
        }

        if (! ResetCodeMailGuard::fromConfig()->allows()) {
            Log::warning('Dashboard sign-in details not sent: the configured mailer would write or discard the password. A setup link is sent instead.', [
                'dashboard_account_id' => $account->id,
                'mailer' => config('mail.default'),
                'environment' => app()->environment(),
            ]);

            if (! $account->hasPassword() && ! $account->isDisabled()) {
                $this->passwords->sendLink($account);
            }

            return false;
        }

        $password = $this->generatePassword();

        // Locked, and checked again: another request may have set a password since the role was granted.
        try {
            $issued = DB::transaction(function () use ($account, $password) {
                $locked = $this->accounts->findForUpdate($account->id);

                if ($locked === null || $locked->isDisabled() || $locked->hasPassword()) {
                    return null;
                }

                $this->accounts->setPassword($locked, $password);
                $this->accounts->revokeTokens($locked);

                return $locked;
            });
        } catch (Throwable $e) {
            // Caught here rather than reported: the SQL error would carry the password hash. Nothing was saved.
            Log::warning('Dashboard sign-in details not sent: the password could not be saved. The account stays pending setup.', [
                'dashboard_account_id' => $account->id,
                'organization_id' => $organization->id,
                'role' => $role->value,
                'error' => $e::class,
            ]);

            return false;
        }

        if ($issued === null) {
            return false;
        }

        // The stored hash, so only this password is removed if sending fails.
        $passwordHash = (string) $issued->password;

        try {
            Mail::to($issued->email)->send(new OrganizationSignInDetailsMail(
                user: $issued->user,
                email: $issued->email,
                password: $password,
                organizationName: $organization->name,
                role: $role,
                sentAt: now(),
            ));
        } catch (Throwable $e) {
            // Never throws, and is not reported: a database error here would carry the password hash in its SQL.
            // If it cannot be cleared, the person can still reset it with forgot-password (an emailed code).
            $cleared = rescue(fn () => $this->accounts->clearPasswordIfUnchanged($issued, $passwordHash), false, false);

            // Only identifiers and the error class: never the password, the message body or the error text.
            // password_cleared true: the account is back to pending setup.
            Log::warning('Dashboard sign-in details could not be sent.', [
                'dashboard_account_id' => $issued->id,
                'user_id' => $issued->user_id,
                'organization_id' => $organization->id,
                'role' => $role->value,
                'error' => $e::class,
                'password_cleared' => $cleared,
            ]);

            return false;
        }

        // A setup link sent earlier is no longer needed now that a password exists.
        rescue(fn () => Password::broker(self::LINK_BROKER)->deleteToken($issued), report: false);

        // The email is already out, so a failing audit write must not undo anything.
        rescue(fn () => $this->audit->record(
            action: AuditAction::SIGN_IN_DETAILS_SENT,
            organization: $organization,
            target: $issued,
            metadata: ['role' => $role->value, 'sign_in_to' => 'dashboard'],
            actor: $actor,
        ));

        return true;
    }

    private function generatePassword(): string
    {
        $last = strlen(self::PASSWORD_CHARACTERS) - 1;
        $password = '';

        for ($i = 0; $i < self::PASSWORD_LENGTH; $i++) {
            $password .= self::PASSWORD_CHARACTERS[random_int(0, $last)];
        }

        return $password;
    }
}
