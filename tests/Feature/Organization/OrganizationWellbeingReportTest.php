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

class OrganizationWellbeingReportTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_premium_admin_receives_converted_energy_distribution_and_check_ins(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();

        $this->seedWellbeingMetric($organization, $users, $day, [
            'score' => 4.2,
            'check_ins' => 25,
            'mood_responders' => 21,
            'distribution' => ['happy' => 15, 'calm' => 10],
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing?range=7d")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'range',
                    'period',
                    'min_group_size',
                    'features',
                    'data' => [
                        'organizational_energy_index',
                        'mood_distribution',
                        'weekly_mood_distribution',
                        'check_in_count',
                    ],
                    'suppression_reasons',
                ],
            ])
            ->assertJsonPath('data.range', '7d')
            ->assertJsonPath('data.features.wellbeing_reports', true)
            ->assertJsonPath('data.data.organizational_energy_index.period_value', 80)
            ->assertJsonPath('data.data.organizational_energy_index.weekly.0.energy_index', 80)
            ->assertJsonPath('data.data.mood_distribution.happy', 15)
            ->assertJsonPath('data.data.mood_distribution.calm', 10)
            ->assertJsonPath('data.data.check_in_count', 25);

        $json = $response->getContent();
        foreach ($users as $user) {
            $this->assertStringNotContainsString($user->email, $json);
        }
        $this->assertStringNotContainsString('member_fingerprint', $json);
    }

    public function test_custom_package_receives_wellbeing_like_premium(): void
    {
        $organization = $this->organization(Package::CUSTOM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing?range=30d")
            ->assertOk()
            ->assertJsonPath('data.features.wellbeing_reports', true);
    }

    public function test_standard_package_is_denied_the_wellbeing_feature(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing")
            ->assertForbidden();
    }

    public function test_tenant_scope_and_member_authorization_are_preserved(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $otherOrganization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $member = $this->makeOrgUser($organization, OrganizationRole::ORG_MEMBER);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$otherOrganization->id}/reports/wellbeing")
            ->assertNotFound();

        $this->actingAsDashboard($member);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing")
            ->assertForbidden();
    }

    public function test_weekly_grouping_and_energy_conversion_use_weighted_mood_averages(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $monday = now('UTC')->startOfWeek(Carbon::MONDAY)->subWeek();
        $tuesday = $monday->copy()->addDay();

        $this->seedWellbeingMetric($organization, $users, $monday, [
            'score' => 3,
            'check_ins' => 20,
            'mood_responders' => 20,
            'distribution' => ['neutral' => 20],
        ]);
        $this->seedWellbeingMetric($organization, $users, $tuesday, [
            'score' => 5,
            'check_ins' => 20,
            'mood_responders' => 20,
            'distribution' => ['happy' => 20],
        ]);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing?range=30d")
            ->assertOk()
            ->assertJsonPath('data.data.organizational_energy_index.period_value', 75)
            ->assertJsonPath('data.data.organizational_energy_index.weekly.0.energy_index', 75)
            ->assertJsonPath('data.data.check_in_count', 40)
            ->assertJsonPath('data.data.mood_distribution.neutral', 20)
            ->assertJsonPath('data.data.mood_distribution.happy', 20);
    }

    public function test_mood_and_check_ins_are_suppressed_below_twenty_distinct_responses(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 19);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();

        $this->seedWellbeingMetric($organization, $users, $day, [
            'score' => 4.5,
            'check_ins' => 100,
            'mood_responders' => 19,
            'distribution' => ['happy' => 100],
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.organizational_energy_index.period_value', null)
            ->assertJsonPath('data.data.mood_distribution', null)
            ->assertJsonPath('data.data.check_in_count', null);

        $reasons = $response->json('data.suppression_reasons');
        $this->assertArrayHasKey('organizational_energy_index', $reasons);
        $this->assertArrayHasKey('mood_distribution', $reasons);
        $this->assertArrayHasKey('check_ins', $reasons);
    }

    public function test_missing_source_data_is_unavailable_not_fabricated(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.organizational_energy_index.period_value', null)
            ->assertJsonPath('data.data.mood_distribution', null)
            ->assertJsonPath('data.data.check_in_count', null)
            ->assertJsonPath('data.suppression_reasons.organizational_energy_index', 'Wellbeing data is unavailable for the selected range.')
            ->assertJsonPath('data.suppression_reasons.mood_distribution', 'No organization daily metric data is available for the selected range.')
            ->assertJsonPath('data.suppression_reasons.check_ins', 'No organization daily metric data is available for the selected range.');
    }

    public function test_invalid_range_is_rejected(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/wellbeing?range=14d")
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
     * @param  array{score: float, check_ins: int, mood_responders: int, distribution: array<string, int>}  $values
     */
    private function seedWellbeingMetric(
        Organization $organization,
        array $users,
        Carbon $day,
        array $values,
    ): void {
        $version = (string) Str::uuid();
        $now = now('UTC');

        DB::table('organization_daily_metrics')->insert([
            'organization_id' => $organization->id,
            'metric_date' => $day->toDateString(),
            'eligible_members' => count($users),
            'active_members' => count($users),
            'access_attempts' => 0,
            'challenge_acceptances' => 0,
            'focus_minutes' => 0,
            'reclaimed_minutes' => 0,
            'monotasking_blocks' => 0,
            'context_switches_prevented' => 0,
            'active_streak_users' => 0,
            'mood_response_count' => $values['check_ins'],
            'average_mood_score' => $values['score'],
            'onboarding_completed' => 0,
            'challenges_completed' => 0,
            'challenge_participants' => 0,
            'blocking_members' => 0,
            'mood_responders' => $values['mood_responders'],
            'mood_distribution' => json_encode($values['distribution'], JSON_THROW_ON_ERROR),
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

        foreach (array_slice($users, 0, min($values['mood_responders'], count($users))) as $user) {
            DB::table('organization_report_participants')->insert([
                'organization_id' => $organization->id,
                'metric_key' => 'mood_responders',
                'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                'member_fingerprint' => OrganizationReportParticipant::fingerprintFor($organization->id, $user->id),
                'metric_date' => $day->toDateString(),
                'report_version' => $version,
            ]);
        }
    }
}
