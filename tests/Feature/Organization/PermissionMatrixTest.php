<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\OrganizationPermission as P;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Services\OrganizationAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

/**
 * The expected matrix is written out here on purpose, independent of the enums,
 * so any change to who-can-do-what has to be made in two places.
 */
class PermissionMatrixTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private const ORG_ADMINISTRATION = [
        P::ORGANIZATION_VIEW, P::ORGANIZATION_UPDATE_SETTINGS, P::MEMBERS_VIEW, P::MEMBERS_MANAGE,
        P::INVITATIONS_MANAGE, P::DOMAINS_MANAGE, P::CODES_MANAGE, P::ROLES_VIEW, P::ROLES_MANAGE,
        P::REPORTS_VIEW, P::AUDIT_LOGS_VIEW, P::EVENTS_VIEW, P::EVENTS_MANAGE, P::WORKSHOPS_VIEW,
        P::WORKSHOPS_MANAGE, P::NOTICES_VIEW, P::NOTICES_MANAGE,
        P::TEAMS_VIEW, P::TEAMS_MANAGE, P::FOCUS_SESSIONS_VIEW, P::FOCUS_SESSIONS_MANAGE,
    ];

    public static function organizationRoleMatrix(): array
    {
        return [
            'owner' => [OrganizationRole::ORG_OWNER, [...self::ORG_ADMINISTRATION, P::ORGANIZATION_MANAGE_REPORTING_SETTINGS]],
            'admin' => [OrganizationRole::ORG_ADMIN, self::ORG_ADMINISTRATION],
            'analyst' => [OrganizationRole::ORG_ANALYST, [P::ORGANIZATION_VIEW, P::WORKSHOPS_VIEW, P::REPORTS_VIEW]],
            'member' => [OrganizationRole::ORG_MEMBER, [
                P::EVENTS_VIEW, P::WORKSHOPS_VIEW, P::NOTICES_VIEW, P::TEAMS_VIEW, P::FOCUS_SESSIONS_VIEW, P::REPORTS_VIEW,
            ]],
        ];
    }

    public static function pivotRoleMatrix(): array
    {
        return [
            'super admin' => [PivotRole::PIVOT_SUPER_ADMIN, P::cases()],
            'support' => [PivotRole::PIVOT_SUPPORT, [
                P::ORGANIZATIONS_VIEW_ANY, P::ORGANIZATION_VIEW, P::MEMBERS_VIEW, P::MEMBERS_MANAGE,
                P::INVITATIONS_MANAGE, P::ROLES_VIEW, P::REPORTS_VIEW, P::AUDIT_LOGS_VIEW, P::EVENTS_VIEW,
                P::WORKSHOPS_VIEW, P::NOTICES_VIEW, P::TEAMS_VIEW, P::FOCUS_SESSIONS_VIEW,
            ]],
        ];
    }

    #[DataProvider('organizationRoleMatrix')]
    public function test_organization_role_permissions_inside_own_organization(OrganizationRole $role, array $allowed): void
    {
        $organization = Organization::factory()->create();
        $user = $this->makeOrgUser($organization, $role);

        $this->assertMatrix($allowed, fn (P $permission) => $this->access()->hasPermission($user, $permission, $organization));
    }

    #[DataProvider('pivotRoleMatrix')]
    public function test_pivot_role_permissions_in_any_organization(PivotRole $role, array $allowed): void
    {
        $organization = Organization::factory()->create();
        $staff = $this->makeStaff($role);

        $this->assertMatrix($allowed, fn (P $permission) => $this->access()->hasPermission($staff, $permission, $organization));
    }

    #[DataProvider('organizationRoleMatrix')]
    public function test_organization_roles_grant_nothing_in_another_organization(OrganizationRole $role): void
    {
        $own = Organization::factory()->create();
        $other = Organization::factory()->create();
        $user = $this->makeOrgUser($own, $role);

        $this->assertMatrix([], fn (P $permission) => $this->access()->hasPermission($user, $permission, $other));
    }

    public function test_revoked_roles_leave_only_the_read_only_member_permissions(): void
    {
        $organization = Organization::factory()->create();
        $user = $this->makeMember($organization);
        $this->grantRole($user, $organization, OrganizationRole::ORG_ADMIN)->update(['revoked_at' => now()]);

        $this->assertMatrix(
            [P::EVENTS_VIEW, P::WORKSHOPS_VIEW, P::NOTICES_VIEW, P::TEAMS_VIEW, P::FOCUS_SESSIONS_VIEW, P::REPORTS_VIEW],
            fn (P $permission) => $this->access()->hasPermission($user, $permission, $organization),
        );
    }

    public function test_an_active_membership_without_any_role_row_grants_the_member_permissions(): void
    {
        $organization = Organization::factory()->create();
        $user = $this->makeMember($organization);

        $this->assertMatrix(
            [P::EVENTS_VIEW, P::WORKSHOPS_VIEW, P::NOTICES_VIEW, P::TEAMS_VIEW, P::FOCUS_SESSIONS_VIEW, P::REPORTS_VIEW],
            fn (P $permission) => $this->access()->hasPermission($user, $permission, $organization),
        );
    }

    #[DataProvider('inactiveMembershipStatuses')]
    public function test_an_inactive_membership_grants_nothing(MembershipStatus $status): void
    {
        $organization = Organization::factory()->create();
        $user = $this->makeMember($organization);
        $user->organizationMemberships()->update(['status' => $status]);

        $this->assertMatrix([], fn (P $permission) => $this->access()->hasPermission($user, $permission, $organization));
    }

    public static function inactiveMembershipStatuses(): array
    {
        return [
            'invited' => [MembershipStatus::INVITED],
            'suspended' => [MembershipStatus::SUSPENDED],
            'deactivated' => [MembershipStatus::DEACTIVATED],
            'expired' => [MembershipStatus::EXPIRED],
        ];
    }

    public function test_a_role_without_a_membership_does_not_make_someone_a_member(): void
    {
        $organization = Organization::factory()->create();
        $user = $this->makeUser();
        $this->grantRole($user, $organization, OrganizationRole::ORG_MEMBER);

        $this->assertMatrix([], fn (P $permission) => $this->access()->hasPermission($user, $permission, $organization));
    }

    // An Analyst is usually also an active member, and may even hold an ORG_MEMBER assignment.
    // Neither adds the member permissions: Analyst access stays exactly as it was (no workshops).
    public function test_an_analyst_who_is_also_a_member_keeps_exactly_the_analyst_permissions(): void
    {
        $organization = Organization::factory()->create();
        $analyst = $this->makeOrgUser($organization, OrganizationRole::ORG_ANALYST);
        $this->grantRole($analyst, $organization, OrganizationRole::ORG_MEMBER);

        $this->assertMatrix(
            [P::ORGANIZATION_VIEW, P::WORKSHOPS_VIEW, P::REPORTS_VIEW],
            fn (P $permission) => $this->access()->hasPermission($analyst, $permission, $organization),
        );
        $this->assertSame([P::ORGANIZATION_VIEW, P::WORKSHOPS_VIEW, P::REPORTS_VIEW], $this->access()->permissionsIn($analyst, $organization));
    }

    public function test_a_member_of_a_suspended_organization_gets_nothing(): void
    {
        $organization = Organization::factory()->suspended()->create();
        $user = $this->makeMember($organization);

        $this->assertMatrix([], fn (P $permission) => $this->access()->hasPermission($user, $permission, $organization));
    }

    public function test_suspended_organization_loses_delegated_rights_but_super_admin_keeps_control(): void
    {
        $organization = Organization::factory()->suspended()->create();
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);
        $superAdmin = $this->makeStaff(PivotRole::PIVOT_SUPER_ADMIN);

        $this->assertMatrix([], fn (P $permission) => $this->access()->hasPermission($owner, $permission, $organization));
        $this->assertMatrix(P::cases(), fn (P $permission) => $this->access()->hasPermission($superAdmin, $permission, $organization));
    }

    public function test_plain_users_have_no_global_permissions(): void
    {
        $user = $this->makeUser();

        $this->assertMatrix([], fn (P $permission) => $this->access()->hasPermission($user, $permission));
    }

    private function assertMatrix(array $allowed, callable $check): void
    {
        foreach (P::cases() as $permission) {
            $this->assertSame(
                in_array($permission, $allowed, true),
                $check($permission),
                "Unexpected result for permission [{$permission->value}].",
            );
        }
    }

    private function access(): OrganizationAccessService
    {
        return app(OrganizationAccessService::class);
    }
}
