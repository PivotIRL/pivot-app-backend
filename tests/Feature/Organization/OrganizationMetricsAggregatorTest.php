<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\OrganizationRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDailyMetric;
use App\Organization\Models\OrganizationWeeklyMetric;
use App\Organization\Services\OrganizationMetricsAggregator;
use App\Services\UserUsageReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationMetricsAggregatorTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_daily_and_weekly_aggregates_are_distinct_scoped_and_idempotent(): void
    {
        $organization = Organization::factory()->create();
        $otherOrganization = Organization::factory()->create();
        $members = [
            $this->makeMember($organization),
            $this->makeMember($organization),
            $this->makeMember($organization),
        ];
        $otherMember = $this->makeMember($otherOrganization);
        $day = now()->utc()->subDays(3)->startOfDay();
        $nextDay = $day->copy()->addDay();
        $activityId = $this->createActivity();
        $articleId = $this->createArticle();

        $this->seedDailyRecords($members, $day, $activityId, $articleId);
        $this->seedNextDayRecords($members, $nextDay);
        $this->seedOtherOrganizationRecords($otherMember, $day);

        $aggregator = app(OrganizationMetricsAggregator::class);
        $first = $aggregator->aggregateOrganizationForDate($organization, $day);
        $firstValues = $this->aggregateValues($first->fresh());

        $this->assertSame(60, $first->focus_minutes);
        $this->assertSame(33, $first->reclaimed_minutes, 'Reclaimed time must use only app-block saved minutes.');
        $this->assertSame(4, $first->challenge_acceptances);
        $this->assertSame(2, $first->challenges_completed);
        $this->assertSame(3, $first->challenge_participants);
        $this->assertSame(2, $first->blocking_members);
        $this->assertSame(3, $first->mood_responders);
        $this->assertSame(['happy' => 2, 'sad' => 1, 'other' => 1], $first->mood_distribution);
        $this->assertSame(4, $first->mood_response_count);
        $this->assertSame(3, $first->goals_total);
        $this->assertSame(1, $first->goals_completed);
        $this->assertSame(60, $first->screen_time_minutes);
        $this->assertSame(1, $first->group_sessions);
        $this->assertSame(2, $first->group_participants);
        $this->assertSame(2, $first->articles_assigned);
        $this->assertSame(2, $first->articles_saved);
        $this->assertSame(3, $first->active_members);

        $aggregator->aggregateOrganizationForDate($organization, $nextDay);
        $repeated = $aggregator->aggregateOrganizationForDate($organization, $day);
        $this->assertSame($firstValues, $this->aggregateValues($repeated->fresh()));

        $dailyParticipantRows = DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', $day->toDateString())
            ->get();
        $this->assertSame(
            $dailyParticipantRows->count(),
            $dailyParticipantRows->unique(fn ($row) => implode('|', [
                $row->metric_key,
                $row->fingerprint_key_id,
                $row->member_fingerprint,
            ]))->count(),
            'Reaggregation must not duplicate participant/category rows.',
        );

        $weekly = OrganizationWeeklyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereDate('week_start', $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->sole();
        $this->assertSame(3, $weekly->active_members, 'Weekly active members are distinct across the whole week.');
        $this->assertSame(3, $weekly->distinct_participants, 'Weekly participants are distinct across the whole week.');
        $summedDailyMembers = (int) OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$day->toDateString(), $nextDay->toDateString()])
            ->sum('active_members');
        $this->assertSame(5, $summedDailyMembers);
        $this->assertNotSame($summedDailyMembers, $weekly->active_members);

        $otherMetric = $aggregator->aggregateOrganizationForDate($otherOrganization, $day);
        $this->assertSame(900, $otherMetric->screen_time_minutes);
        $this->assertSame(60, $organization->dailyMetrics()->whereDate('metric_date', $day)->value('screen_time_minutes'));
        $this->assertSame(3, $organization->dailyMetrics()->whereDate('metric_date', $day)->value('eligible_members'));
    }

    public function test_empty_data_day_writes_zero_counts_empty_distribution_and_zero_weekly_totals(): void
    {
        $organization = Organization::factory()->create();
        $this->makeMember($organization);
        $day = now()->utc()->subDay()->startOfDay();

        $metric = app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);

        foreach ([
            'challenges_completed',
            'challenge_participants',
            'blocking_members',
            'mood_responders',
            'goals_total',
            'goals_completed',
            'screen_time_minutes',
            'group_sessions',
            'group_participants',
            'articles_assigned',
            'articles_saved',
        ] as $column) {
            $this->assertSame(0, $metric->{$column}, $column);
        }
        $this->assertSame([], $metric->mood_distribution);
        $this->assertSame(0, $metric->reclaimed_minutes);
        $this->assertSame(0, $metric->active_members);

        $weekly = OrganizationWeeklyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereDate('week_start', $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->sole();
        $this->assertSame(0, $weekly->active_members);
        $this->assertSame(0, $weekly->distinct_participants);
    }

    public function test_report_uses_completed_challenge_aggregate_instead_of_repeating_acceptance_count(): void
    {
        $organization = Organization::factory()->create();
        $day = now()->utc()->subDay()->startOfDay();
        $activityId = $this->createActivity();
        $members = [];

        for ($i = 0; $i < 20; $i++) {
            $member = $this->makeMember($organization);
            $members[] = $member;
            $at = $day->copy()->addHours(9);
            DB::table('challenge_logs')->insert([
                'user_id' => $member->id,
                'challenge_id' => $activityId,
                'status' => 'completed',
                'duration_minutes' => 20,
                'completed_at' => $at,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        $at = $day->copy()->addHours(10);
        DB::table('activity_logs')->insert([
            'user_id' => $members[0]->id,
            'activity_id' => $activityId,
            'duration_minutes' => 10,
            'completed' => false,
            'completed_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, $day);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.challenges_accepted', 21)
            ->assertJsonPath('data.summary.challenges_completed', 20)
            ->assertJsonPath('data.days.0.challenges_accepted', 21)
            ->assertJsonPath('data.days.0.challenges_completed', 20);
    }

    /**
     * @param  list<\App\Models\User>  $members
     */
    public function test_reclaimed_minutes_count_each_blocking_event_once_regardless_of_app_count(): void
    {
        $organization = Organization::factory()->create();
        $memberA = $this->makeMember($organization);
        $memberB = $this->makeMember($organization);
        $day = now()->utc()->subDays(3)->startOfDay();
        $nextDay = $day->copy()->addDay();

        // Member A, event 1: three app rows repeating the same event-level 25 minutes.
        $this->seedBlockEvent($memberA, $day->copy()->addHours(9), 25, [
            ['Alpha', true, true],
            ['Beta', true, false],
            ['Gamma', false, true],
        ]);
        // Member A, event 2: a single app row worth 10 minutes.
        $this->seedBlockEvent($memberA, $day->copy()->addHours(11), 10, [
            ['Alpha', true, true],
        ]);
        // Member B, event 1: two app rows worth 7 minutes, starting at the very same instant as
        // member A's first event, which proves user_id belongs in the event key.
        $this->seedBlockEvent($memberB, $day->copy()->addHours(9), 7, [
            ['Alpha', true, false],
            ['Delta', true, true],
        ]);
        // Next day, member A only: two app rows worth 6 minutes.
        $this->seedBlockEvent($memberA, $nextDay->copy()->addHours(9), 6, [
            ['Alpha', true, true],
            ['Beta', true, true],
        ]);

        $aggregator = app(OrganizationMetricsAggregator::class);
        $first = $aggregator->aggregateOrganizationForDate($organization, $day);
        $second = $aggregator->aggregateOrganizationForDate($organization, $nextDay);

        // Summing the rows would give 25*3 + 10 + 7*2 = 99 for the first day and 6*2 = 12 for the
        // second. Each event must be counted once instead: 25 + 10 + 7, then 6.
        $this->assertSame(42, $first->reclaimed_minutes, 'Each blocking event contributes its minutes once.');
        $this->assertSame(6, $second->reclaimed_minutes, 'A multi-app event is not multiplied by its app count.');

        // The range-level value the reports read is the sum of the daily rows.
        $rangeMinutes = (int) OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$day->toDateString(), $nextDay->toDateString()])
            ->sum('reclaimed_minutes');
        $this->assertSame(48, $rangeMinutes);

        // Row-count metrics keep their existing semantics (one row per app).
        $this->assertSame(5, $first->access_attempts, 'Access attempts stay a per-app row count.');
        $this->assertSame(4, $first->context_switches_prevented, 'Prevented switches stay a per-app row count.');
        $this->assertSame(2, $first->blocking_members);

        // Focus minutes are never folded into reclaimed time (D7).
        $this->assertSame(0, $first->focus_minutes);

        // Re-running the aggregation changes nothing.
        $repeated = $aggregator->aggregateOrganizationForDate($organization, $day);
        $this->assertSame(42, $repeated->fresh()->reclaimed_minutes);
        $this->assertSame($this->aggregateValues($first->fresh()), $this->aggregateValues($repeated->fresh()));
    }

    public function test_organization_reclaimed_minutes_agree_with_the_personal_usage_report(): void
    {
        $organization = Organization::factory()->create();
        $memberA = $this->makeMember($organization);
        $memberB = $this->makeMember($organization);
        $day = now()->utc()->subDays(3)->startOfDay();
        $nextDay = $day->copy()->addDay();

        $this->seedBlockEvent($memberA, $day->copy()->addHours(9), 25, [
            ['Alpha', true, true],
            ['Beta', true, false],
            ['Gamma', false, true],
        ]);
        $this->seedBlockEvent($memberA, $day->copy()->addHours(11), 10, [['Alpha', true, true]]);
        $this->seedBlockEvent($memberB, $day->copy()->addHours(9), 7, [
            ['Alpha', true, false],
            ['Delta', true, true],
        ]);
        $this->seedBlockEvent($memberA, $nextDay->copy()->addHours(9), 6, [
            ['Alpha', true, true],
            ['Beta', true, true],
        ]);

        $aggregator = app(OrganizationMetricsAggregator::class);
        $aggregator->aggregateOrganizationForDate($organization, $day);
        $aggregator->aggregateOrganizationForDate($organization, $nextDay);

        $personal = app(UserUsageReportService::class);
        $reportA = $personal->report($memberA->id, '7d')['time_reclaimed'];
        $reportB = $personal->report($memberB->id, '7d')['time_reclaimed'];

        // Both surfaces compute the same quantity from the same rows.
        $this->assertSame(41, $reportA['total_minutes'], 'Member A reclaimed 25 + 10 + 6 minutes.');
        $this->assertSame(7, $reportB['total_minutes'], 'Member B reclaimed 7 minutes.');

        $organizationMinutes = (int) OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$day->toDateString(), $nextDay->toDateString()])
            ->sum('reclaimed_minutes');
        $this->assertSame(
            $reportA['total_minutes'] + $reportB['total_minutes'],
            $organizationMinutes,
            'The organization total is the sum of its members personal totals.',
        );

        $dailyA = collect($reportA['daily'])->keyBy('date');
        $this->assertSame(35, $dailyA[$day->toDateString()]['minutes']);
        $this->assertSame(6, $dailyA[$nextDay->toDateString()]['minutes']);
    }

    /**
     * Insert one blocking event as the ingestion service writes it: one row per app, each repeating
     * the event-level saved minutes.
     *
     * @param  list<array{0: string, 1: bool, 2: bool}>  $apps
     */
    private function seedBlockEvent(\App\Models\User $member, Carbon $blockedAt, int $savedMinutes, array $apps): void
    {
        foreach ($apps as [$appName, $attempted, $success]) {
            DB::table('app_block_logs')->insert([
                'user_id' => $member->id,
                'event_type' => 'block',
                'app_name' => $appName,
                'blocked_at' => $blockedAt,
                'released_at' => $blockedAt->copy()->addMinutes($savedMinutes),
                'attempted' => $attempted,
                'success' => $success,
                'time_saved_minutes' => $savedMinutes,
                'created_at' => $blockedAt,
                'updated_at' => $blockedAt,
            ]);
        }
    }

    private function seedDailyRecords(array $members, Carbon $day, int $activityId, int $articleId): void
    {
        [$first, $second, $third] = $members;
        $at = $day->copy()->addHours(9);

        foreach ([[$first, 30, true], [$second, 30, false]] as [$member, $minutes, $completed]) {
            DB::table('focus_session_logs')->insert([
                'user_id' => $member->id,
                'started_at' => $at,
                'ended_at' => $at->copy()->addMinutes($minutes),
                'duration_minutes' => $minutes,
                'completed' => $completed,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        foreach ([[$first, true, true, 10], [$second, false, true, 15], [$third, false, false, 8]] as [$member, $attempted, $success, $saved]) {
            DB::table('app_block_logs')->insert([
                'user_id' => $member->id,
                'app_name' => 'Task 8 test',
                'blocked_at' => $at,
                'attempted' => $attempted,
                'success' => $success,
                'time_saved_minutes' => $saved,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        foreach ([[$first, 'started'], [$second, 'completed'], [$third, 'skipped']] as [$member, $status]) {
            DB::table('challenge_logs')->insert([
                'user_id' => $member->id,
                'challenge_id' => $activityId,
                'status' => $status,
                'duration_minutes' => 20,
                'completed_at' => $status === 'completed' ? $at : null,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        foreach ([[$first, true], [$third, false]] as [$member, $completed]) {
            DB::table('activity_logs')->insert([
                'user_id' => $member->id,
                'activity_id' => $activityId,
                'duration_minutes' => 15,
                'completed' => $completed,
                'completed_at' => $at,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        foreach ([[$first, 'happy'], [$first, 'happy'], [$second, 'sad'], [$third, 'private free-text']] as [$member, $emotion]) {
            DB::table('emotion_logs')->insert([
                'user_id' => $member->id,
                'emotion' => $emotion,
                'logged_at' => $at,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        $goalIds = [];
        foreach ([$first, $second, $first] as $index => $member) {
            $goalIds[] = DB::table('goals')->insertGetId([
                'user_id' => $member->id,
                'type' => 'focus',
                'target_hours_per_week' => 5,
                'current_hours' => 1,
                'start_date' => $day->toDateString(),
                'status' => 'active',
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
        foreach ([[$first, $goalIds[0], true], [$second, $goalIds[1], false], [$first, $goalIds[2], false]] as [$member, $goalId, $completed]) {
            DB::table('goal_logs')->insert([
                'user_id' => $member->id,
                'goal_id' => $goalId,
                'target_minutes' => 60,
                'achieved_minutes' => $completed ? 60 : 20,
                'completed' => $completed,
                'goal_date' => $day->toDateString(),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        foreach ([[$first, 40], [$second, 20]] as [$member, $minutes]) {
            DB::table('app_usage_logs')->insert([
                'user_id' => $member->id,
                'app_name' => 'App',
                'package_name' => 'test.app',
                'started_at' => $at,
                'ended_at' => $at->copy()->addMinutes($minutes),
                'duration_minutes' => $minutes,
                'opened_count' => 1,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        $sessionId = DB::table('group_challenge_sessions')->insertGetId([
            'challenge_id' => $activityId,
            'host_id' => $first->id,
            'status' => 'completed',
            'started_at' => $at,
            'ended_at' => $at->copy()->addHour(),
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        foreach ([[$first, 'accepted'], [$second, 'accepted'], [$third, 'invited']] as [$member, $inviteStatus]) {
            DB::table('group_challenge_participants')->insert([
                'session_id' => $sessionId,
                'user_id' => $member->id,
                'invite_status' => $inviteStatus,
                'responded_at' => $inviteStatus === 'accepted' ? $at : null,
                'progress' => 0,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        foreach ([$first, $second] as $member) {
            DB::table('user_daily_articles')->insert([
                'user_id' => $member->id,
                'article_id' => $articleId,
                'assigned_date' => $day->toDateString(),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            DB::table('user_articles')->insert([
                'user_id' => $member->id,
                'article_id' => $articleId,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }

    /**
     * @param  list<\App\Models\User>  $members
     */
    private function seedNextDayRecords(array $members, Carbon $day): void
    {
        [$first, $second] = $members;
        $at = $day->copy()->addHours(10);

        foreach ([$first, $second] as $member) {
            DB::table('app_block_logs')->insert([
                'user_id' => $member->id,
                'app_name' => 'Second day',
                'blocked_at' => $at,
                'attempted' => true,
                'success' => false,
                'time_saved_minutes' => 5,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }

    private function seedOtherOrganizationRecords(\App\Models\User $member, Carbon $day): void
    {
        $at = $day->copy()->addHours(11);
        DB::table('app_usage_logs')->insert([
            'user_id' => $member->id,
            'app_name' => 'Other organization',
            'package_name' => 'other.app',
            'started_at' => $at,
            'ended_at' => $at->copy()->addMinutes(900),
            'duration_minutes' => 900,
            'opened_count' => 1,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function createActivity(): int
    {
        $now = now();
        $hobbyId = DB::table('hobbies')->insertGetId([
            'name' => 'Task 8 '.fake()->uuid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('activities')->insertGetId([
            'hobby_id' => $hobbyId,
            'activity_title' => 'Task 8 activity',
            'duration_minutes' => '30',
            'tier' => '1',
            'energy_level' => 'Medium',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createArticle(): int
    {
        return DB::table('research_articles')->insertGetId([
            'summary' => 'Task 8 article',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function aggregateValues(OrganizationDailyMetric $metric): array
    {
        return [
            'eligible_members' => $metric->eligible_members,
            'active_members' => $metric->active_members,
            'access_attempts' => $metric->access_attempts,
            'challenge_acceptances' => $metric->challenge_acceptances,
            'focus_minutes' => $metric->focus_minutes,
            'reclaimed_minutes' => $metric->reclaimed_minutes,
            'monotasking_blocks' => $metric->monotasking_blocks,
            'context_switches_prevented' => $metric->context_switches_prevented,
            'active_streak_users' => $metric->active_streak_users,
            'mood_response_count' => $metric->mood_response_count,
            'average_mood_score' => $metric->average_mood_score,
            'onboarding_completed' => $metric->onboarding_completed,
            'challenges_completed' => $metric->challenges_completed,
            'challenge_participants' => $metric->challenge_participants,
            'blocking_members' => $metric->blocking_members,
            'mood_responders' => $metric->mood_responders,
            'mood_distribution' => $metric->mood_distribution,
            'goals_total' => $metric->goals_total,
            'goals_completed' => $metric->goals_completed,
            'screen_time_minutes' => $metric->screen_time_minutes,
            'group_sessions' => $metric->group_sessions,
            'group_participants' => $metric->group_participants,
            'articles_assigned' => $metric->articles_assigned,
            'articles_saved' => $metric->articles_saved,
        ];
    }
}
