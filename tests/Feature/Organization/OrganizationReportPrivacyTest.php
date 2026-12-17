<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\InvitationStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\Package;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDailyMetric;
use App\Organization\Models\OrganizationInvitation;
use App\Organization\Models\OrganizationReportParticipant;
use App\Organization\Models\OrganizationWeeklyMetric;
use App\Organization\Services\OrganizationMetricsAggregator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationReportPrivacyTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    public function test_summary_and_csv_use_new_aggregates_and_weekly_distinct_metrics(): void
    {
        $organization = $this->makeOrganization();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $day = now()->utc()->subDay();
        $weekStart = $day->copy()->startOfWeek()->toDateString();
        $reportVersion = (string) Str::uuid();
        $distribution = ['happy' => 15, 'calm' => 10];

        OrganizationDailyMetric::query()->create([
            'organization_id' => $organization->id,
            'metric_date' => $day->toDateString(),
            'report_version' => $reportVersion,
            'eligible_members' => 25,
            'active_members' => 20,
            'access_attempts' => 30,
            'challenge_acceptances' => 22,
            'focus_minutes' => 900,
            'reclaimed_minutes' => 120,
            'monotasking_blocks' => 20,
            'context_switches_prevented' => 15,
            'active_streak_users' => 20,
            'mood_response_count' => 25,
            'average_mood_score' => 3.5,
            'onboarding_completed' => 20,
            'challenges_completed' => 5,
            'challenge_participants' => 20,
            'blocking_members' => 20,
            'mood_responders' => 20,
            'mood_distribution' => $distribution,
            'goals_total' => 40,
            'goals_completed' => 15,
            'screen_time_minutes' => 1200,
            'group_sessions' => 8,
            'group_participants' => 20,
            'articles_assigned' => 50,
            'articles_saved' => 30,
        ]);

        foreach ([
            'active_members',
            'focus_minutes',
            'reclaimed_minutes',
            'monotasking_blocks',
            'blocked_opens',
            'context_switches_prevented',
            'challenges_accepted',
            'challenges_completed',
            'challenge_participants',
            'blocking_members',
            'streak_rate',
            'onboarding_completed',
            'mood_responders',
            'goals_total',
            'goals_completed',
            'screen_time_minutes',
            'group_participants',
            'articles_assigned',
            'articles_saved',
        ] as $metricKey) {
            for ($member = 0; $member < 20; $member++) {
                OrganizationReportParticipant::query()->create([
                    'organization_id' => $organization->id,
                    'metric_key' => $metricKey,
                    'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                    'member_fingerprint' => hash('sha256', $metricKey.':'.$member),
                    'metric_date' => $day->toDateString(),
                    'report_version' => $reportVersion,
                ]);
            }
        }

        OrganizationWeeklyMetric::query()->create([
            'organization_id' => $organization->id,
            'week_start' => $weekStart,
            'active_members' => 27,
            'distinct_participants' => 24,
        ]);

        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.challenges_completed', 5)
            ->assertJsonPath('data.summary.challenge_participants', 20)
            ->assertJsonPath('data.summary.blocking_members', 20)
            ->assertJsonPath('data.summary.goals_total', 40)
            ->assertJsonPath('data.summary.goals_completed', 15)
            ->assertJsonPath('data.summary.goal_completion_rate', 37.5)
            ->assertJsonPath('data.summary.screen_time_minutes', 1200)
            ->assertJsonPath('data.summary.group_sessions', 8)
            ->assertJsonPath('data.summary.group_participants', 20)
            ->assertJsonPath('data.summary.articles_assigned', 50)
            ->assertJsonPath('data.summary.articles_saved', 30)
            ->assertJsonPath('data.summary.mood_responses', 25)
            ->assertJsonPath('data.summary.mood_average', 3.5)
            ->assertJsonPath('data.summary.mood_distribution.happy', 15)
            ->assertJsonPath('data.summary.mood_distribution.calm', 10)
            ->assertJsonPath('data.weekly.active_members.0.active_members', 27)
            ->assertJsonPath('data.weekly.active_members.0.distinct_participants', 24);

        $csvResponse = $this->get("/api/v1/organizations/{$organization->id}/reports/export?range=7d")
            ->assertOk();
        $records = array_map('str_getcsv', array_filter(explode("\n", trim($csvResponse->streamedContent()))));
        $header = array_shift($records);
        $daily = collect($records)->first(fn (array $row) => $row[array_search('record_type', $header, true)] === 'daily');
        $column = fn (string $name): int => array_search($name, $header, true);

        $this->assertSame((string) $response->json('data.days.0.goals_total'), $daily[$column('goals_total')]);
        $this->assertSame((string) $response->json('data.days.0.group_sessions'), $daily[$column('group_sessions')]);
        $this->assertSame((string) $response->json('data.days.0.articles_saved'), $daily[$column('articles_saved')]);
        $this->assertSame(
            json_encode($response->json('data.days.0.mood_distribution'), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $daily[$column('mood_distribution')],
        );
    }

    public function test_mood_suppression_uses_distinct_responders_in_summary_and_csv(): void
    {
        $organization = $this->makeOrganization();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $day = now()->utc()->subDay();
        $reportVersion = (string) Str::uuid();

        OrganizationDailyMetric::query()->create([
            'organization_id' => $organization->id,
            'metric_date' => $day->toDateString(),
            'report_version' => $reportVersion,
            'eligible_members' => 20,
            'mood_response_count' => 100,
            'average_mood_score' => 4,
            'mood_responders' => 19,
            'mood_distribution' => ['happy' => 100],
            'goals_total' => 40,
            'goals_completed' => 20,
        ]);

        for ($member = 0; $member < 19; $member++) {
            OrganizationReportParticipant::query()->create([
                'organization_id' => $organization->id,
                'metric_key' => 'mood_responders',
                'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                'member_fingerprint' => hash('sha256', 'mood:'.$member),
                'metric_date' => $day->toDateString(),
                'report_version' => $reportVersion,
            ]);
        }

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.mood_responses', null)
            ->assertJsonPath('data.summary.mood_average', null)
            ->assertJsonPath('data.summary.mood_distribution', null)
            ->assertJsonPath('data.days.0.mood_distribution', null)
            ->assertJsonPath('data.summary.goal_completion_rate', null)
            ->assertJsonPath('data.days.0.goal_completion_rate', null);

        $csvResponse = $this->get("/api/v1/organizations/{$organization->id}/reports/export?range=7d")
            ->assertOk();
        $records = array_map('str_getcsv', array_filter(explode("\n", trim($csvResponse->streamedContent()))));
        $header = array_shift($records);
        $daily = collect($records)->first(fn (array $row) => $row[array_search('record_type', $header, true)] === 'daily');
        $column = fn (string $name): int => array_search($name, $header, true);
        $reasons = json_decode($daily[$column('suppression_reasons')], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('', $daily[$column('mood_responses')]);
        $this->assertSame('', $daily[$column('mood_average')]);
        $this->assertSame('', $daily[$column('mood_distribution')]);
        $this->assertStringContainsString('Fewer than 20 distinct members', $reasons['mood_responses']);
        $this->assertSame('', $daily[$column('goals_total')]);
        $this->assertSame('', $daily[$column('goals_completed')]);
        $this->assertSame('', $daily[$column('goal_completion_rate')]);
        $this->assertArrayHasKey('goal_completion_rate', $reasons);
    }

    public function test_report_metrics_are_visible_for_twenty_distinct_contributors_and_baselines_are_suppressed(): void
    {
        $organization = $this->makeOrganization();
        $activityId = $this->createActivity();
        $day = now()->utc()->subDay()->startOfDay();
        $contributors = $this->seedContributors($organization, $day, 20, $activityId);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $organization->baselines()->create([
            'baseline_start' => now()->subMonths(2)->toDateString(),
            'baseline_end' => now()->subMonth()->toDateString(),
            'active_users' => 35,
            'avg_focus_minutes' => 30,
            'avg_access_attempts' => 2,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 4.2,
            'source' => 'admin_import',
            'locked_at' => now(),
        ]);

        app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);

        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.min_group_size', 20)
            ->assertJsonPath('data.summary.average_active', 20)
            ->assertJsonPath('data.summary.focus_per_member', 30)
            ->assertJsonPath('data.summary.reclaimed_hours', 3.3)
            ->assertJsonPath('data.summary.monotasking_blocks', 20)
            ->assertJsonPath('data.summary.blocked_opens', 20)
            ->assertJsonPath('data.summary.blocked_per_member', 1)
            ->assertJsonPath('data.summary.context_switches_prevented', 20)
            ->assertJsonPath('data.summary.challenges_accepted', 40)
            ->assertJsonPath('data.summary.challenges_completed', 40)
            ->assertJsonPath('data.summary.streak_rate', 100)
            ->assertJsonPath('data.features.mood_trends', false)
            ->assertJsonPath('data.days.0.eligible_members', 21)
            ->assertJsonPath('data.days.0.active_members', 20)
            ->assertJsonPath('data.days.0.focus_minutes', 600)
            ->assertJsonPath('data.days.0.reclaimed_minutes', 200)
            ->assertJsonPath('data.days.0.monotasking_blocks', 20)
            ->assertJsonPath('data.days.0.blocked_opens', 20)
            ->assertJsonPath('data.days.0.context_switches_prevented', 20)
            ->assertJsonPath('data.days.0.challenges_accepted', 40)
            ->assertJsonPath('data.days.0.streak_users', 20)
            ->assertJsonPath('data.days.0.onboarding_completed', 20)
            ->assertJsonPath('data.days.0.mood_responses', null)
            ->assertJsonPath('data.days.0.mood_average', null)
            ->assertJsonPath('data.summary.mood_responses', null)
            ->assertJsonPath('data.summary.mood_average', null)
            ->assertJsonPath('data.baseline.active_users', 35)
            ->assertJsonPath('data.baseline.focus_minutes_per_member', null)
            ->assertJsonPath('data.baseline.blocked_opens_per_member', null)
            ->assertJsonPath('data.baseline.reclaimed_minutes_per_member', null)
            ->assertJsonPath('data.baseline.mood_average', null)
            ->assertJsonPath('data.summary.seat_limit', 50)
            ->assertJsonPath('data.summary.seats_used', 21)
            ->assertJsonPath('data.summary.seats_available', 29);

        $this->assertArrayNotHasKey('focus_per_member', $response->json('data.summary.suppression_reasons'));
        $this->assertSame(
            'Baseline behavioral values are hidden because distinct contributor counts are not available.',
            $response->json('data.baseline.suppression_reasons.focus_minutes_per_member'),
        );
        $this->assertStringNotContainsString($contributors[0]->email, $response->getContent());
    }

    public function test_nineteen_distinct_contributors_are_suppressed_but_seat_and_invitation_counts_remain_visible_in_json_and_csv(): void
    {
        $organization = $this->makeOrganization(seatLimit: 30);
        $activityId = $this->createActivity();
        $day = now()->utc()->subDay()->startOfDay();
        $contributors = $this->seedContributors($organization, $day, 19, $activityId);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $invitation = OrganizationInvitation::factory()->create([
            'organization_id' => $organization->id,
            'expires_at' => now()->addDay(),
        ]);
        OrganizationInvitation::factory()->create([
            'organization_id' => $organization->id,
            'expires_at' => now()->subSecond(),
        ]);
        OrganizationInvitation::factory()->create([
            'organization_id' => $organization->id,
            'status' => InvitationStatus::DECLINED->value,
            'expires_at' => now()->addDay(),
        ]);
        $organization->baselines()->create([
            'baseline_start' => now()->subMonths(2)->toDateString(),
            'baseline_end' => now()->subMonth()->toDateString(),
            'active_users' => 19,
            'avg_focus_minutes' => 30,
            'avg_access_attempts' => 2,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 4.2,
            'source' => 'admin_import',
            'locked_at' => now(),
        ]);
        app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.focus_per_member', null)
            ->assertJsonPath('data.summary.suppression_reasons.focus_per_member', 'Fewer than 20 distinct members contributed to focus_per_member in the selected range.')
            ->assertJsonPath('data.days.0.eligible_members', 20)
            ->assertJsonPath('data.days.0.focus_minutes', null)
            ->assertJsonPath('data.days.0.suppression_reasons.focus_minutes', 'Fewer than 20 distinct members contributed to focus_minutes on '.$day->toDateString().'.')
            ->assertJsonPath('data.days.0.mood_responses', null)
            ->assertJsonPath('data.days.0.mood_average', null)
            ->assertJsonPath('data.summary.seat_limit', 30)
            ->assertJsonPath('data.summary.seats_used', 20)
            ->assertJsonPath('data.summary.seats_available', 10)
            ->assertJsonPath('data.summary.pending_invitations', 1)
            ->assertJsonPath('data.baseline.active_users', null)
            ->assertJsonPath('data.baseline.suppression_reasons.active_users', 'Fewer than 20 distinct members were eligible in the baseline period.');

        $csvResponse = $this->get("/api/v1/organizations/{$organization->id}/reports/export?range=7d")
            ->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $records = array_map('str_getcsv', array_filter(explode("\n", trim($csvContent))));
        $header = array_shift($records);
        $row = $records[0];
        $column = function (string $name) use ($header): int {
            $index = array_search($name, $header, true);
            $this->assertNotFalse($index);

            return $index;
        };

        $this->assertSame('', $row[$column('focus_minutes')]);
        $this->assertSame('20', $row[$column('eligible_members')]);
        $this->assertSame('30', $row[$column('seat_limit')]);
        $this->assertSame('20', $row[$column('seats_used')]);
        $this->assertSame('10', $row[$column('seats_available')]);
        $this->assertSame('1', $row[$column('pending_invitations')]);
        $suppressionReasons = json_decode($row[$column('suppression_reasons')], true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringContainsString(
            'Fewer than 20 distinct members contributed to focus_minutes',
            $suppressionReasons['focus_minutes'],
        );
        $this->assertArrayNotHasKey('eligible_members', $suppressionReasons);
        $this->assertSame('', $row[$column('mood_responses')]);
        $this->assertSame('', $row[$column('mood_average')]);
        $this->assertStringNotContainsString($contributors[0]->email, $csvContent);
        $this->assertStringNotContainsString($invitation->email, $csvContent);
    }

    public function test_twenty_records_from_one_member_do_not_meet_the_threshold(): void
    {
        $organization = $this->makeOrganization();
        $member = $this->makeMember($organization);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $day = now()->utc()->subDay()->startOfDay();

        for ($i = 0; $i < 20; $i++) {
            $at = $day->copy()->addMinutes($i);
            DB::table('focus_session_logs')->insert([
                'user_id' => $member->id,
                'started_at' => $at,
                'duration_minutes' => 10,
                'completed' => true,
                'created_at' => $day,
                'updated_at' => $day,
            ]);
            DB::table('emotion_logs')->insert([
                'user_id' => $member->id,
                'emotion' => 'happy',
                'logged_at' => $at,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);

        $this->assertSame(
            1,
            DB::table('organization_report_participants')
                ->where('organization_id', $organization->id)
                ->where('metric_key', 'focus_minutes')
                ->distinct()
                ->count('member_fingerprint'),
        );
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.focus_per_member', null)
            ->assertJsonPath('data.days.0.focus_minutes', null)
            ->assertJsonPath('data.summary.mood_responses', null)
            ->assertJsonPath('data.summary.mood_average', null)
            ->assertJsonPath('data.days.0.mood_responses', null)
            ->assertJsonPath('data.days.0.mood_average', null);
    }

    public function test_eligible_member_population_below_twenty_is_suppressed_in_json_and_csv(): void
    {
        $organization = $this->makeOrganization(seatLimit: 30);
        for ($i = 0; $i < 18; $i++) {
            $this->makeMember($organization);
        }
        $day = now()->utc()->subDay()->startOfDay();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.days.0.eligible_members', null)
            ->assertJsonPath('data.days.0.suppression_reasons.eligible_members', 'Fewer than 20 distinct members were eligible on '.$day->toDateString().'.')
            ->assertJsonPath('data.summary.seats_used', 19)
            ->assertJsonPath('data.summary.seats_available', 11);

        $csvResponse = $this->get("/api/v1/organizations/{$organization->id}/reports/export?range=7d")
            ->assertOk();
        $records = array_map('str_getcsv', array_filter(explode("\n", trim($csvResponse->streamedContent()))));
        $header = array_shift($records);
        $row = $records[0];
        $column = fn (string $name): int => array_search($name, $header, true);
        $reasons = json_decode($row[$column('suppression_reasons')], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('', $row[$column('eligible_members')]);
        $this->assertStringContainsString('Fewer than 20 distinct members were eligible', $reasons['eligible_members']);
        $this->assertSame('30', $row[$column('seat_limit')]);
        $this->assertSame('19', $row[$column('seats_used')]);
    }

    public function test_range_metrics_count_distinct_contributors_across_days_while_each_small_daily_bucket_stays_hidden(): void
    {
        $organization = $this->makeOrganization();
        $activityId = $this->createActivity();
        $firstDay = now()->utc()->subDays(2)->startOfDay();
        $secondDay = now()->utc()->subDay()->startOfDay();
        $this->seedContributors($organization, $firstDay, 10, $activityId);
        $this->seedContributors($organization, $secondDay, 10, $activityId);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $aggregator = app(OrganizationMetricsAggregator::class);
        $aggregator->aggregateOrganizationForDate($organization, $firstDay);
        $aggregator->aggregateOrganizationForDate($organization, $secondDay);

        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.focus_per_member', 30)
            ->assertJsonPath('data.days.0.focus_minutes', null)
            ->assertJsonPath('data.days.1.focus_minutes', null);

        $this->assertArrayNotHasKey('focus_per_member', $response->json('data.summary.suppression_reasons'));
    }

    public function test_the_same_members_on_multiple_days_are_counted_once_for_the_range(): void
    {
        $organization = $this->makeOrganization();
        $members = [];
        for ($i = 0; $i < 10; $i++) {
            $members[] = $this->makeMember($organization);
        }

        $days = [
            now()->utc()->subDays(2)->startOfDay(),
            now()->utc()->subDay()->startOfDay(),
        ];

        foreach ($days as $day) {
            foreach ($members as $member) {
                $at = $day->copy()->addHours(8);
                DB::table('focus_session_logs')->insert([
                    'user_id' => $member->id,
                    'started_at' => $at,
                    'duration_minutes' => 30,
                    'completed' => true,
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
            }

            app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);
        }

        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.focus_per_member', null)
            ->assertJsonPath('data.days.0.focus_minutes', null)
            ->assertJsonPath('data.days.1.focus_minutes', null);

        $distinctContributors = DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->where('metric_key', 'focus_minutes')
            ->distinct()
            ->count('member_fingerprint');
        $this->assertSame(10, $distinctContributors);
        $this->assertStringContainsString(
            'Fewer than 20 distinct members contributed',
            $response->json('data.summary.suppression_reasons.focus_per_member'),
        );
    }

    public function test_legacy_daily_metrics_without_participant_versions_fail_closed(): void
    {
        $organization = $this->makeOrganization();
        $day = now()->utc()->subDay()->toDateString();
        OrganizationDailyMetric::query()->create([
            'organization_id' => $organization->id,
            'metric_date' => $day,
            'eligible_members' => 20,
            'active_members' => 20,
            'focus_minutes' => 600,
        ]);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.focus_per_member', null)
            ->assertJsonPath('data.summary.suppression_reasons.focus_per_member', 'Fewer than 20 distinct members contributed to focus_per_member in the selected range.')
            ->assertJsonPath('data.days.0.eligible_members', 20)
            ->assertJsonPath('data.days.0.focus_minutes', null)
            ->assertJsonPath('data.days.0.suppression_reasons.focus_minutes', 'Fewer than 20 distinct members contributed to focus_minutes on '.$day.'.');
    }

    public function test_repeated_aggregation_replaces_participants_for_the_same_date(): void
    {
        $organization = $this->makeOrganization();
        $member = $this->makeMember($organization);
        $day = now()->utc()->subDay()->startOfDay();
        $at = $day->copy()->addHours(8);
        DB::table('focus_session_logs')->insert([
            'user_id' => $member->id,
            'started_at' => $at,
            'duration_minutes' => 30,
            'completed' => true,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        $aggregator = app(OrganizationMetricsAggregator::class);
        $aggregator->aggregateOrganizationForDate($organization, $day);
        $aggregator->aggregateOrganizationForDate($organization, $day);

        $metric = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', $day->toDateString())
            ->sole();
        $participants = DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', $day->toDateString())
            ->get();

        $this->assertNotNull($metric->report_version);
        $this->assertCount(3, $participants);
        $this->assertSame(
            1,
            $participants->where('metric_key', 'focus_minutes')->count(),
            'Repeated aggregation must not duplicate a contributor for the same metric and day.',
        );
        $this->assertSame(
            [$metric->report_version],
            $participants->pluck('report_version')->unique()->values()->all(),
        );
    }

    public function test_retention_cleanup_removes_expired_metrics_and_participant_indexes(): void
    {
        $organization = $this->makeOrganization();
        $oldDate = now()->utc()->subMonths(19)->toDateString();
        $retainedDate = now()->utc()->subMonths(17)->toDateString();
        $keyId = OrganizationReportParticipant::currentFingerprintKeyId();

        foreach ([$oldDate, $retainedDate] as $date) {
            $version = (string) \Illuminate\Support\Str::uuid();
            OrganizationDailyMetric::query()->create([
                'organization_id' => $organization->id,
                'metric_date' => $date,
                'report_version' => $version,
                'eligible_members' => 20,
            ]);
            DB::table('organization_report_participants')->insert([
                'organization_id' => $organization->id,
                'metric_key' => 'focus_minutes',
                'fingerprint_key_id' => $keyId,
                'member_fingerprint' => OrganizationReportParticipant::fingerprintFor($organization->id, 123),
                'metric_date' => $date,
                'report_version' => $version,
            ]);
        }

        $deletedMetrics = app(OrganizationMetricsAggregator::class)->purgeExpiredMetrics();

        $this->assertSame(1, $deletedMetrics);
        $this->assertDatabaseMissing('organization_daily_metrics', [
            'organization_id' => $organization->id,
            'metric_date' => $oldDate,
        ]);
        $this->assertDatabaseMissing('organization_report_participants', [
            'organization_id' => $organization->id,
            'metric_date' => $oldDate,
        ]);
        $this->assertDatabaseHas('organization_daily_metrics', [
            'organization_id' => $organization->id,
            'metric_date' => $retainedDate,
        ]);
        $this->assertDatabaseHas('organization_report_participants', [
            'organization_id' => $organization->id,
            'metric_date' => $retainedDate,
        ]);
    }

    public function test_expired_and_non_pending_invitations_are_not_counted(): void
    {
        $organization = $this->makeOrganization();
        OrganizationInvitation::factory()->create([
            'organization_id' => $organization->id,
            'expires_at' => now()->addDay(),
        ]);
        OrganizationInvitation::factory()->create([
            'organization_id' => $organization->id,
            'expires_at' => now()->subSecond(),
        ]);
        OrganizationInvitation::factory()->create([
            'organization_id' => $organization->id,
            'status' => InvitationStatus::ACCEPTED->value,
            'expires_at' => now()->addDay(),
        ]);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary")
            ->assertOk()
            ->assertJsonPath('data.summary.pending_invitations', 1);
    }

    public function test_organization_members_cannot_access_summary_or_export(): void
    {
        $organization = $this->makeOrganization();
        $member = $this->makeOrgUser($organization, OrganizationRole::ORG_MEMBER);
        $this->actingAsDashboard($member);

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary")->assertForbidden();
        $this->get("/api/v1/organizations/{$organization->id}/reports/export")->assertForbidden();
    }

    public function test_baseline_write_and_lock_responses_suppress_population_and_behavior_values(): void
    {
        $organization = $this->makeOrganization();
        $this->actingAsDashboard($this->makeStaff(PivotRole::PIVOT_SUPER_ADMIN));
        $payload = [
            'baseline_start' => now()->subMonths(2)->toDateString(),
            'baseline_end' => now()->subMonth()->toDateString(),
            'active_users' => 12,
            'avg_focus_minutes' => 30,
            'avg_access_attempts' => 2,
            'avg_reclaimed_minutes' => 60,
            'avg_mood_score' => 4.2,
        ];

        $created = $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline", $payload)
            ->assertCreated()
            ->assertJsonPath('data.active_users', null)
            ->assertJsonPath('data.avg_focus_minutes', null)
            ->assertJsonPath('data.avg_access_attempts', null)
            ->assertJsonPath('data.avg_reclaimed_minutes', null)
            ->assertJsonPath('data.avg_mood_score', null)
            ->assertJsonPath('data.suppression_reasons.active_users', 'Fewer than 20 distinct members were eligible in the baseline period.')
            ->assertJsonPath('data.suppression_reasons.avg_focus_minutes', 'Baseline behavioral values are hidden because distinct contributor counts are not available.');

        $baselineId = $created->json('data.id');
        $stored = DB::table('organization_baselines')->where('id', $baselineId)->first();
        $this->assertSame(12, (int) $stored->active_users);
        $this->assertSame(30.0, (float) $stored->avg_focus_minutes);
        $this->assertSame(2.0, (float) $stored->avg_access_attempts);
        $this->assertSame(60.0, (float) $stored->avg_reclaimed_minutes);
        $this->assertSame(4.2, (float) $stored->avg_mood_score);

        $this->postJson("/api/v1/organizations/{$organization->id}/reports/baseline/{$baselineId}/lock")
            ->assertOk()
            ->assertJsonPath('data.active_users', null)
            ->assertJsonPath('data.avg_focus_minutes', null)
            ->assertJsonPath('data.avg_access_attempts', null)
            ->assertJsonPath('data.avg_reclaimed_minutes', null)
            ->assertJsonPath('data.avg_mood_score', null);
    }

    public function test_app_key_rotation_fails_closed_for_existing_participant_fingerprints(): void
    {
        $organization = $this->makeOrganization();
        $activityId = $this->createActivity();
        $day = now()->utc()->subDay()->startOfDay();
        $contributors = $this->seedContributors($organization, $day, 20, $activityId);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        $originalKey = config('app.key');

        try {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
            app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);
            config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);

            $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
                ->assertOk()
                ->assertJsonPath('data.summary.focus_per_member', null)
                ->assertJsonPath('data.days.0.focus_minutes', null);

            $this->assertStringNotContainsString($contributors[0]->email, $response->getContent());
        } finally {
            config(['app.key' => $originalKey]);
        }
    }

    public function test_report_routes_remain_tenant_scoped_for_another_organizations_admin(): void
    {
        $organization = $this->makeOrganization();
        $otherOrganization = $this->makeOrganization();

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary")
            ->assertUnauthorized();
        $this->get("/api/v1/organizations/{$organization->id}/reports/export")
            ->assertUnauthorized();

        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson("/api/v1/organizations/{$otherOrganization->id}/reports/summary")
            ->assertNotFound();
        $this->get("/api/v1/organizations/{$otherOrganization->id}/reports/export")
            ->assertNotFound();
    }

    public function test_csv_includes_seat_and_invitation_snapshot_when_no_daily_metrics_exist(): void
    {
        $organization = $this->makeOrganization(seatLimit: 10);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));
        OrganizationInvitation::factory()->create([
            'organization_id' => $organization->id,
            'expires_at' => now()->addDay(),
        ]);

        $csvResponse = $this->get("/api/v1/organizations/{$organization->id}/reports/export?range=7d")
            ->assertOk();
        $records = array_map('str_getcsv', array_filter(explode("\n", trim($csvResponse->streamedContent()))));
        $header = array_shift($records);
        $row = $records[0];
        $column = fn (string $name): int => array_search($name, $header, true);

        $this->assertSame('summary', $row[$column('record_type')]);
        $this->assertSame('10', $row[$column('seat_limit')]);
        $this->assertSame('1', $row[$column('seats_used')]);
        $this->assertSame('9', $row[$column('seats_available')]);
        $this->assertSame('1', $row[$column('pending_invitations')]);
    }

    private function makeOrganization(int $seatLimit = 50): Organization
    {
        return Organization::factory()->create([
            'package_code' => Package::PREMIUM,
            'seat_limit' => $seatLimit,
            'contract_start_at' => now()->subDays(30),
            'contract_end_at' => now()->addMonths(6),
            'reporting_config' => ['min_group_size' => 5, 'retention_months' => 18],
        ]);
    }

    private function createActivity(): int
    {
        $now = now();
        $hobbyId = DB::table('hobbies')->insertGetId([
            'name' => 'Report '.fake()->uuid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('activities')->insertGetId([
            'hobby_id' => $hobbyId,
            'activity_title' => 'Report challenge',
            'duration_minutes' => '30',
            'tier' => '1',
            'energy_level' => 'Medium',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return list<\App\Models\User>
     */
    private function seedContributors(Organization $organization, \Illuminate\Support\Carbon $day, int $count, int $activityId): array
    {
        $contributors = [];

        for ($i = 0; $i < $count; $i++) {
            $member = $this->makeMember($organization);
            $contributors[] = $member;
            $at = $day->copy()->addHours(8);

            DB::table('focus_session_logs')->insert([
                'user_id' => $member->id,
                'started_at' => $at,
                'ended_at' => $at->copy()->addMinutes(30),
                'duration_minutes' => 30,
                'completed' => true,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            DB::table('app_block_logs')->insert([
                'user_id' => $member->id,
                'app_name' => 'Test App',
                'blocked_at' => $at->copy()->addMinutes(45),
                'attempted' => true,
                'success' => true,
                'time_saved_minutes' => 10,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            DB::table('challenge_logs')->insert([
                'user_id' => $member->id,
                'challenge_id' => $activityId,
                'status' => 'completed',
                'duration_minutes' => 30,
                'completed_at' => $at->copy()->addHour(),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            DB::table('activity_logs')->insert([
                'user_id' => $member->id,
                'activity_id' => $activityId,
                'duration_minutes' => 30,
                'completed' => true,
                'completed_at' => $at->copy()->addHour(),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            DB::table('streak_logs')->insert([
                'user_id' => $member->id,
                'current_streak' => 3,
                'longest_streak' => 3,
                'last_completed_date' => $day->toDateString(),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            DB::table('user_profiles')->insert([
                'user_id' => $member->id,
                'onboarding_completed' => true,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        return $contributors;
    }
}
