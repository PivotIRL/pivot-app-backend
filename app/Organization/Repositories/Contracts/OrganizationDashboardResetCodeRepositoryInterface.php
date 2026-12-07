<?php

namespace App\Organization\Repositories\Contracts;

use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationDashboardResetCode;
use Carbon\CarbonInterface;

/**
 * Lock order is always the account row first, then its code row. Call lockAccount() inside a transaction.
 */
interface OrganizationDashboardResetCodeRepositoryInterface
{
    /**
     * Locks the account row (SELECT ... FOR UPDATE) and returns it fresh, or null when it no longer exists.
     * It is the per-account mutex for issuing and confirming, and it exists even when no code does.
     */
    public function lockAccount(int $accountId): ?OrganizationDashboardAccount;

    /**
     * Reads and locks (FOR UPDATE) the account's code row. Call it inside the transaction, after lockAccount().
     */
    public function findForAccount(int $accountId): ?OrganizationDashboardResetCode;

    /**
     * Deletes the account's code and inserts a new one, which gets a new id.
     */
    public function replace(int $accountId, string $codeHash, CarbonInterface $expiresAt, CarbonInterface $createdAt): OrganizationDashboardResetCode;

    /**
     * True while this exact code is still the account's current one (not replaced, used or locked).
     */
    public function isCurrent(int $id, string $codeHash): bool;

    /**
     * Deletes only this specific code. A newer code has a different id and is never touched.
     */
    public function deleteIssued(int $id, string $codeHash): int;

    public function deleteForAccount(int $accountId): int;

    public function delete(OrganizationDashboardResetCode $code): void;

    /**
     * @return int|null The stored failed-attempt count after this one, or null when the row no longer exists.
     */
    public function recordFailedAttempt(OrganizationDashboardResetCode $code): ?int;
}
