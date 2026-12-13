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

class OrganizationChallengesReportTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_authorized_admin_receives_challenge_goal_group_and_article_aggregates(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();

        $this->seedDailyMetric($organization, $users, $day, [
            'eligible_members' => 20,
            'challenge_acceptances' => 12,
            'challenges_completed' => 8,
            'goals_total' => 10,
            'goals_completed' => 7,
            'group_sessions' => 3,
            'group_participants' => 20,
            'articles_assigned' => 6,
            'articles_saved' => 4,
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=7d")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'range',
                    'period',
                    'min_group_size',
                    'features',
                    'data' => [
                        'challenge_participation',
                        'accepted_vs_completed',
                        'goal_achievement',
                        'group_challenges',
                        'articles',
                        'work_category_challenges',
                    ],
                    'suppression_reasons',
                ],
            ])
            ->assertJsonPath('data.range', '7d')
            ->assertJsonPath('data.min_group_size', 20)
            ->assertJsonPath('data.data.challenge_participation.took_part', 21)
            // Everyone took part, so the not-yet group (0) is below 20 and its derived values are hidden.
            ->assertJsonPath('data.data.challenge_participation.not_yet', null)
            ->assertJsonPath('data.data.challenge_participation.denominator', null)
            ->assertJsonPath('data.data.challenge_participation.participation_percentage', null)
            ->assertJsonPath('data.data.accepted_vs_completed.accepted', 12)
            ->assertJsonPath('data.data.accepted_vs_completed.completed', 8)
            ->assertJsonPath('data.data.accepted_vs_completed.completion_percentage', 66.7)
            ->assertJsonPath('data.data.goal_achievement.period_percentage', 70)
            ->assertJsonPath('data.data.group_challenges.sessions', 3)
            ->assertJsonPath('data.data.group_challenges.distinct_participants', 20)
            ->assertJsonPath('data.data.articles.assigned', 6)
            ->assertJsonPath('data.data.articles.saved', 4)
            ->assertJsonPath('data.data.articles.reads_reported', false)
            ->assertJsonPath('data.data.work_category_challenges.status', 'deferred');

        $json = $response->getContent();
        foreach ($users as $user) {
            $this->assertStringNotContainsString($user->email, $json);
        }
        $this->assertStringNotContainsString('member_fingerprint', $json);
        $this->assertStringNotContainsString('article_title', $json);
    }

    public function test_distinct_participants_below_twenty_suppress_metrics_independently(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $users = $this->createMembers($organization, 19);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();

        $this->seedDailyMetric($organization, $users, $day, [
            'eligible_members' => 20,
            'challenge_acceptances' => 40,
            'challenges_completed' => 20,
            'goals_total' => 30,
            'goals_completed' => 15,
            'group_sessions' => 10,
            'group_participants' => 20,
            'articles_assigned' => 30,
            'articles_saved' => 10,
        ], participantOverrideCounts: [
            'challenges_accepted' => 19,
            'challenges_completed' => 19,
            'challenge_participants' => 19,
            'goals_total' => 19,
            'goals_completed' => 19,
            'group_participants' => 20,
            'articles_assigned' => 19,
            'articles_saved' => 19,
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=30d")
            ->assertOk()
            ->assertJsonPath('data.data.challenge_participation.took_part', null)
            ->assertJsonPath('data.data.accepted_vs_completed.accepted', null)
            ->assertJsonPath('data.data.accepted_vs_completed.completed', null)
            ->assertJsonPath('data.data.goal_achievement.period_percentage', null)
            ->assertJsonPath('data.data.group_challenges.sessions', 10)
            ->assertJsonPath('data.data.group_challenges.distinct_participants', 20)
            ->assertJsonPath('data.data.articles.assigned', null)
            ->assertJsonPath('data.data.articles.saved', null);

        $reasons = $response->json('data.suppression_reasons');
        $this->assertArrayHasKey('challenge_participation', $reasons);
        $this->assertArrayHasKey('accepted_challenges', $reasons);
        $this->assertArrayHasKey('completed_challenges', $reasons);
        $this->assertArrayHasKey('goal_achievement', $reasons);
        $this->assertArrayHasKey('articles_assigned', $reasons);
        $this->assertArrayHasKey('articles_saved', $reasons);
    }

    public function test_weekly_goal_counts_are_hidden_below_twenty_and_released_at_twenty(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users = [...$this->createMembers($organization, 19), $admin];
        // Two separate weeks in the 30-day range: one with 19 goal contributors, one with 20.
        $smallWeekDay = now('UTC')->startOfDay()->subDays(14)->startOfWeek(Carbon::MONDAY);
        $largeWeekDay = now('UTC')->startOfDay()->subDays(7)->startOfWeek(Carbon::MONDAY);
        $values = [
            'eligible_members' => 20,
            'challenge_acceptances' => 0,
            'challenges_completed' => 0,
            'goals_total' => 3,
            'goals_completed' => 1,
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
        ];

        $this->seedDailyMetric($organization, $users, $smallWeekDay, $values, participantOverrideCounts: [
            'goals_total' => 19,
            'goals_completed' => 19,
        ]);
        $this->seedDailyMetric($organization, $users, $largeWeekDay, ['goals_total' => 40, 'goals_completed' => 25] + $values);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=30d")
            ->assertOk();

        $weeks = collect($response->json('data.data.goal_achievement.weekly'))->keyBy('week_start');
        $small = $weeks->get($smallWeekDay->toDateString());
        $large = $weeks->get($largeWeekDay->toDateString());

        $this->assertNotNull($small);
        $this->assertNull($small['achievement_percentage']);
        $this->assertNull($small['total_goals']);
        $this->assertNull($small['completed_goals']);
        $this->assertStringContainsString('Fewer than 20 distinct members', (string) $small['suppression_reason']);
        $this->assertArrayHasKey(
            'goal_achievement.'.$smallWeekDay->toDateString(),
            $response->json('data.suppression_reasons'),
        );

        $this->assertNotNull($large);
        $this->assertSame(62.5, $large['achievement_percentage']);
        $this->assertSame(40, $large['total_goals']);
        $this->assertSame(25, $large['completed_goals']);
        $this->assertNull($large['suppression_reason']);
    }

    public function test_zero_goal_week_and_zero_participant_values_are_safe(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();

        $this->seedDailyMetric($organization, $users, $day, [
            'eligible_members' => 20,
            'challenge_acceptances' => 0,
            'challenges_completed' => 0,
            'goals_total' => 0,
            'goals_completed' => 0,
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=7d")
            ->assertOk();

        $this->assertSame(0, $response->json('data.data.accepted_vs_completed.accepted'));
        $this->assertSame(0, $response->json('data.data.accepted_vs_completed.completed'));
        $this->assertNull($response->json('data.data.accepted_vs_completed.completion_percentage'));
        $this->assertSame(
            null,
            $response->json('data.data.goal_achievement.period_percentage'),
        );
        $goalReasonExists = collect($response->json('data.suppression_reasons'))
            ->contains(fn ($reason) => str_contains((string) $reason, 'No goals were recorded'));
        $this->assertTrue($goalReasonExists);
    }

    public function test_tenant_scope_and_member_authorization_are_preserved(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $otherOrganization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $member = $this->makeOrgUser($organization, OrganizationRole::ORG_MEMBER);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$otherOrganization->id}/reports/challenges")
            ->assertNotFound();

        $this->actingAsDashboard($member);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges")
            ->assertForbidden();
    }

    public function test_standard_and_premium_and_invalid_ranges_follow_shared_rules(): void
    {
        foreach ([Package::STANDARD, Package::PREMIUM] as $package) {
            $organization = $this->organization($package);
            $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

            $this->actingAsDashboard($admin);
            $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=30d")
                ->assertOk()
                ->assertJsonPath('data.range', '30d');

            $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=14d")
                ->assertUnprocessable()
                ->assertJsonValidationErrors('range');
        }
    }

    public function test_not_yet_group_below_twenty_hides_its_derived_values(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;

        // 21 took part out of 40 eligible: 19 have not, which is a group below 20.
        $this->seedDailyMetric($organization, $users, now('UTC')->startOfDay()->subDay(), [
            'eligible_members' => 40,
            'challenge_acceptances' => 12,
            'challenges_completed' => 8,
            'goals_total' => 0,
            'goals_completed' => 0,
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.challenge_participation.took_part', 21)
            ->assertJsonPath('data.data.challenge_participation.not_yet', null)
            ->assertJsonPath('data.data.challenge_participation.denominator', null)
            ->assertJsonPath('data.data.challenge_participation.participation_percentage', null);
        $this->assertSame(
            'Fewer than 20 distinct members have not taken part in the selected range, so not_yet, denominator and participation_percentage are hidden.',
            $response->json('data.suppression_reasons')['challenge_participation.not_yet'] ?? null,
        );
    }

    public function test_not_yet_group_of_twenty_or_more_is_reported(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;

        // 21 took part out of 41 eligible: 20 have not.
        $this->seedDailyMetric($organization, $users, now('UTC')->startOfDay()->subDay(), [
            'eligible_members' => 41,
            'challenge_acceptances' => 12,
            'challenges_completed' => 8,
            'goals_total' => 0,
            'goals_completed' => 0,
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
        ]);

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.challenge_participation.took_part', 21)
            ->assertJsonPath('data.data.challenge_participation.not_yet', 20)
            ->assertJsonPath('data.data.challenge_participation.denominator', 41)
            ->assertJsonPath('data.data.challenge_participation.participation_percentage', 51.2);
        $this->assertArrayNotHasKey('challenge_participation.not_yet', $response->json('data.suppression_reasons'));
    }

    public function test_completion_percentage_never_exceeds_one_hundred(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $users = $this->createMembers($organization, 20);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;

        // More completions than acceptances: challenges accepted before the range finished inside it.
        $this->seedDailyMetric($organization, $users, now('UTC')->startOfDay()->subDay(), [
            'eligible_members' => 21,
            'challenge_acceptances' => 5,
            'challenges_completed' => 9,
            'goals_total' => 0,
            'goals_completed' => 0,
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
        ]);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/challenges?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.accepted_vs_completed.accepted', 5)
            ->assertJsonPath('data.data.accepted_vs_completed.completed', 9)
            ->assertJsonPath('data.data.accepted_vs_completed.completion_percentage', 100);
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
     * @param  array<string, int>  $values
     * @param  array<string, int>  $participantOverrideCounts
     */
    private function seedDailyMetric(
        Organization $organization,
        array $users,
        Carbon $day,
        array $values,
        array $participantOverrideCounts = [],
    ): void {
        $version = (string) Str::uuid();
        $now = now('UTC');

        DB::table('organization_daily_metrics')->insert([
            'organization_id' => $organization->id,
            'metric_date' => $day->toDateString(),
            'eligible_members' => $values['eligible_members'],
            'active_members' => count($users),
            'access_attempts' => 0,
            'challenge_acceptances' => $values['challenge_acceptances'],
            'focus_minutes' => 0,
            'reclaimed_minutes' => 0,
            'monotasking_blocks' => 0,
            'context_switches_prevented' => 0,
            'active_streak_users' => 0,
            'mood_response_count' => 0,
            'average_mood_score' => null,
            'onboarding_completed' => 0,
            'challenges_completed' => $values['challenges_completed'],
            'challenge_participants' => count($users),
            'blocking_members' => 0,
            'mood_responders' => 0,
            'mood_distribution' => null,
            'goals_total' => $values['goals_total'],
            'goals_completed' => $values['goals_completed'],
            'screen_time_minutes' => 0,
            'group_sessions' => $values['group_sessions'],
            'group_participants' => $values['group_participants'],
            'articles_assigned' => $values['articles_assigned'],
            'articles_saved' => $values['articles_saved'],
            'report_version' => $version,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $metricKeys = [
            'challenges_accepted',
            'challenges_completed',
            'challenge_participants',
            'goals_total',
            'goals_completed',
            'group_participants',
            'articles_assigned',
            'articles_saved',
        ];
        $participantRows = [];
        foreach ($metricKeys as $metricKey) {
            $count = $participantOverrideCounts[$metricKey] ?? count($users);
            foreach (array_slice($users, 0, min($count, count($users))) as $user) {
                $participantRows[] = [
                    'organization_id' => $organization->id,
                    'metric_key' => $metricKey,
                    'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                    'member_fingerprint' => OrganizationReportParticipant::fingerprintFor($organization->id, $user->id),
                    'metric_date' => $day->toDateString(),
                    'report_version' => $version,
                ];
            }
        }
        DB::table('organization_report_participants')->insert($participantRows);
    }
}
