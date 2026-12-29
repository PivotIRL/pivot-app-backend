<?php

namespace App\Organization\Services;

use App\Organization\Data\IssuedResetCode;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Exceptions\OrganizationDashboardAuthException;
use App\Organization\Mail\OrganizationDashboardResetCodeMail;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationDashboardResetCode;
use App\Organization\Repositories\Contracts\OrganizationDashboardAccountRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationDashboardResetCodeRepositoryInterface;
use App\Organization\Support\ResetCodeMailGuard;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Password reset with a 6-digit emailed code, for Organization Dashboard accounts.
 *
 * The same endpoints also accept a link token, handled by OrganizationDashboardPasswordService.
 *
 * Members (read-only dashboard access) also set their first password here: a request for a member's email
 * creates their account without a password if they have none, and confirming the code sets the password.
 * Accounts with dashboard roles that are still pending setup keep receiving the setup link instead.
 *
 * - Only a keyed hash of the code is stored. The plain code only exists in memory and in the email.
 * - Lock order is always the account row first, then its code row.
 * - A wrong code is counted inside a transaction that commits, and the failure is thrown afterwards,
 *   so the counter is never rolled back.
 */
class OrganizationDashboardResetCodeService
{
    // Lifetime of the reset_token returned by verify(), the same as the mobile app's.
    private const RESET_TOKEN_TTL_MINUTES = 15;

    // Both link brokers share one table keyed by email, so deleting through either clears both.
    private const LINK_BROKER = 'organization_dashboard';

    public function __construct(
        protected OrganizationDashboardAccountRepositoryInterface $accounts,
        protected OrganizationDashboardResetCodeRepositoryInterface $codes,
        protected OrganizationDashboardPasswordService $passwords,
        protected AuditLogger $audit,
        protected OrganizationAccessService $access,
    ) {}

    /**
     * Runs after the response, so the response looks and takes the same whether or not the email exists.
     * There is exactly one deferred callback: a nested defer() is never started from inside it.
     */
    public function requestCode(string $email): void
    {
        // Read before defer(): the request is gone by the time the callback runs.
        $requestedAt = now();
        $ipAddress = request()->ip();

        defer(fn () => rescue(fn () => $this->handleRequest($email, $requestedAt, $ipAddress)));
    }

    /**
     * Issues a new code unless the account's current one is inside the resend cooldown.
     * Returns null when nothing was issued.
     */
    public function issue(OrganizationDashboardAccount $account): ?IssuedResetCode
    {
        $plain = Str::padLeft((string) random_int(0, 999999), 6, '0');

        try {
            return DB::transaction(function () use ($account, $plain) {
                if ($this->codes->lockAccount($account->id) === null) {
                    return null;
                }

                $current = $this->codes->findForAccount($account->id);
                $cooldown = max(0, (int) config('organization.dashboard.reset_code_resend_seconds'));

                if ($current !== null && $current->created_at->gt(now()->subSeconds($cooldown))) {
                    return null;
                }

                $hash = OrganizationDashboardResetCode::hashFor($account->id, $plain);
                $row = $this->codes->replace(
                    $account->id,
                    $hash,
                    now()->addMinutes((int) config('organization.dashboard.reset_code_ttl_minutes')),
                    now(),
                );

                return new IssuedResetCode($row->id, $hash, $plain);
            });
        } catch (UniqueConstraintViolationException) {
            // A parallel request issued a code first. Treated the same as the cooldown.
            return null;
        }
    }

    /**
     * Sends the code, but only while it is still the account's current one: if a newer code replaced it
     * while this request was waiting, the older email is not sent. A small gap remains between that check
     * and the mail transport accepting the message, so an older email can still arrive after a newer one.
     *
     * "Sent" means the mail transport accepted the message. If it throws, only this code is deleted.
     */
    public function sendIssued(OrganizationDashboardAccount $account, IssuedResetCode $issued, CarbonInterface $requestedAt, ?string $ipAddress): bool
    {
        if (! $this->codes->isCurrent($issued->id(), $issued->hash())) {
            return false;
        }

        try {
            Mail::to($account->email)->send(new OrganizationDashboardResetCodeMail(
                account: $account,
                code: $issued->reveal(),
                organizationName: $this->organizationNameFor($account),
                requestedAt: $requestedAt,
                ipAddress: $ipAddress,
            ));
        } catch (Throwable $e) {
            // Deleted by id and hash, so a newer code from another request is never touched.
            $this->codes->deleteIssued($issued->id(), $issued->hash());

            report($e);

            return false;
        }

        $this->audit->record(
            action: AuditAction::DASHBOARD_RESET_CODE_SENT,
            target: $account,
            metadata: ['expires_in_minutes' => (int) config('organization.dashboard.reset_code_ttl_minutes')],
            actor: $account->user,
        );

        return true;
    }

    /**
     * Every failure looks the same: unknown, disabled or pending-setup account, no code, wrong, expired,
     * used or locked.
     *
     * @throws OrganizationDashboardAuthException
     */
    public function confirm(string $email, #[SensitiveParameter] string $code, #[SensitiveParameter] string $password): void
    {
        $done = $this->redeem($email, $code, true, function (OrganizationDashboardAccount $account, OrganizationDashboardResetCode $row) use ($password) {
            $this->applyPassword($account, $row, $password);

            return true;
        });

        if ($done === null) {
            throw OrganizationDashboardAuthException::invalidResetCode();
        }
    }

    private function handleRequest(string $email, CarbonInterface $requestedAt, ?string $ipAddress): void
    {
        $account = $this->accounts->findByEmail($email) ?? $this->createMemberAccount($email);

        if (! $account || $account->isDisabled()) {
            return;
        }

        // Pending first-time setup keeps the existing setup-link email, and no code is issued, except for
        // members, who set their first password with a code. sendLink() is synchronous, so this does not
        // nest a second defer().
        if (! $account->hasPassword() && ! $this->setsFirstPasswordWithCode($account)) {
            $this->passwords->sendLink($account);

            return;
        }

        if (! ResetCodeMailGuard::fromConfig()->allows()) {
            Log::error('Password reset codes are not issued: the configured mailer would write or discard them.', [
                'mailer' => config('mail.default'),
                'environment' => app()->environment(),
            ]);

            return;
        }

        $issued = $this->issue($account);

        if ($issued !== null) {
            $this->sendIssued($account, $issued, $requestedAt, $ipAddress);
        }
    }

    /**
     * Optional first step before the password is chosen, as in the mobile app. The right code is used up and
     * swapped for a single-use reset_token, held as a hash in the same row, so a new code or a password set
     * by link cancels it.
     *
     * @return string The plain reset_token. It is never stored.
     *
     * @throws OrganizationDashboardAuthException
     */
    public function verify(string $email, #[SensitiveParameter] string $code): string
    {
        $resetToken = $this->redeem($email, $code, true, function (OrganizationDashboardAccount $account, OrganizationDashboardResetCode $row) {
            $resetToken = Str::random(64);

            // created_at is kept, so verifying does not restart the resend cooldown.
            $this->codes->replace(
                $account->id,
                OrganizationDashboardResetCode::hashFor($account->id, $resetToken),
                now()->addMinutes(self::RESET_TOKEN_TTL_MINUTES),
                $row->created_at,
            );

            return $resetToken;
        });

        return $resetToken ?? throw OrganizationDashboardAuthException::invalidResetCode();
    }

    /**
     * Sets the password with the reset_token from verify(). A wrong reset_token is not counted as an attempt:
     * it cannot be guessed, and counting it would let anyone cancel a real one.
     *
     * @throws OrganizationDashboardAuthException
     */
    public function resetWithToken(string $email, #[SensitiveParameter] string $resetToken, #[SensitiveParameter] string $password): void
    {
        $done = $this->redeem($email, $resetToken, false, function (OrganizationDashboardAccount $account, OrganizationDashboardResetCode $row) use ($password) {
            $this->applyPassword($account, $row, $password);

            return true;
        });

        if ($done === null) {
            throw OrganizationDashboardAuthException::invalidResetCode();
        }
    }

    /**
     * Runs $onMatch while the account and code rows are locked, if the secret matches the stored hash.
     * Returns null otherwise. The transaction returns instead of throwing, so a counted wrong attempt is committed.
     */
    private function redeem(string $email, #[SensitiveParameter] string $secret, bool $countWrong, Closure $onMatch): mixed
    {
        $account = $this->accounts->findByEmail($email);

        if (! $account) {
            $this->spendComparableTime($secret);

            return null;
        }

        return DB::transaction(function () use ($account, $secret, $countWrong, $onMatch) {
            $locked = $this->codes->lockAccount($account->id);

            if ($locked === null
                || $locked->isDisabled()
                || (! $locked->hasPassword() && ! $this->setsFirstPasswordWithCode($locked))) {
                $this->spendComparableTime($secret);

                return null;
            }

            $row = $this->codes->findForAccount($locked->id);

            if ($row === null) {
                $this->spendComparableTime($secret);

                return null;
            }

            if ($row->isExpired()) {
                $this->codes->delete($row);

                return null;
            }

            if (! hash_equals($row->code_hash, OrganizationDashboardResetCode::hashFor($locked->id, $secret))) {
                if ($countWrong) {
                    $this->recordWrongCode($locked, $row);
                }

                return null;
            }

            return $onMatch($locked, $row);
        });
    }

    private function applyPassword(OrganizationDashboardAccount $account, OrganizationDashboardResetCode $row, #[SensitiveParameter] string $password): void
    {
        $firstPassword = ! $account->hasPassword();

        $this->accounts->setPassword($account, $password);
        $this->accounts->revokeTokens($account);
        $this->codes->delete($row);
        $this->clearLinkTokens($account);

        // A member's first password is a setup, recorded as the setup link records it.
        $this->audit->record(
            action: $firstPassword ? AuditAction::DASHBOARD_PASSWORD_SET : AuditAction::DASHBOARD_PASSWORD_RESET,
            target: $account,
            metadata: ['method' => 'code'],
            actor: $account->user,
        );
    }

    private function recordWrongCode(OrganizationDashboardAccount $account, OrganizationDashboardResetCode $row): void
    {
        $maxAttempts = max(1, (int) config('organization.dashboard.reset_code_max_attempts'));

        $attempts = $this->codes->recordFailedAttempt($row);

        if ($attempts === null || $attempts < $maxAttempts) {
            return;
        }

        // Only the delete that actually removed this code writes the lock audit entry.
        if ($this->codes->deleteIssued($row->id, $row->code_hash) === 0) {
            return;
        }

        $this->audit->record(
            action: AuditAction::DASHBOARD_RESET_CODE_LOCKED,
            target: $account,
            metadata: ['max_attempts' => $maxAttempts],
            actor: $account->user,
        );
    }

    /**
     * A member with read-only dashboard access and no dashboard role sets their first password with a code.
     * Anyone holding a dashboard role (or a Pivot role) keeps the setup link, as before.
     */
    private function setsFirstPasswordWithCode(OrganizationDashboardAccount $account): bool
    {
        $user = $account->user;

        return $user !== null
            && ! $this->access->hasAdministrativeDashboardAccess($user)
            && $this->access->hasMemberDashboardAccess($user);
    }

    /**
     * Creates the account, without a password, for a member who has none yet, so existing members are
     * covered without a backfill. Nobody else gets an account here. Returns null when the email does not
     * belong to such a member, or when the user's account was created under another email.
     */
    private function createMemberAccount(string $email): ?OrganizationDashboardAccount
    {
        $user = $this->accounts->findUserByEmail($email);

        if ($user === null
            || $this->access->hasAdministrativeDashboardAccess($user)
            || ! $this->access->hasMemberDashboardAccess($user)) {
            return null;
        }

        $account = $this->accounts->firstOrCreateForUser($user);

        if ($account === null || $account->email !== Str::lower(trim($email))) {
            return null;
        }

        return $account->setRelation('user', $user);
    }

    /**
     * Deletes any outstanding reset or setup link token for this account. It runs on the default database
     * connection, the one the surrounding transaction uses, so it commits or rolls back with the reset.
     */
    private function clearLinkTokens(OrganizationDashboardAccount $account): void
    {
        Password::broker(self::LINK_BROKER)->deleteToken($account);
    }

    /**
     * Best effort so an unknown email or a missing code takes about as long as a real check:
     * the same lock and read queries on a row that does not exist, and the same keyed hash.
     */
    private function spendComparableTime(#[SensitiveParameter] string $code): void
    {
        $this->codes->lockAccount(0);
        $this->codes->findForAccount(0);

        hash_equals(OrganizationDashboardResetCode::hashFor(0, '000000'), OrganizationDashboardResetCode::hashFor(0, $code));
    }

    // Shown in the email only when the person has exactly one organization. A member with no role
    // assignment is named after the organization they are active in.
    private function organizationNameFor(OrganizationDashboardAccount $account): ?string
    {
        $names = $account->user->organizationRoleAssignments()
            ->whereNull('revoked_at')
            ->with('organization')
            ->get()
            ->pluck('organization.name')
            ->filter()
            ->unique();

        if ($names->isEmpty()) {
            return $this->access->hasMemberDashboardAccess($account->user)
                ? $account->user->organizationMemberships()->where('status', MembershipStatus::ACTIVE)->first()?->organization?->name
                : null;
        }

        return $names->count() === 1 ? $names->first() : null;
    }
}
