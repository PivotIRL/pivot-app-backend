<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\MembershipJoinMethod;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationMemberDetailTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    public function test_admin_receives_only_the_approved_membership_details(): void
    {
        $organization = Organization::factory()->create();
        $member = $this->makeMember($organization);
        $member->forceFill([
            'name' => 'Private Member Name',
            'email' => 'private-member@example.test',
        ])->save();
        $membership = $this->membershipFor($organization, $member->id);
        $joinedAt = Carbon::parse('2026-12-02 08:15:00', 'UTC');
        $activatedAt = Carbon::parse('2026-12-03 09:30:00', 'UTC');
        $expiresAt = Carbon::parse('2027-01-15', 'UTC');
        $membership->forceFill([
            'joined_via' => MembershipJoinMethod::CODE,
            'joined_at' => $joinedAt,
            'activated_at' => $activatedAt,
            'expires_at' => $expiresAt,
        ])->save();
        $this->grantRole($member, $organization, OrganizationRole::ORG_ANALYST);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $response = $this->getJson($this->memberUrl($organization, $membership))->assertOk();
        $data = $response->json('data');

        $this->assertSame([
            'status',
            'joined_via',
            'joined_at',
            'activated_at',
            'role',
            'seat_used',
            'expires_at',
        ], array_keys($data));
        $this->assertSame([
            'status' => MembershipStatus::ACTIVE->value,
            'joined_via' => MembershipJoinMethod::CODE->value,
            'joined_at' => $joinedAt->toISOString(),
            'activated_at' => $activatedAt->toISOString(),
            'role' => OrganizationRole::ORG_ANALYST->value,
            'seat_used' => true,
            'expires_at' => $expiresAt->toDateString(),
        ], $data);
        $this->assertStringNotContainsString('Private Member Name', $response->getContent());
        $this->assertStringNotContainsString('private-member@example.test', $response->getContent());
    }

    public function test_status_and_seat_usage_follow_the_membership_status_enum(): void
    {
        $organization = Organization::factory()->create();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        foreach (MembershipStatus::cases() as $status) {
            $member = $this->makeMember($organization);
            $membership = $this->membershipFor($organization, $member->id);
            $membership->forceFill(['status' => $status])->save();

            $this->getJson($this->memberUrl($organization, $membership))
                ->assertOk()
                ->assertJsonPath('data.status', $status->value)
                ->assertJsonPath('data.seat_used', $status === MembershipStatus::ACTIVE);
        }
    }

    public function test_join_method_returns_only_values_defined_by_the_existing_enum(): void
    {
        $organization = Organization::factory()->create();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        foreach (MembershipJoinMethod::cases() as $joinMethod) {
            $member = $this->makeMember($organization);
            $membership = $this->membershipFor($organization, $member->id);
            $membership->forceFill(['joined_via' => $joinMethod])->save();

            $this->getJson($this->memberUrl($organization, $membership))
                ->assertOk()
                ->assertJsonPath('data.joined_via', $joinMethod->value);
        }
    }

    public function test_nullable_dates_and_missing_role_use_safe_values(): void
    {
        $organization = Organization::factory()->create();
        $member = $this->makeMember($organization);
        $membership = $this->membershipFor($organization, $member->id);
        $membership->forceFill([
            'status' => MembershipStatus::INVITED,
            'joined_via' => null,
            'joined_at' => null,
            'activated_at' => null,
            'expires_at' => null,
        ])->save();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson($this->memberUrl($organization, $membership))
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'status' => MembershipStatus::INVITED->value,
                    'joined_via' => null,
                    'joined_at' => null,
                    'activated_at' => null,
                    'role' => OrganizationRole::ORG_MEMBER->value,
                    'seat_used' => false,
                    'expires_at' => null,
                ],
            ]);
    }

    public function test_tenant_scoping_and_member_authorization_hide_memberships(): void
    {
        $organization = Organization::factory()->create();
        $otherOrganization = Organization::factory()->create();
        $member = $this->makeMember($organization);
        $otherMember = $this->makeMember($otherOrganization);
        $membership = $this->membershipFor($organization, $member->id);
        $otherMembership = $this->membershipFor($otherOrganization, $otherMember->id);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $analyst = $this->makeOrgUser($organization, OrganizationRole::ORG_ANALYST);

        $this->actingAsDashboard($admin);
        $this->getJson($this->memberUrl($organization, $otherMembership))->assertNotFound();
        $this->getJson($this->memberUrl($otherOrganization, $otherMembership))->assertNotFound();

        $this->actingAsDashboard($member);
        $this->getJson($this->memberUrl($organization, $membership))->assertForbidden();

        $this->actingAsDashboard($analyst);
        $this->getJson($this->memberUrl($organization, $membership))->assertForbidden();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $organization = Organization::factory()->create();
        $member = $this->makeMember($organization);
        $membership = $this->membershipFor($organization, $member->id);

        $this->getJson($this->memberUrl($organization, $membership))->assertUnauthorized();
    }

    private function membershipFor(Organization $organization, int $userId): OrganizationMembership
    {
        return OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $userId)
            ->firstOrFail();
    }

    private function memberUrl(Organization $organization, OrganizationMembership $membership): string
    {
        return "/api/v1/organizations/{$organization->id}/members/{$membership->id}";
    }
}
