<?php

namespace App\Organization\Repositories;

use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationDashboardResetCode;
use App\Organization\Repositories\Contracts\OrganizationDashboardResetCodeRepositoryInterface;
use Carbon\CarbonInterface;

class OrganizationDashboardResetCodeRepository implements OrganizationDashboardResetCodeRepositoryInterface
{
    public function lockAccount(int $accountId): ?OrganizationDashboardAccount
    {
        return OrganizationDashboardAccount::query()
            ->with('user')
            ->whereKey($accountId)
            ->lockForUpdate()
            ->first();
    }

    public function findForAccount(int $accountId): ?OrganizationDashboardResetCode
    {
        // Locked after lockAccount(), so the order is always the account row first, then its code row.
        return OrganizationDashboardResetCode::query()->where('account_id', $accountId)->lockForUpdate()->first();
    }

    public function replace(int $accountId, string $codeHash, CarbonInterface $expiresAt, CarbonInterface $createdAt): OrganizationDashboardResetCode
    {
        $this->deleteForAccount($accountId);

        return OrganizationDashboardResetCode::query()->create([
            'account_id' => $accountId,
            'code_hash' => $codeHash,
            'failed_attempts' => 0,
            'expires_at' => $expiresAt,
            'created_at' => $createdAt,
        ]);
    }

    public function isCurrent(int $id, string $codeHash): bool
    {
        return OrganizationDashboardResetCode::query()
            ->whereKey($id)
            ->where('code_hash', $codeHash)
            ->exists();
    }

    public function deleteIssued(int $id, string $codeHash): int
    {
        return OrganizationDashboardResetCode::query()
            ->whereKey($id)
            ->where('code_hash', $codeHash)
            ->delete();
    }

    public function deleteForAccount(int $accountId): int
    {
        return OrganizationDashboardResetCode::query()->where('account_id', $accountId)->delete();
    }

    public function delete(OrganizationDashboardResetCode $code): void
    {
        $code->delete();
    }

    public function recordFailedAttempt(OrganizationDashboardResetCode $code): ?int
    {
        $updated = OrganizationDashboardResetCode::query()->whereKey($code->getKey())->increment('failed_attempts');

        // The row was deleted or replaced in the meantime, so there is nothing to count.
        if ($updated === 0) {
            return null;
        }

        // The stored value, not the one read earlier plus one.
        return (int) OrganizationDashboardResetCode::query()->whereKey($code->getKey())->value('failed_attempts');
    }
}
