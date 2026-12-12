<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Models\Users;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\Package;
use App\Organization\Enums\TeamMemberRole;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationRoleAssignment;
use App\Organization\Models\OrganizationTeamMember;
use Illuminate\Support\Carbon;

/**
 * Resolves active organization package access and CUSTOM entitlement overrides
 * for the unified MembershipAccessService snapshot (Phase B5).
 */
class OrganizationEntitlementResolver
{
    private const ALLOWED_LIMIT_KEYS = [
        'daily_challenges',
        'category_count',
        'blocked_apps',
        'scheduled_blocking_hours',
        'blocking_intervals',
        'blocked_app_usage_minutes',
        'hardcore',
        'team_connections',
        'full_research',
    ];

    /**
     * @param  array<string, array<string, mixed>>  $plans
     * @return array<string, mixed>|null
     */
    public function resolveActive(
        User|Users $user,
        Carbon $now,
        array $plans,
        bool $hasActivePersonalSubscription = false,
    ): ?array {
        $membership = OrganizationMembership::query()
            ->with(['organization.entitlements'])
            ->where('user_id', $user->id)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->latest('activated_at')
            ->latest('id')
            ->first();

        $organization = $membership?->organization;
        if (! $membership || ! $organization || $organization->trashed()) {
            return null;
        }

        if ($organization->status !== OrganizationStatus::ACTIVE) {
            return null;
        }

        if ($organization->contract_start_at && $organization->contract_start_at->greaterThan($now)) {
            return null;
        }

        if ($organization->contract_end_at && $organization->contract_end_at->lessThanOrEqualTo($now)) {
            return null;
        }

        if ($membership->expires_at && $membership->expires_at->lessThanOrEqualTo($now)) {
            return null;
        }

        $entitlements = $organization->entitlements
            ->mapWithKeys(fn ($item) => [$item->feature_key => $item->value_json])
            ->all();

        $basePackage = match ($organization->package_code) {
            Package::STANDARD => 'standard',
            Package::PREMIUM => 'premium',
            Package::CUSTOM => $this->resolveCustomBasePackage($entitlements),
        };

        $limits = $plans[$basePackage]['limits'] ?? ($plans['premium']['limits'] ?? []);

        if ($organization->package_code === Package::CUSTOM) {
            foreach (self::ALLOWED_LIMIT_KEYS as $key) {
                if (array_key_exists($key, $entitlements)) {
                    $raw = $entitlements[$key];
                    $limits[$key] = is_array($raw) && array_key_exists('value', $raw) ? $raw['value'] : $raw;
                }
            }
        }

        $expiresAt = $this->earliestDate($membership->expires_at, $organization->contract_end_at);

        $highestRole = OrganizationRoleAssignment::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->get()
            ->map(fn (OrganizationRoleAssignment $assignment) => $assignment->role)
            ->filter()
            ->sortByDesc(fn (OrganizationRole $role) => $role->rank())
            ->first() ?? OrganizationRole::ORG_MEMBER;

        $isTeamLeader = OrganizationTeamMember::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->where('role', TeamMemberRole::LEADER->value)
            ->exists();

        return [
            'effective_package' => $basePackage,
            'limits' => $limits,
            'access_ends_at' => $expiresAt,
            'organization' => [
                'id' => (string) $organization->id,
                'organization_id' => (string) $organization->id,
                'membership_id' => (string) $membership->id,
                'member_id' => (string) $membership->id,
                'user_id' => (string) $membership->user_id,
                'name' => $organization->name,
                'organization_name' => $organization->name,
                'organization_type' => $organization->organization_type->value,
                'package_code' => $organization->package_code->value,
                'role' => $highestRole->value,
                'is_team_leader' => $isTeamLeader,
                'membership_status' => $membership->status->value,
                'status' => $membership->status->value,
                'joined_via' => $membership->joined_via?->value,
                'joined_at' => $membership->joined_at?->utc()->toISOString(),
                'contract_expires_at' => $expiresAt?->utc()->toISOString(),
                'expires_at' => $expiresAt?->utc()->toISOString(),
                'has_active_personal_subscription' => $hasActivePersonalSubscription,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $entitlements
     */
    private function resolveCustomBasePackage(array $entitlements): string
    {
        $raw = $entitlements['base_package'] ?? 'premium';
        $value = is_array($raw) && array_key_exists('value', $raw) ? $raw['value'] : $raw;

        return strtolower((string) $value) === 'standard' ? 'standard' : 'premium';
    }

    private function earliestDate(?Carbon $a, ?Carbon $b): ?Carbon
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return $a->lessThan($b) ? $a : $b;
    }
}
