<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationReportParticipant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationProductivityReportTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_authorized_admin_receives_aggregate_productivity_metrics(): void
    {
        $organization = $this->organization(Package::PREMIUM, 75.5);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();

        $this->seedDailyMetric($organization, $users, $day, [
            'active_members' => 20,
            'focus_minutes' => 120,
            'reclaimed_minutes' => 60,
            'monotasking_blocks' => 4,
            'access_attempts' => 6,
            'context_switches_prevented' => 3,
            'screen_time_minutes' => 90,
        ]);
        $this->seedDailyMetric($organization, $users, $day->copy()->subDay(), [
            'active_members' => 20,
            'focus_minutes' => 180,
            'reclaimed_minutes' => 120,
            'monotasking_blocks' => 2,
            'access_attempts' => 8,
            'context_switches_prevented' => 5,
            'screen_time_minutes' => 150,
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/productivity?range=7d")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'range',
                    'period',
                    'min_group_size',
                    'features',
                    'data' => [
                        'focus_time_won_back',
                        'average_focus_time',
                        'uninterrupted_focus_blocks',
                        'distractions_stopped',
                        'estimated_productive_capacity_value',
                        'aggregate_screen_time',
                    ],
                    'suppression_reasons',
                ],
            ])
            ->assertJsonPath('data.range', '7d')
            ->assertJsonPath('data.min_group_size', 20)
            ->assertJsonPath('data.data.focus_time_won_back.period_reclaimed_hours', 3)
            ->assertJsonPath('data.data.average_focus_time.period_minutes_per_active_member_per_day', 7.5)
            ->assertJsonPath('data.data.uninterrupted_focus_blocks.period_total', 6)
            ->assertJsonPath('data.data.distractions_stopped.blocked_app_attempts', 14)
            ->assertJsonPath('data.data.distractions_stopped.context_switches_prevented', 8)
            ->assertJsonPath('data.data.estimated_productive_capacity_value', 226.5)
            ->assertJsonPath('data.data.aggregate_screen_time.period_minutes', 240)
            ->assertJsonPath('data.data.aggregate_screen_time.period_hours', 4);

        $json = $response->getContent();
        $this->assertStringNotContainsString('app_name', $json);
        $this->assertStringNotContainsString('package_name', $json);
        $this->assertStringNotContainsString('member_fingerprint', $json);
        foreach ($users as $user) {
            $this->assertStringNotContainsString($user->email, $json);
        }
    }

    public function test_behavioural_metrics_are_suppressed_below_twenty_but_other_organizations_are_isolated(): void
    {
        $organization = $this->organization(Package::STANDARD, 50);
        $users = $this->createMembers($organization, 18);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();
        $this->seedDailyMetric($organization, $users, $day, [
            'active_members' => 20,
            'focus_minutes' => 600,
            'reclaimed_minutes' => 300,
            'monotasking_blocks' => 20,
            'access_attempts' => 20,
            'context_switches_prevented' => 20,
            'screen_time_minutes' => 600,
        ]);

        $other = $this->organization(Package::PREMIUM, 100);
        $otherAdmin = $this->makeOrgUser($other, OrganizationRole::ORG_ADMIN);
        $otherUsers = $this->createMembers($other, 20);
        $otherUsers[] = $otherAdmin;
        $this->seedDailyMetric($other, $otherUsers, $day, [
            'active_members' => 21,
            'focus_minutes' => 2100,
            'reclaimed_minutes' => 900,
            'monotasking_blocks' => 21,
            'access_attempts' => 21,
            'context_switches_prevented' => 21,
            'screen_time_minutes' => 2100,
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/productivity?range=30d")
            ->assertOk()
            ->assertJsonPath('data.data.focus_time_won_back.period_reclaimed_hours', null)
            ->assertJsonPath('data.data.average_focus_time.period_minutes_per_active_member_per_day', null)
            ->assertJsonPath('data.data.uninterrupted_focus_blocks.period_total', null)
            ->assertJsonPath('data.data.distractions_stopped.blocked_app_attempts', null)
            ->assertJsonPath('data.data.distractions_stopped.context_switches_prevented', null)
            ->assertJsonPath('data.data.estimated_productive_capacity_value', null)
            ->assertJsonPath('data.data.aggregate_screen_time.period_minutes', null);

        $reasons = $response->json('data.suppression_reasons');
        $this->assertArrayHasKey('weekly_reclaimed_hours', $reasons);
        $this->assertArrayHasKey('average_focus_time', $reasons);
        $this->assertArrayHasKey('monotasking_blocks', $reasons);
        $this->assertArrayHasKey('blocked_app_attempts', $reasons);
        $this->assertArrayHasKey('context_switches_prevented', $reasons);
        $this->assertArrayHasKey('screen_time', $reasons);
    }

    public function test_missing_source_data_and_hourly_rate_are_not_fabricated(): void
    {
        $organization = $this->organization(Package::STANDARD, null);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/productivity?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.focus_time_won_back.period_reclaimed_hours', null)
            ->assertJsonPath('data.data.average_focus_time.period_minutes_per_active_member_per_day', null)
            ->assertJsonPath('data.data.uninterrupted_focus_blocks.period_total', null)
            ->assertJsonPath('data.data.estimated_productive_capacity_value', null)
            ->assertJsonPath('data.data.aggregate_screen_time.period_minutes', null);

        $organization->update(['reporting_config' => ['blended_hourly_rate' => 'not-a-number']]);
        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/productivity?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.estimated_productive_capacity_value', null);
    }

    public function test_tenant_scope_and_member_authorization_are_preserved(): void
    {
        $organization = $this->organization(Package::PREMIUM, 50);
        $otherOrganization = $this->organization(Package::PREMIUM, 50);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $member = $this->makeOrgUser($organization, OrganizationRole::ORG_MEMBER);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$otherOrganization->id}/reports/productivity")
            ->assertNotFound();

        $this->actingAsDashboard($member);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/productivity")
            ->assertForbidden();
    }

    public function test_standard_and_premium_both_receive_the_productivity_report(): void
    {
        foreach ([Package::STANDARD, Package::PREMIUM] as $package) {
            $organization = $this->organization($package, 100);
            $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

            $this->actingAsDashboard($admin);
            $this->getJson("/api/v1/organizations/{$organization->id}/reports/productivity?range=30d")
                ->assertOk()
                ->assertJsonPath('data.range', '30d');
        }
    }

    public function test_invalid_ranges_return_validation_errors(): void
    {
        $organization = $this->organization(Package::STANDARD, 50);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/productivity?range=14d")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('range');
    }

    private function organization(Package $package, ?float $hourlyRate): Organization
    {
        $reportingConfig = $hourlyRate === null ? null : ['blended_hourly_rate' => $hourlyRate];

        return Organization::factory()->create([
            'package_code' => $package,
            'seat_limit' => 30,
            'reporting_config' => $reportingConfig,
        ]);
    }

    /**
     * @param  list<\App\Models\User>  $users
     * @param  array<string, int>  $values
     */
    private function seedDailyMetric(
        Organization $organization,
        array $users,
        Carbon $day,
        array $values,
    ): void {
        $version = (string) Str::uuid();
        $date = $day->toDateString();
        $now = now('UTC');

        DB::table('organization_daily_metrics')->insert([
            'organization_id' => $organization->id,
            'metric_date' => $date,
            'eligible_members' => count($users),
            'active_members' => $values['active_members'],
            'access_attempts' => $values['access_attempts'],
            'challenge_acceptances' => 0,
            'focus_minutes' => $values['focus_minutes'],
            'reclaimed_minutes' => $values['reclaimed_minutes'],
            'monotasking_blocks' => $values['monotasking_blocks'],
            'context_switches_prevented' => $values['context_switches_prevented'],
            'active_streak_users' => 0,
            'mood_response_count' => 0,
            'average_mood_score' => null,
            'onboarding_completed' => 0,
            'challenges_completed' => 0,
            'challenge_participants' => 0,
            'blocking_members' => 0,
            'mood_responders' => 0,
            'mood_distribution' => null,
            'goals_total' => 0,
            'goals_completed' => 0,
            'screen_time_minutes' => $values['screen_time_minutes'],
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
            'report_version' => $version,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $participantRows = [];
        foreach ([
            'focus_minutes',
            'reclaimed_minutes',
            'monotasking_blocks',
            'blocked_opens',
            'context_switches_prevented',
            'screen_time_minutes',
        ] as $metricKey) {
            foreach ($users as $user) {
                $participantRows[] = [
                    'organization_id' => $organization->id,
                    'metric_key' => $metricKey,
                    'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                    'member_fingerprint' => OrganizationReportParticipant::fingerprintFor(
                        $organization->id,
                        $user->id,
                    ),
                    'metric_date' => $date,
                    'report_version' => $version,
                ];
            }
        }
        DB::table('organization_report_participants')->insert($participantRows);

        $weekStart = $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        DB::table('organization_weekly_metrics')->insertOrIgnore([
            'organization_id' => $organization->id,
            'week_start' => $weekStart,
            'active_members' => $values['active_members'],
            'distinct_participants' => count($users),
            'created_at' => $now,
            'updated_at' => $now,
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
}
