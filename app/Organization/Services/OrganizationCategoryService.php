<?php

namespace App\Organization\Services;

use App\Models\Activity;
use App\Models\Hobby;
use App\Models\User;
use App\Models\Users;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationCategoryScope;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationCategory;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for category visibility (public vs. organization-only)
 * and per-organization category assignments for App Play and Team Focus Sessions.
 */
class OrganizationCategoryService
{
    public function __construct(
        protected ActiveOrganizationResolver $activeOrganizations,
        protected AuditLogger $audit,
    ) {}

    /**
     * Active public category IDs visible to B2C / public app users
     * and used as the default selection for organizations that have not customized categories yet.
     *
     * @return list<int>
     */
    public function defaultPublicHobbyIds(): array
    {
        return Hobby::query()
            ->publicVisible()
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Active category IDs allowed for an organization in the given scope.
     *
     * Unconfigured organizations default to all active public categories.
     * Once configured by an admin, only explicitly assigned active categories are returned.
     *
     * @return list<int>
     */
    public function allowedHobbyIdsForOrganization(
        Organization $organization,
        OrganizationCategoryScope $scope = OrganizationCategoryScope::APP,
    ): array {
        if (! $this->isConfigured($organization, $scope)) {
            return $this->defaultPublicHobbyIds();
        }

        return OrganizationCategory::query()
            ->where('organization_categories.organization_id', $organization->id)
            ->where('organization_categories.scope', $scope->value)
            ->join('hobbies', 'hobbies.id', '=', 'organization_categories.hobby_id')
            ->where('hobbies.active', true)
            ->orderBy('hobbies.id')
            ->pluck('hobbies.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Category IDs that should appear checked in the Admin Dashboard UI for an organization.
     * Includes inactive assigned categories when explicitly configured so admins can see and edit them.
     *
     * @return list<int>
     */
    public function selectedHobbyIdsForAdmin(
        Organization $organization,
        OrganizationCategoryScope $scope = OrganizationCategoryScope::APP,
    ): array {
        if (! $this->isConfigured($organization, $scope)) {
            return $this->defaultPublicHobbyIds();
        }

        return OrganizationCategory::query()
            ->where('organization_id', $organization->id)
            ->where('scope', $scope->value)
            ->orderBy('hobby_id')
            ->pluck('hobby_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Active category IDs visible to a user.
     * Active organization members get their organization's assigned categories;
     * everyone else (public users) gets only active public categories.
     *
     * @return list<int>
     */
    public function allowedHobbyIdsForUser(
        User|Users|null $user,
        OrganizationCategoryScope $scope = OrganizationCategoryScope::APP,
    ): array {
        if ($user === null) {
            return $this->defaultPublicHobbyIds();
        }

        $organization = $this->activeOrganizations->forUser((int) $user->id);

        if ($organization !== null) {
            return $this->allowedHobbyIdsForOrganization($organization, $scope);
        }

        return $this->defaultPublicHobbyIds();
    }

    public function isConfigured(Organization $organization, OrganizationCategoryScope $scope): bool
    {
        return match ($scope) {
            OrganizationCategoryScope::APP => (bool) $organization->app_categories_configured,
            OrganizationCategoryScope::FOCUS_SESSION => (bool) $organization->focus_categories_configured,
        };
    }

    public function isActivityAllowedForFocusSession(Organization $organization, Activity $activity): bool
    {
        $allowedHobbyIds = $this->allowedHobbyIdsForOrganization(
            $organization,
            OrganizationCategoryScope::FOCUS_SESSION,
        );

        return in_array((int) $activity->hobby_id, $allowedHobbyIds, true);
    }

    /**
     * Replace an organization's assigned categories for the given scope and mark the scope configured.
     *
     * @param  list<int|string>  $hobbyIds
     * @return list<int>
     */
    public function syncForOrganization(
        Organization $organization,
        OrganizationCategoryScope $scope,
        array $hobbyIds,
        ?User $actor = null,
    ): array {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map('intval', $hobbyIds),
            fn (int $id) => $id > 0,
        )));

        sort($normalizedIds);

        DB::transaction(function () use ($organization, $scope, $normalizedIds, $actor) {
            OrganizationCategory::query()
                ->where('organization_id', $organization->id)
                ->where('scope', $scope->value)
                ->delete();

            if ($normalizedIds !== []) {
                $now = now();
                $rows = array_map(fn (int $hobbyId) => [
                    'organization_id' => $organization->id,
                    'hobby_id' => $hobbyId,
                    'scope' => $scope->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $normalizedIds);

                OrganizationCategory::query()->insert($rows);
            }

            $flagColumn = $this->configuredColumn($scope);
            $organization->forceFill([$flagColumn => true])->save();

            $this->audit->record(
                action: $this->auditAction($scope),
                organization: $organization,
                target: $organization,
                metadata: [
                    'scope' => $scope->value,
                    'hobby_ids' => $normalizedIds,
                    'category_count' => count($normalizedIds),
                    'reset_to_default' => false,
                ],
                actor: $actor,
            );
        });

        return $normalizedIds;
    }

    /**
     * Clear explicit assignments for a scope so the organization dynamically uses all active public categories.
     */
    public function resetToDefault(
        Organization $organization,
        OrganizationCategoryScope $scope,
        ?User $actor = null,
    ): void {
        DB::transaction(function () use ($organization, $scope, $actor) {
            OrganizationCategory::query()
                ->where('organization_id', $organization->id)
                ->where('scope', $scope->value)
                ->delete();

            $flagColumn = $this->configuredColumn($scope);
            $organization->forceFill([$flagColumn => false])->save();

            $this->audit->record(
                action: $this->auditAction($scope),
                organization: $organization,
                target: $organization,
                metadata: [
                    'scope' => $scope->value,
                    'reset_to_default' => true,
                ],
                actor: $actor,
            );
        });
    }

    /**
     * Count of activities per category that match the default Team Focus Session duration window (15-20 min).
     *
     * @return array<int, int>
     */
    public function focusReadyCountsByHobbyId(): array
    {
        $min = OrganizationTeamFocusService::MIN_ACTIVITY_DURATION_MINUTES;
        $max = OrganizationTeamFocusService::MAX_ACTIVITY_DURATION_MINUTES;

        $query = Activity::query()
            ->selectRaw('hobby_id, COUNT(*) as focus_count')
            ->whereNotNull('hobby_id');

        if (DB::getDriverName() === 'pgsql') {
            $query->whereRaw("duration_minutes ~ '^[0-9]+(\\.[0-9]+)?$'")
                ->whereRaw('CAST(duration_minutes AS NUMERIC) BETWEEN ? AND ?', [$min, $max]);
        } else {
            $query->whereRaw('CAST(duration_minutes AS INTEGER) BETWEEN ? AND ?', [$min, $max]);
        }

        return $query
            ->groupBy('hobby_id')
            ->pluck('focus_count', 'hobby_id')
            ->mapWithKeys(fn ($count, $hobbyId) => [(int) $hobbyId => (int) $count])
            ->all();
    }

    private function configuredColumn(OrganizationCategoryScope $scope): string
    {
        return match ($scope) {
            OrganizationCategoryScope::APP => 'app_categories_configured',
            OrganizationCategoryScope::FOCUS_SESSION => 'focus_categories_configured',
        };
    }

    private function auditAction(OrganizationCategoryScope $scope): AuditAction
    {
        return match ($scope) {
            OrganizationCategoryScope::APP => AuditAction::ORGANIZATION_CATEGORIES_UPDATED,
            OrganizationCategoryScope::FOCUS_SESSION => AuditAction::ORGANIZATION_FOCUS_CATEGORIES_UPDATED,
        };
    }
}
