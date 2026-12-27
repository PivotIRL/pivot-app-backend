<?php

namespace App\Services\Membership;

use App\Models\Hobby;
use App\Models\User;
use App\Models\Users;
use App\Organization\Services\OrganizationCategoryService;
use App\Organization\Services\OrganizationEntitlementResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MembershipAccessService
{
    public const ANNOUNCEMENT_VERSION = 'standard-premium-v1';

    public function snapshot(User|Users $user): array
    {
        $row = DB::table('account_access')->where('user_id', $user->id)->first();
        $environment = app(MembershipEnvironment::class)->forUser($user);
        // A tester being removed from the allowlist must not retain cached sandbox access.
        if ($row && in_array($row->access_source, ['store', 'promotional'], true)
            && ($row->store_environment ?? strtolower((string) config('membership.store_environment', 'production'))) !== $environment) {
            $row = null;
        }
        $legacySubscription = $user->subscription;
        $trial = DB::table('membership_trials')->where('user_id', $user->id)->first();
        $now = now()->utc();

        $legacyPackageHint = (int) ($legacySubscription->tier_id ?? 0) === 2 ? 'standard' : ((int) ($legacySubscription->tier_id ?? 0) === 3 ? 'premium' : null);
        $legacyChoice = $legacySubscription?->product_id
            ? app(MembershipProductCatalog::class)->resolve([$legacySubscription->product_id], null, $legacyPackageHint)
            : null;
        $legacyExpiryValid = $legacySubscription?->expires_at
            && Carbon::parse($legacySubscription->expires_at)->greaterThan($now);
        $legacyEntitlementValid = $legacyChoice
            ? ($legacyChoice['path'] === 'lifetime' || $legacyExpiryValid)
            : (bool) $legacyExpiryValid;
        $legacyPaid = ! $row && $legacySubscription?->active && in_array((int) $legacySubscription->tier_id, [2, 3], true)
            && strtolower((string) ($legacySubscription->environment ?? config('membership.store_environment', 'production'))) === $environment
            && $legacyEntitlementValid;
        $legacyPackage = $legacyPaid ? $legacyPackageHint : null;
        $status = $row->access_status ?? ($legacyPaid ? 'active' : 'none');
        $selected = $row->selected_package ?? $legacyPackage;
        $effective = $row->effective_package ?? $legacyPackage;
        $legacyPath = $legacyPaid ? ($legacyChoice['path'] ?? null) : null;
        $path = $row->payment_path ?? $legacyPath;
        $source = $row->access_source ?? ($legacyPaid ? 'legacy' : null);
        $trialEnds = $row->trial_ends_at ?? null;
        $accessEnds = $row->access_ends_at ?? ($legacyPaid ? $legacySubscription->expires_at : null);
        $expiration = app(MembershipExpirationPolicy::class)->apply($status, $path, $effective, $trialEnds, $accessEnds, $now);
        $status = $expiration['status'];
        if ($expiration['expired']) {
            $effective = null;
            if ($row && in_array($row->access_status, ['active', 'trial', 'billing_restricted'], true)) {
                DB::table('account_access')->where('id', $row->id)->where('updated_at', $row->updated_at)->update([
                    'access_status' => 'expired',
                    'effective_package' => null,
                    'updated_at' => $now,
                ]);
            }
        }

        $legacyAll = (bool) ($row->legacy_all_categories ?? false);

        $plans = app(MembershipPlanCatalog::class)->plans();
        $hasActivePersonalSubscription = in_array($status, ['active', 'trial'], true) && $effective !== null;
        $productId = $row->product_id ?? ($legacyPaid ? $legacySubscription->product_id : null);
        $organizationPayload = null;

        $orgAccess = app(OrganizationEntitlementResolver::class)->resolveActive(
            user: $user,
            now: $now,
            plans: $plans,
            hasActivePersonalSubscription: $hasActivePersonalSubscription,
        );

        $allowedHobbyIds = app(OrganizationCategoryService::class)->allowedHobbyIdsForUser($user);

        if ($orgAccess !== null) {
            $selected = $orgAccess['effective_package'];
            $effective = $orgAccess['effective_package'];
            $path = null;
            $status = 'active';
            $source = 'organization';
            $productId = null;
            $trialEnds = null;
            $accessEnds = $orgAccess['access_ends_at'];
            $limits = $orgAccess['limits'];
            if ($limits['category_count'] !== null && count($allowedHobbyIds) <= $limits['category_count']) {
                $limits['category_count'] = null;
            }
            $organizationPayload = $orgAccess['organization'];
        } else {
            $limits = $effective === null ? config('membership.legacy_free_limits') : $plans[$effective]['limits'];
            if ($legacyAll && $effective !== null) $limits['category_count'] = null;
        }
        $categoryIds = $this->selectedCategoryIds($user, $limits['category_count'], $allowedHobbyIds);

        $ack = DB::table('membership_announcement_acknowledgements')
            ->where('user_id', $user->id)->where('version', self::ANNOUNCEMENT_VERSION)->exists();
        $eligibleFree = $status === 'none' && (bool) ($row->legacy_announcement_eligible ?? false);

        return [
            'policy_version' => 1,
            'server_time' => $now->toISOString(),
            'selected_package' => $selected,
            'effective_package' => $effective,
            'payment_path' => $path,
            'access_status' => $status,
            'access_source' => $source,
            'product_id' => $productId,
            'trial_ends_at' => $trialEnds ? Carbon::parse($trialEnds)->utc()->toISOString() : null,
            'access_ends_at' => $accessEnds ? Carbon::parse($accessEnds)->utc()->toISOString() : null,
            'trial_eligible' => ! $trial || $trial->status === 'eligible',
            'trial_checkout_pending' => $trial?->status === 'reserved',
            'pending_trial_checkout' => app(MembershipTrialReservation::class)->forUser($user->id, $trial),
            'legacy_benefits' => ['all_categories' => $legacyAll],
            'selected_category_ids' => $categoryIds,
            'limits' => $limits,
            'plan_catalog' => ['schema_version' => 1, 'plans' => $plans],
            'announcement' => ['version' => self::ANNOUNCEMENT_VERSION, 'required' => $eligibleFree && ! $ack],
            'organization' => $organizationPayload,
        ];
    }

    /**
     * Reuse onboarding choices when no separate membership selection exists.
     *
     * @param  list<int>|null  $allowedHobbyIds  When provided, restricts selections to visible/assigned categories.
     */
    public function selectedCategoryIds(User|Users $user, ?int $count = null, ?array $allowedHobbyIds = null): array
    {
        $selected = DB::table('membership_categories')->where('user_id', $user->id)
            ->orderBy('hobby_id')->pluck('hobby_id')->map(fn ($id) => (string) $id)->all();

        if ($allowedHobbyIds !== null) {
            $allowedStrings = array_map('strval', $allowedHobbyIds);
            $selected = array_values(array_intersect($selected, $allowedStrings));
        }

        if ($selected !== []) return $selected;

        // Keep Micro-Movement and choose the configured number of
        // remaining categories deterministically from the user's onboarding choices.
        $query = $user->hobbies();
        if ($allowedHobbyIds !== null) {
            $query->whereIn('hobbies.id', $allowedHobbyIds ?: [-1]);
        }
        $query->orderByRaw("CASE WHEN LOWER(name) = 'micro-movement' THEN 0 ELSE 1 END")
            ->orderBy('hobbies.id');
        if ($count !== null) $query->limit($count);

        $onboarding = $query->pluck('hobbies.id')
            ->map(fn ($id) => (string) $id)->all();

        if ($onboarding !== [] || $allowedHobbyIds === null) {
            return $onboarding;
        }

        $fallback = $count !== null ? array_slice($allowedHobbyIds, 0, $count) : $allowedHobbyIds;

        return array_map('strval', $fallback);
    }

    public function categories(User|Users $user): array
    {
        $allowedHobbyIds = app(OrganizationCategoryService::class)->allowedHobbyIdsForUser($user);
        $mandatoryId = Hobby::query()
            ->whereIn('id', $allowedHobbyIds ?: [-1])
            ->where('active', true)
            ->whereRaw('LOWER(name) = ?', ['micro-movement'])
            ->value('id');

        return [
            'policy_version' => 1,
            'can_update' => true,
            'categories' => Hobby::query()
                ->whereIn('id', $allowedHobbyIds ?: [-1])
                ->orderBy('id')
                ->get(['id', 'name', 'active', 'image_path'])
                ->map(fn (Hobby $hobby) => [
                    'id' => (string) $hobby->id,
                    'name' => $hobby->name,
                    'active' => $hobby->active,
                    'image_url' => $hobby->image_url,
                    'mandatory' => $mandatoryId !== null && (int) $mandatoryId === (int) $hobby->id,
                ])->all(),
        ];
    }
}
