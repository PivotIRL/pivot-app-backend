<?php

namespace App\Organization\Repositories\Contracts;

use App\Models\User;
use App\Organization\Models\OrganizationDashboardAccount;
use Closure;

interface OrganizationDashboardAccountRepositoryInterface
{
    public function findByEmail(string $email): ?OrganizationDashboardAccount;

    public function findByUserId(int $userId): ?OrganizationDashboardAccount;

    /** The user with this email (trimmed, case-insensitive), whether or not they have a dashboard account. */
    public function findUserByEmail(string $email): ?User;

    /**
     * Creates the account unless one exists. Returns null when the email belongs to another account.
     * Uses ON CONFLICT DO NOTHING, so a conflict cannot abort the caller's transaction.
     */
    public function firstOrCreateForUser(User $user): ?OrganizationDashboardAccount;

    public function setPassword(OrganizationDashboardAccount $account, string $password): OrganizationDashboardAccount;

    /**
     * Locks the account row (with its user) until the surrounding transaction ends.
     */
    public function findForUpdate(int $accountId): ?OrganizationDashboardAccount;

    /**
     * Puts the account back to "pending setup" (no password), but only if its stored password hash is still
     * $passwordHash. A password set in the meantime by someone else is never removed. Returns true if cleared.
     */
    public function clearPasswordIfUnchanged(OrganizationDashboardAccount $account, string $passwordHash): bool;

    public function recordLogin(OrganizationDashboardAccount $account): OrganizationDashboardAccount;

    /**
     * Deletes this dashboard account's tokens. Mobile tokens have a different owner and are not affected.
     */
    public function revokeTokens(OrganizationDashboardAccount $account): void;

    /**
     * Every user with a Pivot staff role or an active administrative organization role.
     */
    public function eachEligibleUser(Closure $callback): void;
}
