<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\OrganizationPermission;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\Package;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationReportParticipant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationBaselineReportTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_premium_admin_can_compare_locked_baseline_with_current_period(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;

        $baseline = $organization->baselines()->create([
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 10,
            'avg_access_attempts' => 1,
            'avg_reclaimed_minutes' => 3,
            'avg_mood_score' => 3,
            'source' => 'admin_import',
            'locked_at' => now()->subDay(),
        ]);

        $day = now('UTC')->startOfDay()->subDay();
        // 21 active members on each of the two days = 42 active member-days. Current values are
        // per active member per day: focus 630 / 42 = 15, blocked 63 / 42 = 1.5, reclaimed 189 / 42 = 4.5.
        $this->seedCurrentMetric($organization, $users, $day, 420, 42, 126, 3, 20);
        $this->seedCurrentMetric($organization, $users, $day->copy()->subDay(), 210, 21, 63, 5, 20);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline?range=7d")
            ->assertOk()
            ->assertJsonPath('data.range', '7d')
            ->assertJsonPath('data.features.baseline_reports', true)
            ->assertJsonPath('data.data.baseline.id', $baseline->id)
            ->assertJsonPath('data.data.metrics.focus_minutes_per_day.baseline_value', 10)
            ->assertJsonPath('data.data.metrics.focus_minutes_per_day.current_value', 15)
            ->assertJsonPath('data.data.metrics.focus_minutes_per_day.percentage_change', 50)
            ->assertJsonPath('data.data.metrics.blocked_opens_per_day.baseline_value', 1)
            ->assertJsonPath('data.data.metrics.blocked_opens_per_day.current_value', 1.5)
            ->assertJsonPath('data.data.metrics.blocked_opens_per_day.percentage_change', 50)
            ->assertJsonPath('data.data.metrics.reclaimed_minutes_per_day.baseline_value', 3)
            ->assertJsonPath('data.data.metrics.reclaimed_minutes_per_day.current_value', 4.5)
            ->assertJsonPath('data.data.metrics.reclaimed_minutes_per_day.percentage_change', 50)
            ->assertJsonPath('data.data.metrics.average_mood.baseline_value', 3)
            ->assertJsonPath('data.data.metrics.average_mood.current_value', 4)
            ->assertJsonPath('data.data.metrics.average_mood.percentage_change', 33.3);

        foreach ($users as $user) {
            $this->assertStringNotContainsString($user->email, $response->getContent());
        }
        $this->assertStringNotContainsString('member_fingerprint', $response->getContent());
    }

    public function test_custom_package_receives_baseline_report(): void
    {
        $organization = $this->organization(Package::CUSTOM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline")
            ->assertOk()
            ->assertJsonPath('data.features.baseline_reports', true)
            ->assertJsonPath('data.data.baseline', null);
    }

    public function test_standard_package_is_denied_report_create_and_lock_operations(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $baseline = $organization->baselines()->create([
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 3,
            'source' => 'admin_import',
        ]);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline")
            ->assertForbidden();
        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", [
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
        ])->assertForbidden();
        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline/{$baseline->id}/lock")
            ->assertForbidden();
    }

    public function test_premium_create_and_lock_operations_work(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $admin = $this->makeStaff(PivotRole::PIVOT_SUPER_ADMIN);

        $this->actingAsDashboard($admin);
        $created = $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", [
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 3,
            'lock_now' => false,
        ])->assertCreated();

        $baselineId = $created->json('data.id');
        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline/{$baselineId}/lock")
            ->assertOk();

        $this->assertNotNull(
            DB::table('organization_baselines')->where('id', $baselineId)->value('locked_at'),
        );
    }

    public function test_organization_owner_can_create_and_lock_a_baseline_for_their_own_organization(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);

        $this->actingAsDashboard($owner);
        $created = $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", [
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 3,
            'lock_now' => false,
        ])->assertCreated();

        $baselineId = $created->json('data.id');
        $this->assertNull(DB::table('organization_baselines')->where('id', $baselineId)->value('locked_at'));

        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline/{$baselineId}/lock")
            ->assertOk();

        $this->assertNotNull(
            DB::table('organization_baselines')->where('id', $baselineId)->value('locked_at'),
        );
        $this->assertSame(
            $organization->id,
            (int) DB::table('organization_baselines')->where('id', $baselineId)->value('organization_id'),
        );
    }

    public function test_only_the_owner_and_pivot_super_admin_may_manage_baselines(): void
    {
        $organization = $this->organization(Package::PREMIUM);

        $allowed = [
            'ORG_OWNER' => $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER),
            'PIVOT_SUPER_ADMIN' => $this->makeStaff(PivotRole::PIVOT_SUPER_ADMIN),
        ];
        $denied = [
            'ORG_ADMIN' => $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN),
            'ORG_ANALYST' => $this->makeOrgUser($organization, OrganizationRole::ORG_ANALYST),
            'PIVOT_SUPPORT' => $this->makeStaff(PivotRole::PIVOT_SUPPORT),
        ];

        $payload = [
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
        ];

        foreach ($allowed as $label => $user) {
            $this->actingAsDashboard($user);
            $created = $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", $payload)
                ->assertCreated();
            $this->postJson(
                "/api/v1/organizations/{$organization->id}/reports/baseline/{$created->json('data.id')}/lock",
            )->assertOk("{$label} must be able to lock a baseline.");
        }

        $baseline = $organization->baselines()->latest('id')->firstOrFail();

        foreach ($denied as $label => $user) {
            $this->actingAsDashboard($user);
            $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", $payload)
                ->assertForbidden("{$label} must not be able to create a baseline.");
            $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline/{$baseline->id}/lock")
                ->assertForbidden("{$label} must not be able to lock a baseline.");
        }

        // A plain member is stopped by the tenant guard before authorization is reached.
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_MEMBER));
        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", $payload)
            ->assertForbidden();

        // Reading reports is unchanged: the analyst and the admin still may.
        foreach ([$denied['ORG_ADMIN'], $denied['ORG_ANALYST']] as $reader) {
            $this->actingAsDashboard($reader);
            $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline")->assertOk();
        }
    }

    public function test_the_reporting_settings_permission_is_held_only_by_the_owner(): void
    {
        $this->assertContains(
            OrganizationPermission::ORGANIZATION_MANAGE_REPORTING_SETTINGS,
            OrganizationRole::ORG_OWNER->permissions(),
        );

        foreach ([OrganizationRole::ORG_ADMIN, OrganizationRole::ORG_ANALYST, OrganizationRole::ORG_MEMBER] as $role) {
            $this->assertNotContains(
                OrganizationPermission::ORGANIZATION_MANAGE_REPORTING_SETTINGS,
                $role->permissions(),
                "{$role->value} must not hold organization.reporting_settings.manage.",
            );
        }

        $this->assertTrue(PivotRole::PIVOT_SUPER_ADMIN->grants(OrganizationPermission::ORGANIZATION_MANAGE_REPORTING_SETTINGS));
        $this->assertFalse(PivotRole::PIVOT_SUPPORT->grants(OrganizationPermission::ORGANIZATION_MANAGE_REPORTING_SETTINGS));
    }

    public function test_an_owner_cannot_manage_baselines_for_another_organization(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $otherOrganization = $this->organization(Package::PREMIUM);
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);
        $otherOwner = $this->makeOrgUser($otherOrganization, OrganizationRole::ORG_OWNER);

        $foreignBaseline = $otherOrganization->baselines()->create([
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
            'source' => 'admin_import',
        ]);

        $this->actingAsDashboard($owner);
        $this->postJson("/api/v1/organizations/{$otherOrganization->id}/reports/baseline", [
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
        ])->assertNotFound();
        $this->postJson("/api/v1/organizations/{$otherOrganization->id}/reports/baseline/{$foreignBaseline->id}/lock")
            ->assertNotFound();

        // The other organization's baseline is untouched, and it is not reachable through the
        // owner's own organization either.
        $this->assertNull($foreignBaseline->fresh()->locked_at);
        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline/{$foreignBaseline->id}/lock")
            ->assertNotFound();
        $this->assertNull($foreignBaseline->fresh()->locked_at);

        $this->actingAsDashboard($otherOwner);
        $this->postJson("/api/v1/organizations/{$otherOrganization->id}/reports/baseline/{$foreignBaseline->id}/lock")
            ->assertOk();
        $this->assertNotNull($foreignBaseline->fresh()->locked_at);
    }

    public function test_package_gating_still_applies_to_the_owner(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);

        $baseline = $organization->baselines()->create([
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
            'source' => 'admin_import',
        ]);

        $this->actingAsDashboard($owner);
        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", [
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
        ])->assertForbidden();
        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline/{$baseline->id}/lock")
            ->assertForbidden();
        $this->assertNull($baseline->fresh()->locked_at);
    }

    public function test_missing_and_unlocked_baselines_are_not_compared(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline?range=30d")
            ->assertOk()
            ->assertJsonPath('data.data.baseline', null)
            ->assertJsonPath('data.data.metrics.focus_minutes_per_day.percentage_change', null);

        $organization->baselines()->create([
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 3,
            'source' => 'admin_import',
            'locked_at' => null,
        ]);

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline?range=30d")
            ->assertOk()
            ->assertJsonPath('data.data.baseline', null);
    }

    public function test_zero_baseline_values_and_missing_current_data_return_no_percentage(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users = $this->createMembers($organization, 20);
        $users[] = $admin;
        $organization->baselines()->create([
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 0,
            'avg_access_attempts' => 0,
            'avg_reclaimed_minutes' => 0,
            'avg_mood_score' => null,
            'source' => 'admin_import',
            'locked_at' => now(),
        ]);
        $this->seedCurrentMetric(
            $organization,
            $users,
            now('UTC')->startOfDay()->subDay(),
            300,
            10,
            60,
            4,
            20,
        );

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline?range=7d")
            ->assertOk();

        $this->assertNull($response->json('data.data.metrics.focus_minutes_per_day.percentage_change'));
        $this->assertStringContainsString(
            'value is zero',
            (string) $response->json('data.data.metrics.focus_minutes_per_day.suppression_reason'),
        );
        $this->assertStringContainsString(
            'unavailable',
            (string) $response->json('data.data.metrics.average_mood.suppression_reason'),
        );
    }

    public function test_behavioral_metrics_below_twenty_are_suppressed(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 19);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $organization->baselines()->create([
            'baseline_start' => now()->subMonths(3)->toDateString(),
            'baseline_end' => now()->subMonths(2)->toDateString(),
            'active_users' => 20,
            'avg_focus_minutes' => 300,
            'avg_access_attempts' => 10,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 3,
            'source' => 'admin_import',
            'locked_at' => now(),
        ]);
        $this->seedCurrentMetric($organization, $users, now('UTC')->startOfDay()->subDay(), 600, 20, 120, 4, 19);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline?range=7d")
            ->assertOk();

        foreach ([
            'focus_minutes_per_day',
            'blocked_opens_per_day',
            'reclaimed_minutes_per_day',
            'average_mood',
        ] as $metric) {
            $this->assertNull($response->json("data.data.metrics.{$metric}.percentage_change"));
            $this->assertNotNull($response->json("data.data.metrics.{$metric}.suppression_reason"));
        }
    }

    public function test_tenant_scope_and_member_authorization_are_preserved(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $otherOrganization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $member = $this->makeOrgUser($organization, OrganizationRole::ORG_MEMBER);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$otherOrganization->id}/reports/baseline")
            ->assertNotFound();

        $this->actingAsDashboard($member);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline")
            ->assertForbidden();
    }

    public function test_invalid_range_is_rejected(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/baseline?range=14d")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('range');
    }

    private function organization(Package $package): Organization
    {
        return Organization::factory()->create([
            'package_code' => $package,
            'seat_limit' => 30,
        ]);
    }

    /**
     * @return list<\App\Models\User>
     */
    private function createMembers(Organization $organization, int $count): array
    {
        $users = [];
        for ($index = 0; $index < $count; $index++) {
            $users[] = $this->makeMember($organization);
        }

        return $users;
    }

    /**
     * @param  list<\App\Models\User>  $users
     */
    private function seedCurrentMetric(
        Organization $organization,
        array $users,
        Carbon $day,
        int $focusMinutes,
        int $blockedOpens,
        int $reclaimedMinutes,
        float $moodScore,
        int $moodResponders,
    ): void {
        $version = (string) Str::uuid();
        $now = now('UTC');

        DB::table('organization_daily_metrics')->insert([
            'organization_id' => $organization->id,
            'metric_date' => $day->toDateString(),
            'eligible_members' => count($users),
            'active_members' => count($users),
            'access_attempts' => $blockedOpens,
            'challenge_acceptances' => 0,
            'focus_minutes' => $focusMinutes,
            'reclaimed_minutes' => $reclaimedMinutes,
            'monotasking_blocks' => 0,
            'context_switches_prevented' => 0,
            'active_streak_users' => 0,
            'mood_response_count' => $moodResponders,
            'average_mood_score' => $moodScore,
            'onboarding_completed' => 0,
            'challenges_completed' => 0,
            'challenge_participants' => 0,
            'blocking_members' => 0,
            'mood_responders' => $moodResponders,
            'mood_distribution' => json_encode(['happy' => $moodResponders], JSON_THROW_ON_ERROR),
            'goals_total' => 0,
            'goals_completed' => 0,
            'screen_time_minutes' => 0,
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
            'report_version' => $version,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([
            'focus_minutes',
            'blocked_opens',
            'reclaimed_minutes',
            'mood_responders',
        ] as $metricKey) {
            $count = $metricKey === 'mood_responders' ? $moodResponders : min($moodResponders, count($users));
            foreach (array_slice($users, 0, min($count, count($users))) as $user) {
                DB::table('organization_report_participants')->insert([
                    'organization_id' => $organization->id,
                    'metric_key' => $metricKey,
                    'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                    'member_fingerprint' => OrganizationReportParticipant::fingerprintFor($organization->id, $user->id),
                    'metric_date' => $day->toDateString(),
                    'report_version' => $version,
                ]);
            }
        }
    }
}
