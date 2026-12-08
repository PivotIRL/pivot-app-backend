<?php

namespace App\Organization\Repositories;

use App\Models\User;
use App\Organization\Enums\InvitationStatus;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationInvitation;
use App\Organization\Repositories\Contracts\OrganizationInvitationRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class OrganizationInvitationRepository implements OrganizationInvitationRepositoryInterface
{
    public function paginateFor(Organization $organization, ?InvitationStatus $status, int $perPage): LengthAwarePaginator
    {
        return $organization->invitations()
            ->when($status, fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->paginate($perPage);
    }

    public function create(Organization $organization, array $data): OrganizationInvitation
    {
        return $organization->invitations()->create($data);
    }

    public function findPending(int $organizationId, string $email): ?OrganizationInvitation
    {
        return OrganizationInvitation::query()
            ->where('organization_id', $organizationId)
            ->where('email', $email)
            ->where('status', InvitationStatus::PENDING)
            ->first();
    }

    public function findPendingForEmail(string $email): Collection
    {
        $now = now();

        return OrganizationInvitation::query()
            ->with('organization')
            ->where('email', $email)
            ->where('status', InvitationStatus::PENDING)
            ->where('expires_at', '>', $now)
            ->whereHas('organization', function ($query) use ($now) {
                $query->where('status', OrganizationStatus::ACTIVE->value)
                    ->where(fn ($q) => $q->whereNull('contract_start_at')->orWhere('contract_start_at', '<=', $now))
                    ->where(fn ($q) => $q->whereNull('contract_end_at')->orWhere('contract_end_at', '>', $now));
            })
            ->latest('id')
            ->get();
    }

    public function findByIdForUpdate(int $invitationId): ?OrganizationInvitation
    {
        return OrganizationInvitation::query()
            ->whereKey($invitationId)
            ->lockForUpdate()
            ->first();
    }

    public function findByTokenHashForUpdate(string $tokenHash): ?OrganizationInvitation
    {
        return OrganizationInvitation::query()
            ->where('token_hash', $tokenHash)
            ->lockForUpdate()
            ->first();
    }

    public function findByTokenHash(string $tokenHash): ?OrganizationInvitation
    {
        return OrganizationInvitation::query()->where('token_hash', $tokenHash)->first();
    }

    public function findByEmailAndCodeForUpdate(string $email, string $codeHash): ?OrganizationInvitation
    {
        return OrganizationInvitation::query()
            ->where('email', $email)
            ->where('code_hash', $codeHash)
            ->whereIn('status', [InvitationStatus::PENDING, InvitationStatus::ACCEPTED])
            ->where('code_failed_attempts', '<', OrganizationInvitation::MAX_CODE_ATTEMPTS)
            ->latest('id')
            ->lockForUpdate()
            ->first();
    }

    public function recordFailedCode(string $email): void
    {
        OrganizationInvitation::query()
            ->where('email', $email)
            ->where('status', InvitationStatus::PENDING)
            ->increment('code_failed_attempts');
    }

    public function update(OrganizationInvitation $invitation, array $data): OrganizationInvitation
    {
        $invitation->update($data);

        return $invitation;
    }

    public function findUserByEmail(string $email): ?User
    {
        return User::query()->whereRaw('lower(email) = ?', [$email])->first();
    }
}
