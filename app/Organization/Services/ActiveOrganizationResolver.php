<?php

namespace App\Organization\Services;

use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationMembership;

/**
 * The organization a signed-in mobile user is currently an active member of.
 *
 * It is the only way the mobile organization routes (hub, team focus sessions, reports) find an
 * organization: from the authenticated user's own membership, never from an ID sent by the client.
 *
 * A user has at most one active membership (unique index organization_memberships_one_active_per_user).
 * The organization must be active, not deleted, and inside its contract. Anything else returns null,
 * which callers treat as "no active organization" (a suspended or expired organization included).
 */
class ActiveOrganizationResolver
{
    public function forUser(int $userId): ?Organization
    {
        $now = now();
        $membership = OrganizationMembership::query()
            ->with('organization')
            ->where('user_id', $userId)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->latest('activated_at')
            ->first();

        $org = $membership?->organization;
        if (! $org || $org->trashed() || $org->status !== OrganizationStatus::ACTIVE) {
            return null;
        }
        if ($org->contract_end_at && $org->contract_end_at->lessThanOrEqualTo($now)) {
            return null;
        }

        return $org;
    }
}
