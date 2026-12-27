<?php

namespace Tests\Feature\Organization;

use App\Models\Activity;
use App\Models\Admin;
use App\Models\Hobby;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationCategoryScope;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\Package;
use App\Organization\Enums\TeamMemberRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Services\OrganizationCategoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationCategoryAssignmentTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private const MANAGER_EMAIL = 'org-manager@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['organization.admin_dashboard.manager_emails' => [self::MANAGER_EMAIL]]);
    }

    private function actingAsManager(): Admin
    {
        $admin = Admin::create([
            'name' => 'Organization Manager',
            'email' => self::MANAGER_EMAIL,
            'password' => bcrypt('secret'),
            'status' => 'active',
        ]);
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function createActiveOrg(string $name = 'Acme Corp'): Organization
    {
        return Organization::factory()->create([
            'name' => $name,
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(5),
            'contract_end_at' => now()->addMonths(6),
        ]);
    }

    private function createActiveMember(Organization $org): \App\Models\User
    {
        $user = $this->makeUser();
        OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ]);

        return $user;
    }

    private function createCategoryWithActivity(
        string $categoryName,
        string $activityTitle,
        string $visibility = Hobby::VISIBILITY_PUBLIC,
        bool $active = true,
        int $durationMinutes = 15,
    ): array {
        $hobby = Hobby::query()->create([
            'name' => $categoryName,
            'active' => $active,
            'visibility' => $visibility,
        ]);

        $activity = Activity::query()->create([
            'hobby_id' => $hobby->id,
            'activity_title' => $activityTitle,
            'description' => 'Sample challenge description.',
            'instruction' => 'Do the activity mindfully.',
            'duration_minutes' => (string) $durationMinutes,
            'tier' => '1',
            'social_type' => 'Solo/Group',
            'energy_level' => 'Low',
        ]);

        return [$hobby, $activity];
    }

    public function test_public_users_only_see_active_public_categories_and_activities(): void
    {
        [$publicCat, $publicActivity] = $this->createCategoryWithActivity('Reading', 'Read a Book', Hobby::VISIBILITY_PUBLIC, true);
        [$orgOnlyCat, $orgOnlyActivity] = $this->createCategoryWithActivity('Workplace', 'Desk Stretch', Hobby::VISIBILITY_ORGANIZATION_ONLY, true);
        [$inactiveCat, $inactiveActivity] = $this->createCategoryWithActivity('Archived', 'Old Challenge', Hobby::VISIBILITY_PUBLIC, false);

        $publicUser = $this->makeUser();
        Sanctum::actingAs($publicUser);

        // /access/categories returns only active public categories.
        $catalogIds = collect($this->getJson('/api/v1/access/categories')->assertOk()->json('categories'))
            ->pluck('id')
            ->all();
        $this->assertSame([(string) $publicCat->id], $catalogIds);

        // /hobbies returns only active public categories.
        $hobbyIds = collect($this->getJson('/api/v1/hobbies')->assertOk()->json('0'))
            ->pluck('id')
            ->all();
        $this->assertSame([$publicCat->id], $hobbyIds);

        // Direct show on hidden/inactive categories or activities returns 404.
        $this->getJson("/api/v1/hobbies/{$orgOnlyCat->id}")->assertNotFound();
        $this->getJson("/api/v1/hobbies/{$inactiveCat->id}")->assertNotFound();
        $this->getJson("/api/v1/activities/{$publicActivity->id}")->assertOk();
        $this->getJson("/api/v1/activities/{$orgOnlyActivity->id}")->assertNotFound();
        $this->getJson("/api/v1/activities/{$inactiveActivity->id}")->assertNotFound();

        // /user-activities/all only returns public active activities.
        $allTitles = collect($this->getJson('/api/v1/user-activities/all')->assertOk()->json('0'))
            ->pluck('activity_title')
            ->all();
        $this->assertSame(['Read a Book'], $allTitles);

        // /search-activities hides org-only and inactive activities.
        $searchTitles = collect($this->getJson('/api/v1/search-activities')->assertOk()->json('0'))
            ->pluck('activity_title')
            ->all();
        $this->assertSame(['Read a Book'], $searchTitles);

        // Cannot attach org-only category via /user/hobbies.
        $this->postJson('/api/v1/user/hobbies', ['hobby_ids' => [$orgOnlyCat->id]])
            ->assertUnprocessable();
    }

    public function test_unconfigured_organization_defaults_to_all_active_public_categories(): void
    {
        [$publicA, $publicActivityA] = $this->createCategoryWithActivity('Reading', 'Quiet Reading', Hobby::VISIBILITY_PUBLIC, true);
        [$publicB, $publicActivityB] = $this->createCategoryWithActivity('Exercise', 'Brisk Walk', Hobby::VISIBILITY_PUBLIC, true);
        [$orgOnly, $orgOnlyActivity] = $this->createCategoryWithActivity('Workplace', 'Desk Mobility', Hobby::VISIBILITY_ORGANIZATION_ONLY, true);

        $org = $this->createActiveOrg();
        $member = $this->createActiveMember($org);

        Sanctum::actingAs($member);

        $catalogIds = collect($this->getJson('/api/v1/access/categories')->assertOk()->json('categories'))
            ->pluck('id')
            ->all();
        $this->assertEqualsCanonicalizing([(string) $publicA->id, (string) $publicB->id], $catalogIds);
        $this->assertNotContains((string) $orgOnly->id, $catalogIds);

        // Focus activities also default to all active public categories.
        $focusIds = collect($this->getJson('/api/v1/organization/focus-activities')->assertOk()->json('data'))
            ->pluck('id')
            ->all();
        $this->assertEqualsCanonicalizing([$publicActivityA->id, $publicActivityB->id], $focusIds);
        $this->assertNotContains($orgOnlyActivity->id, $focusIds);
    }

    public function test_admin_can_toggle_category_visibility_and_assign_org_app_categories(): void
    {
        [$publicReading, $readingActivity] = $this->createCategoryWithActivity('Reading', 'Book Chapter', Hobby::VISIBILITY_PUBLIC, true);
        [$publicExercise, $exerciseActivity] = $this->createCategoryWithActivity('Exercise', 'Quick Jog', Hobby::VISIBILITY_PUBLIC, true);
        [$workplace, $workplaceActivity] = $this->createCategoryWithActivity('Workplace', 'Team Desk Stretch', Hobby::VISIBILITY_PUBLIC, true);

        $org = $this->createActiveOrg('Alpha Org');
        $otherOrg = $this->createActiveOrg('Beta Org');
        $alphaMember = $this->createActiveMember($org);
        $betaMember = $this->createActiveMember($otherOrg);

        $this->actingAsManager();

        // Admin marks Workplace as organization_only.
        $this->patch("/dashboard/categories/{$workplace->id}/visibility", [
            'visibility' => Hobby::VISIBILITY_ORGANIZATION_ONLY,
        ])->assertRedirect();
        $this->assertSame(Hobby::VISIBILITY_ORGANIZATION_ONLY, $workplace->fresh()->visibility);

        // Admin assigns ONLY Workplace + Reading to Alpha Org.
        $this->put("/dashboard/organizations/{$org->id}/categories", [
            'category_ids' => [$workplace->id, $publicReading->id],
        ])->assertRedirect(route('admin.organizations.show', $org));

        $this->assertTrue($org->fresh()->app_categories_configured);
        $this->assertDatabaseHas('organization_audit_logs', [
            'organization_id' => $org->id,
            'action' => AuditAction::ORGANIZATION_CATEGORIES_UPDATED->value,
        ]);

        // Alpha member sees ONLY Workplace and Reading (NOT Exercise).
        Sanctum::actingAs($alphaMember);
        $alphaCatalogIds = collect($this->getJson('/api/v1/access/categories')->assertOk()->json('categories'))
            ->pluck('id')
            ->all();
        $this->assertEqualsCanonicalizing([(string) $workplace->id, (string) $publicReading->id], $alphaCatalogIds);

        $alphaTitles = collect($this->getJson('/api/v1/user-activities/all')->assertOk()->json('0'))
            ->pluck('activity_title')
            ->all();
        $this->assertEqualsCanonicalizing(['Team Desk Stretch', 'Book Chapter'], $alphaTitles);

        $this->getJson("/api/v1/activities/{$workplaceActivity->id}")->assertOk();
        $this->getJson("/api/v1/activities/{$readingActivity->id}")->assertOk();
        $this->getJson("/api/v1/activities/{$exerciseActivity->id}")->assertNotFound();

        // Beta Org (unconfigured) still defaults to public categories only (Reading + Exercise, NOT Workplace).
        Sanctum::actingAs($betaMember);
        $betaCatalogIds = collect($this->getJson('/api/v1/access/categories')->assertOk()->json('categories'))
            ->pluck('id')
            ->all();
        $this->assertEqualsCanonicalizing([(string) $publicReading->id, (string) $publicExercise->id], $betaCatalogIds);
        $this->assertNotContains((string) $workplace->id, $betaCatalogIds);

        // Resetting Alpha Org back to default restores public categories only.
        $this->actingAsManager();
        $this->put("/dashboard/organizations/{$org->id}/categories", [
            'reset_to_default' => 1,
        ])->assertRedirect(route('admin.organizations.show', $org));
        $this->assertFalse($org->fresh()->app_categories_configured);

        Sanctum::actingAs($alphaMember);
        $resetCatalogIds = collect($this->getJson('/api/v1/access/categories')->assertOk()->json('categories'))
            ->pluck('id')
            ->all();
        $this->assertEqualsCanonicalizing([(string) $publicReading->id, (string) $publicExercise->id], $resetCatalogIds);
    }

    public function test_focus_session_categories_scope_mobile_and_dashboard_lists_and_block_unassigned_start(): void
    {
        Event::fake();
        Queue::fake();

        [$publicReading, $readingActivity] = $this->createCategoryWithActivity('Reading', 'Reading Sprint', Hobby::VISIBILITY_PUBLIC, true, 15);
        [$workplace, $workplaceActivity] = $this->createCategoryWithActivity('Workplace', 'Workplace Reset Walk', Hobby::VISIBILITY_ORGANIZATION_ONLY, true, 15);

        $org = $this->createActiveOrg('Focus Org');
        $orgAdmin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $member = $this->createActiveMember($org);

        // Create a team in the org.
        $this->actingAsDashboard($orgAdmin);
        $teamId = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Core Squad',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $member->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated()->json('data.id');

        // Pivot Admin assigns ONLY Workplace to Focus Session Challenges.
        $this->actingAsManager();
        $this->put("/dashboard/organizations/{$org->id}/focus-categories", [
            'focus_category_ids' => [$workplace->id],
        ])->assertRedirect(route('admin.organizations.show', $org));

        $this->assertTrue($org->fresh()->focus_categories_configured);
        $this->assertTrue(OrganizationAuditLog::query()
            ->where('organization_id', $org->id)
            ->where('action', AuditAction::ORGANIZATION_FOCUS_CATEGORIES_UPDATED->value)
            ->exists());

        // Corporate dashboard focus-activities only returns Workplace activity.
        $this->actingAsDashboard($orgAdmin);
        $dashIds = collect($this->getJson("/api/v1/organizations/{$org->id}/focus-activities")->assertOk()->json('data'))
            ->pluck('id')
            ->all();
        $this->assertSame([$workplaceActivity->id], $dashIds);

        // Filtering dashboard by unassigned category returns empty.
        $this->assertSame(
            [],
            $this->getJson("/api/v1/organizations/{$org->id}/focus-activities?hobby_id={$publicReading->id}")
                ->assertOk()
                ->json('data'),
        );

        // Mobile focus-activities only returns Workplace activity.
        Sanctum::actingAs($leader);
        $mobileIds = collect($this->getJson('/api/v1/organization/focus-activities')->assertOk()->json('data'))
            ->pluck('id')
            ->all();
        $this->assertSame([$workplaceActivity->id], $mobileIds);

        // Starting a focus session with an unassigned category's activity is rejected with 422.
        $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_id' => $readingActivity->id,
            'participant_user_ids' => [$leader->id, $member->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('activity_id');

        // Starting a focus session with the assigned Workplace activity succeeds.
        $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_id' => $workplaceActivity->id,
            'participant_user_ids' => [$leader->id, $member->id],
        ])->assertCreated()->assertJsonPath('data.activity.id', $workplaceActivity->id);

        // Sanity check: OrganizationCategoryService reflects both scopes independently.
        $service = app(OrganizationCategoryService::class);
        $this->assertSame([$publicReading->id], $service->allowedHobbyIdsForOrganization($org->fresh(), OrganizationCategoryScope::APP));
        $this->assertSame([$workplace->id], $service->allowedHobbyIdsForOrganization($org->fresh(), OrganizationCategoryScope::FOCUS_SESSION));
    }
}
