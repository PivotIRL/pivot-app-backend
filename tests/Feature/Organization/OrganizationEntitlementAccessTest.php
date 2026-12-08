<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\OrganizationType;
use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEntitlement;
use App\Organization\Models\OrganizationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationEntitlementAccessTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    public function test_active_organization_overrides_personal_subscription_without_deleting_it(): void
    {
        $user = $this->makeUser();
        $org = Organization::factory()->create([
            'name' => 'Acme Health',
            'organization_type' => OrganizationType::HEALTHCARE,
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(10),
            'contract_end_at' => now()->addMonths(6),
        ]);

        // User also has an active personal Standard subscription.
        DB::table('account_access')->insert([
            'user_id' => $user->id,
            'selected_package' => 'standard',
            'effective_package' => 'standard',
            'payment_path' => 'monthly',
            'access_status' => 'active',
            'access_source' => 'store',
            'store_environment' => 'production',
            'product_id' => 'standard_android',
            'access_ends_at' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $membership = OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::ACTIVE,
            'joined_at' => now()->subDay(),
            'activated_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/access')
            ->assertOk()
            ->assertJsonPath('access_source', 'organization')
            ->assertJsonPath('access_status', 'active')
            ->assertJsonPath('effective_package', 'premium')
            ->assertJsonPath('organization.membership_id', (string) $membership->id)
            ->assertJsonPath('organization.member_id', (string) $membership->id)
            ->assertJsonPath('organization.user_id', (string) $user->id)
            ->assertJsonPath('organization.name', 'Acme Health')
            ->assertJsonPath('organization.organization_type', 'HEALTHCARE')
            ->assertJsonPath('organization.package_code', 'PREMIUM')
            ->assertJsonPath('organization.has_active_personal_subscription', true);

        // Personal account_access row must remain untouched.
        $this->assertDatabaseHas('account_access', [
            'user_id' => $user->id,
            'access_source' => 'store',
            'access_status' => 'active',
        ]);
    }

    public function test_custom_organization_applies_entitlement_overrides(): void
    {
        $user = $this->makeUser();
        $org = Organization::factory()->create([
            'name' => 'Greenfield Grammar',
            'organization_type' => OrganizationType::EDUCATION,
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::CUSTOM,
            'contract_start_at' => now()->subDays(5),
            'contract_end_at' => now()->addMonths(12),
        ]);

        OrganizationEntitlement::query()->create([
            'organization_id' => $org->id,
            'feature_key' => 'daily_challenges',
            'value_json' => 8,
        ]);
        OrganizationEntitlement::query()->create([
            'organization_id' => $org->id,
            'feature_key' => 'blocked_apps',
            'value_json' => 25,
        ]);

        OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/access')
            ->assertOk()
            ->assertJsonPath('access_source', 'organization')
            ->assertJsonPath('organization.package_code', 'CUSTOM')
            ->assertJsonPath('limits.daily_challenges', 8)
            ->assertJsonPath('limits.blocked_apps', 25);
    }

    public function test_expired_or_suspended_organization_falls_back_to_personal_subscription(): void
    {
        $user = $this->makeUser();
        $org = Organization::factory()->create([
            'status' => OrganizationStatus::SUSPENDED,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(10),
            'contract_end_at' => now()->addMonths(6),
        ]);

        DB::table('account_access')->insert([
            'user_id' => $user->id,
            'selected_package' => 'standard',
            'effective_package' => 'standard',
            'payment_path' => 'monthly',
            'access_status' => 'active',
            'access_source' => 'store',
            'store_environment' => 'production',
            'product_id' => 'standard_android',
            'access_ends_at' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/access')
            ->assertOk()
            ->assertJsonPath('access_source', 'store')
            ->assertJsonPath('effective_package', 'standard')
            ->assertJsonPath('organization', null);
    }
}
