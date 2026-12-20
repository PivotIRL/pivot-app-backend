<?php

namespace App\Organization\Services;

use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDailyMetric;
use App\Organization\Models\OrganizationReportParticipant;
use App\Organization\Models\OrganizationWeeklyMetric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Privacy-safe daily telemetry aggregator into organization_daily_metrics (Phase B8).
 * Only stores organization-level group counts and averages — never per-user rows.
 */
class OrganizationMetricsAggregator
{
    public const EMOTION_SCORES = [
        'excited' => 5.0,
        'happy' => 4.8,
        'energised' => 4.8,
        'energized' => 4.8,
        'great' => 4.8,
        'motivated' => 4.6,
        'focused' => 4.5,
        'calm' => 4.2,
        'good' => 4.2,
        'content' => 4.0,
        'neutral' => 3.0,
        'okay' => 3.0,
        'meh' => 2.8,
        'bored' => 2.5,
        'tired' => 2.2,
        'distracted' => 2.2,
        'anxious' => 1.8,
        'stressed' => 1.8,
        'sad' => 1.6,
        'overwhelmed' => 1.4,
        'angry' => 1.5,
    ];

    public function aggregateDate(?Carbon $date = null): int
    {
        $day = ($date ?? now()->subDay())->copy()->utc()->startOfDay();
        $dayEnd = $day->copy()->endOfDay();
        $count = 0;

        Organization::query()
            ->where('status', OrganizationStatus::ACTIVE->value)
            ->chunkById(100, function ($organizations) use ($day, $dayEnd, &$count) {
                foreach ($organizations as $organization) {
                    // Demo report organizations hold seeded aggregates; they are never rebuilt.
                    if ($organization->isDemoSeed()) {
                        continue;
                    }

                    $this->aggregateOrganizationForDate($organization, $day, $dayEnd);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Aggregate one organization and UTC date.
     *
     * Runs in one transaction holding a transaction-scoped advisory lock on the organization and
     * date, so two runs for the same pair cannot interleave their metric and participant writes.
     */
    public function aggregateOrganizationForDate(Organization $organization, Carbon $dayStart, ?Carbon $dayEnd = null): OrganizationDailyMetric
    {
        $start = $dayStart->copy()->utc()->startOfDay();
        $end = ($dayEnd ?? $start->copy()->endOfDay())->copy()->utc();

        return DB::transaction(function () use ($organization, $start, $end) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                'organization-metrics:'.$organization->id.':'.$start->toDateString(),
            ]);

            return $this->writeForDate($organization, $start, $end);
        });
    }

    /**
     * Compute and store one organization's daily metrics, participants and weekly refresh.
     *
     * Opens no transaction and takes no lock: the caller owns both (see
     * aggregateOrganizationForDate()).
     *
     * @internal
     */
    public function writeForDate(Organization $organization, Carbon $dayStart, ?Carbon $dayEnd = null): OrganizationDailyMetric
    {
        $start = $dayStart->copy()->utc()->startOfDay();
        $end = ($dayEnd ?? $start->copy()->endOfDay())->copy()->utc();

        // Demo report organizations (organization:reports:seed-demo) hold hand-built aggregates with no raw
        // logs behind them, so rebuilding would wipe them. Every aggregation path reaches this method (the
        // nightly job today, and the backfill command and raw-log date sealer once they are released), so
        // the guard lives here. It writes nothing and returns the stored row, or an unsaved empty one when
        // the date has none.
        if ($organization->isDemoSeed()) {
            return OrganizationDailyMetric::query()->firstOrNew([
                'organization_id' => $organization->id,
                'metric_date' => $start->toDateString(),
            ]);
        }

        $memberIds = DB::table('organization_memberships')
            ->where('organization_id', $organization->id)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->distinct()
            ->pluck('user_id')
            ->all();

        $eligibleMembers = count($memberIds);
        $reportVersion = (string) Str::uuid();
        $participantIds = [
            'active_members' => collect(),
            'focus_minutes' => collect(),
            'reclaimed_minutes' => collect(),
            'monotasking_blocks' => collect(),
            'blocked_opens' => collect(),
            'context_switches_prevented' => collect(),
            'challenges_accepted' => collect(),
            'challenges_completed' => collect(),
            'challenge_participants' => collect(),
            'blocking_members' => collect(),
            'streak_rate' => collect(),
            'onboarding_completed' => collect(),
            'mood_responders' => collect(),
            'goals_total' => collect(),
            'goals_completed' => collect(),
            'screen_time_minutes' => collect(),
            'group_participants' => collect(),
            'articles_assigned' => collect(),
            'articles_saved' => collect(),
        ];

        if ($eligibleMembers === 0) {
            return (function () use ($organization, $start, $reportVersion, $participantIds) {
                $metric = OrganizationDailyMetric::query()->updateOrCreate(
                    ['organization_id' => $organization->id, 'metric_date' => $start->toDateString()],
                    [
                        'report_version' => $reportVersion,
                        'eligible_members' => 0,
                        'active_members' => 0,
                        'access_attempts' => 0,
                        'challenge_acceptances' => 0,
                        'focus_minutes' => 0,
                        'reclaimed_minutes' => 0,
                        'monotasking_blocks' => 0,
                        'context_switches_prevented' => 0,
                        'active_streak_users' => 0,
                        'mood_response_count' => 0,
                        'average_mood_score' => null,
                        'onboarding_completed' => 0,
                        'challenges_completed' => 0,
                        'challenge_participants' => 0,
                        'blocking_members' => 0,
                        'mood_responders' => 0,
                        'mood_distribution' => [],
                        'goals_total' => 0,
                        'goals_completed' => 0,
                        'screen_time_minutes' => 0,
                        'group_sessions' => 0,
                        'group_participants' => 0,
                        'articles_assigned' => 0,
                        'articles_saved' => 0,
                    ],
                );

                $this->replaceDailyParticipants($organization, $start, $reportVersion, $participantIds);
                $this->refreshWeeklyMetric($organization, $start);

                return $metric;
            })();
        }

        $activeUserIds = collect();

        // Focus sessions
        $focusMinutes = 0;
        $monotaskingBlocks = 0;
        if (Schema::hasTable('focus_session_logs')) {
            $focusRows = DB::table('focus_session_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('started_at', [$start, $end])
                ->get(['user_id', 'duration_minutes', 'completed']);
            $focusMinutes = (int) $focusRows->sum('duration_minutes');
            $monotaskingBlocks = (int) $focusRows->where('completed', true)->count();
            $focusUserIds = $focusRows->pluck('user_id')->unique()->values();
            $focusMinuteUsers = $focusRows
                ->filter(fn ($row) => (int) $row->duration_minutes > 0)
                ->pluck('user_id')
                ->unique()
                ->values();
            $participantIds['focus_minutes'] = $focusMinuteUsers;
            $participantIds['monotasking_blocks'] = $focusRows
                ->where('completed', true)
                ->pluck('user_id')
                ->unique()
                ->values();
            $activeUserIds = $activeUserIds->merge($focusUserIds);
        }

        // App blocking logs
        $accessAttempts = 0;
        $contextSwitchesPrevented = 0;
        $savedBlockMinutes = 0;
        if (Schema::hasTable('app_block_logs')) {
            $blockRows = DB::table('app_block_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('blocked_at', [$start, $end])
                ->get(['user_id', 'event_type', 'blocked_at', 'released_at', 'attempted', 'success', 'time_saved_minutes']);
            $accessAttempts = (int) $blockRows->where('attempted', true)->count();
            $contextSwitchesPrevented = (int) $blockRows->where('success', true)->count();
            $savedBlockMinutes = $this->reclaimedMinutesFromBlockRows($blockRows);
            $blockUserIds = $blockRows->pluck('user_id')->unique()->values();
            $savedBlockUserIds = $blockRows
                ->filter(fn ($row) => (int) $row->time_saved_minutes > 0)
                ->pluck('user_id')
                ->unique()
                ->values();
            $participantIds['reclaimed_minutes'] = $savedBlockUserIds;
            $participantIds['blocking_members'] = $blockRows
                ->filter(fn ($row) => (bool) $row->attempted || (bool) $row->success)
                ->pluck('user_id')
                ->unique()
                ->values();
            $participantIds['blocked_opens'] = $blockRows
                ->where('attempted', true)
                ->pluck('user_id')
                ->unique()
                ->values();
            $participantIds['context_switches_prevented'] = $blockRows
                ->where('success', true)
                ->pluck('user_id')
                ->unique()
                ->values();
            $activeUserIds = $activeUserIds->merge($blockUserIds);
        }

        // Challenge & activity logs
        $challengeAcceptances = 0;
        $challengesCompleted = 0;
        $challengeParticipantIds = collect();
        if (Schema::hasTable('challenge_logs')) {
            $challengeRows = DB::table('challenge_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('created_at', [$start, $end])
                ->get(['user_id', 'status']);
            $acceptedChallengeRows = $challengeRows->whereIn('status', ['started', 'completed', 'failed']);
            $challengeAcceptances += $acceptedChallengeRows->count();
            $challengeUserIds = $acceptedChallengeRows->pluck('user_id')->unique()->values();
            $challengeParticipantIds = $challengeParticipantIds->merge($challengeUserIds)->unique()->values();
            $participantIds['challenges_accepted'] = $participantIds['challenges_accepted']
                ->merge($challengeUserIds)
                ->unique()
                ->values();
            $activeUserIds = $activeUserIds->merge($challengeUserIds);

            $completedChallengeRows = DB::table('challenge_logs')
                ->whereIn('user_id', $memberIds)
                ->where('status', 'completed')
                ->where(function ($query) use ($start, $end) {
                    $query->whereBetween('completed_at', [$start, $end])
                        ->orWhere(function ($query) use ($start, $end) {
                            $query->whereNull('completed_at')
                                ->whereBetween('created_at', [$start, $end]);
                        });
                })
                ->get(['user_id']);
            $challengesCompleted += $completedChallengeRows->count();
            $completedChallengeUserIds = $completedChallengeRows->pluck('user_id')->unique()->values();
            $participantIds['challenges_completed'] = $completedChallengeUserIds;
            $challengeParticipantIds = $challengeParticipantIds
                ->merge($completedChallengeUserIds)
                ->unique()
                ->values();
            $activeUserIds = $activeUserIds->merge($completedChallengeUserIds);
        }
        if (Schema::hasTable('activity_logs')) {
            $activityRows = DB::table('activity_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('created_at', [$start, $end])
                ->get(['user_id']);
            $challengeAcceptances += $activityRows->count();
            $activityUserIds = $activityRows->pluck('user_id')->unique()->values();
            $challengeParticipantIds = $challengeParticipantIds->merge($activityUserIds)->unique()->values();
            $participantIds['challenges_accepted'] = $participantIds['challenges_accepted']
                ->merge($activityUserIds)
                ->unique()
                ->values();
            $activeUserIds = $activeUserIds->merge($activityUserIds);

            $completedActivityRows = DB::table('activity_logs')
                ->whereIn('user_id', $memberIds)
                ->where('completed', true)
                ->whereBetween('completed_at', [$start, $end])
                ->get(['user_id']);
            $challengesCompleted += $completedActivityRows->count();
            $completedActivityUserIds = $completedActivityRows->pluck('user_id')->unique()->values();
            $participantIds['challenges_completed'] = $participantIds['challenges_completed']
                ->merge($completedActivityUserIds)
                ->unique()
                ->values();
            $challengeParticipantIds = $challengeParticipantIds
                ->merge($completedActivityUserIds)
                ->unique()
                ->values();
            $activeUserIds = $activeUserIds->merge($completedActivityUserIds);
        }
        $participantIds['challenge_participants'] = $challengeParticipantIds;

        $goalsTotal = 0;
        $goalsCompleted = 0;
        if (Schema::hasTable('goal_logs')) {
            $goalRows = DB::table('goal_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('goal_date', [$start->toDateString(), $end->toDateString()])
                ->get(['user_id', 'completed']);
            $goalsTotal = $goalRows->count();
            $completedGoalRows = $goalRows->where('completed', true);
            $goalsCompleted = $completedGoalRows->count();
            $goalUserIds = $goalRows->pluck('user_id')->unique()->values();
            $participantIds['goals_total'] = $goalUserIds;
            $participantIds['goals_completed'] = $completedGoalRows->pluck('user_id')->unique()->values();
            $activeUserIds = $activeUserIds->merge($goalUserIds);
        }

        $screenTimeMinutes = 0;
        if (Schema::hasTable('app_usage_logs')) {
            $usageRows = DB::table('app_usage_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('started_at', [$start, $end])
                ->get(['user_id', 'duration_minutes']);
            $screenTimeMinutes = (int) $usageRows->sum('duration_minutes');
            $usageUserIds = $usageRows
                ->filter(fn ($row) => (int) $row->duration_minutes > 0)
                ->pluck('user_id')
                ->unique()
                ->values();
            $participantIds['screen_time_minutes'] = $usageUserIds;
            $activeUserIds = $activeUserIds->merge($usageUserIds);
        }

        $groupSessions = 0;
        $groupParticipantIds = collect();
        if (Schema::hasTable('group_challenge_sessions') && Schema::hasTable('group_challenge_participants')) {
            $sessionIds = DB::table('group_challenge_sessions as sessions')
                ->whereNotNull('sessions.started_at')
                ->whereBetween('sessions.started_at', [$start, $end])
                ->where(function ($query) use ($memberIds) {
                    $query->whereIn('sessions.host_id', $memberIds)
                        ->orWhereExists(function ($query) use ($memberIds) {
                            $query->selectRaw('1')
                                ->from('group_challenge_participants as participants')
                                ->whereColumn('participants.session_id', 'sessions.id')
                                ->where('participants.invite_status', 'accepted')
                                ->whereIn('participants.user_id', $memberIds);
                        });
                })
                ->distinct()
                ->pluck('sessions.id');
            $groupSessions = $sessionIds->count();

            if ($sessionIds->isNotEmpty()) {
                $groupParticipantIds = DB::table('group_challenge_participants')
                    ->whereIn('session_id', $sessionIds)
                    ->whereIn('user_id', $memberIds)
                    ->where('invite_status', 'accepted')
                    ->distinct()
                    ->pluck('user_id');
            }
            $participantIds['group_participants'] = $groupParticipantIds;
            $activeUserIds = $activeUserIds->merge($groupParticipantIds);
            $sessionHosts = DB::table('group_challenge_sessions')
                ->whereIn('id', $sessionIds)
                ->whereIn('host_id', $memberIds)
                ->distinct()
                ->pluck('host_id');
            $activeUserIds = $activeUserIds->merge($sessionHosts);
        }

        $articlesAssigned = 0;
        if (Schema::hasTable('user_daily_articles')) {
            $articleRows = DB::table('user_daily_articles')
                ->whereIn('user_id', $memberIds)
                ->where('assigned_date', $start->toDateString())
                ->get(['user_id']);
            $articlesAssigned = $articleRows->count();
            $articleUserIds = $articleRows->pluck('user_id')->unique()->values();
            $participantIds['articles_assigned'] = $articleUserIds;
            $activeUserIds = $activeUserIds->merge($articleUserIds);
        }

        $articlesSaved = 0;
        if (Schema::hasTable('user_articles')) {
            $savedArticleRows = DB::table('user_articles')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('created_at', [$start, $end])
                ->get(['user_id']);
            $articlesSaved = $savedArticleRows->count();
            $savedArticleUserIds = $savedArticleRows->pluck('user_id')->unique()->values();
            $participantIds['articles_saved'] = $savedArticleUserIds;
            $activeUserIds = $activeUserIds->merge($savedArticleUserIds);
        }

        // Streaks
        $activeStreakUsers = 0;
        $activeStreakUserIds = collect();
        if (Schema::hasTable('streak_logs')) {
            $activeStreakUserIds = DB::table('streak_logs')
                ->whereIn('user_id', $memberIds)
                ->where('current_streak', '>', 0)
                ->whereDate('last_completed_date', '>=', $start->copy()->subDay()->toDateString())
                ->distinct()
                ->pluck('user_id');
            $activeStreakUsers = $activeStreakUserIds->count();
        }
        $participantIds['streak_rate'] = $activeStreakUserIds;

        // Emotion / Mood logs (aggregate only)
        $moodResponseCount = 0;
        $averageMoodScore = null;
        $moodResponders = 0;
        $moodDistribution = [];
        if (Schema::hasTable('emotion_logs')) {
            $emotionRows = DB::table('emotion_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('logged_at', [$start, $end])
                ->get(['user_id', 'emotion']);
            $activeUserIds = $activeUserIds->merge($emotionRows->pluck('user_id'));
            $scores = $emotionRows->map(fn ($row) => $this->scoreEmotion((string) $row->emotion))->all();
            $moodResponseCount = count($scores);
            $moodResponderIds = $emotionRows->pluck('user_id')->unique()->values();
            $moodResponders = $moodResponderIds->count();
            $participantIds['mood_responders'] = $moodResponderIds;
            foreach ($emotionRows as $emotionRow) {
                $emotion = $this->normalizedEmotion((string) $emotionRow->emotion);
                $moodDistribution[$emotion] = ($moodDistribution[$emotion] ?? 0) + 1;
            }
            if ($moodResponseCount > 0) {
                $averageMoodScore = round(array_sum($scores) / $moodResponseCount, 2);
            }
        }

        // Onboarding completion
        $onboardingCompleted = 0;
        $onboardingCompletedUserIds = collect();
        if (Schema::hasTable('user_profiles')) {
            $onboardingCompletedUserIds = DB::table('user_profiles')
                ->whereIn('user_id', $memberIds)
                ->where('onboarding_completed', true)
                ->pluck('user_id')
                ->unique()
                ->values();
            $onboardingCompleted = $onboardingCompletedUserIds->count();
        }
        $participantIds['onboarding_completed'] = $onboardingCompletedUserIds;
        $participantIds['active_members'] = $activeUserIds->unique()->values();

        return (function () use (
            $organization,
            $start,
            $reportVersion,
            $eligibleMembers,
            $activeUserIds,
            $accessAttempts,
            $challengeAcceptances,
            $focusMinutes,
            $savedBlockMinutes,
            $monotaskingBlocks,
            $contextSwitchesPrevented,
            $activeStreakUsers,
            $moodResponseCount,
            $averageMoodScore,
            $challengesCompleted,
            $challengeParticipantIds,
            $goalsTotal,
            $goalsCompleted,
            $screenTimeMinutes,
            $groupSessions,
            $groupParticipantIds,
            $articlesAssigned,
            $articlesSaved,
            $moodResponders,
            $moodDistribution,
            $onboardingCompleted,
            $participantIds,
        ) {
            $metric = OrganizationDailyMetric::query()->updateOrCreate(
                ['organization_id' => $organization->id, 'metric_date' => $start->toDateString()],
                [
                    'report_version' => $reportVersion,
                    'eligible_members' => $eligibleMembers,
                    'active_members' => $activeUserIds->unique()->count(),
                    'access_attempts' => $accessAttempts,
                    'challenge_acceptances' => $challengeAcceptances,
                    'focus_minutes' => $focusMinutes,
                    'reclaimed_minutes' => $savedBlockMinutes,
                    'monotasking_blocks' => $monotaskingBlocks,
                    'context_switches_prevented' => $contextSwitchesPrevented,
                    'active_streak_users' => $activeStreakUsers,
                    'mood_response_count' => $moodResponseCount,
                    'average_mood_score' => $averageMoodScore,
                    'onboarding_completed' => $onboardingCompleted,
                    'challenges_completed' => $challengesCompleted,
                    'challenge_participants' => $challengeParticipantIds->unique()->count(),
                    'blocking_members' => $participantIds['blocking_members']->unique()->count(),
                    'mood_responders' => $moodResponders,
                    'mood_distribution' => $moodDistribution,
                    'goals_total' => $goalsTotal,
                    'goals_completed' => $goalsCompleted,
                    'screen_time_minutes' => $screenTimeMinutes,
                    'group_sessions' => $groupSessions,
                    'group_participants' => $groupParticipantIds->unique()->count(),
                    'articles_assigned' => $articlesAssigned,
                    'articles_saved' => $articlesSaved,
                ],
            );

            $this->replaceDailyParticipants($organization, $start, $reportVersion, $participantIds);
            $this->refreshWeeklyMetric($organization, $start);

            return $metric;
        })();
    }

    public function purgeExpiredMetrics(): int
    {
        $deleted = 0;

        Organization::withTrashed()->chunkById(100, function ($organizations) use (&$deleted) {
            foreach ($organizations as $organization) {
                $months = (int) ($organization->reporting_config['retention_months'] ?? 24);
                $months = max(12, min(24, $months));
                $cutoff = now()->utc()->subMonths($months)->toDateString();

                $deleted += OrganizationDailyMetric::query()
                    ->where('organization_id', $organization->id)
                    ->whereDate('metric_date', '<', $cutoff)
                    ->delete();

                DB::table('organization_report_participants')
                    ->where('organization_id', $organization->id)
                    ->whereDate('metric_date', '<', $cutoff)
                    ->delete();
            }
        });

        return $deleted;
    }

    private function refreshWeeklyMetric(Organization $organization, Carbon $date): void
    {
        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekEnd = Carbon::parse($weekStart)->addDays(6)->toDateString();
        $now = now();

        DB::table('organization_weekly_metrics')->insertOrIgnore([
            'organization_id' => $organization->id,
            'week_start' => $weekStart,
            'active_members' => 0,
            'distinct_participants' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $weeklyMetric = OrganizationWeeklyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereDate('week_start', $weekStart)
            ->lockForUpdate()
            ->firstOrFail();

        $participants = DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->where('fingerprint_key_id', OrganizationReportParticipant::currentFingerprintKeyId())
            ->whereBetween('metric_date', [$weekStart, $weekEnd]);

        $weeklyMetric->forceFill([
            'active_members' => (clone $participants)
                ->where('metric_key', 'active_members')
                ->distinct()
                ->count('member_fingerprint'),
            'distinct_participants' => (clone $participants)
                ->where('metric_key', '!=', 'onboarding_completed')
                ->distinct()
                ->count('member_fingerprint'),
        ])->save();
    }

    /**
     * Total app-block saved minutes, counted once per blocking event.
     *
     * AppBlockLogService::storeBatch() writes one app_block_logs row per app in an event but
     * repeats the event-level time_saved_minutes on every one of those rows, so summing rows
     * multiplies an event's minutes by its app count. The table carries no event identifier,
     * so an event is identified by the same composite key the personal report uses in
     * UserUsageReportService::timeReclaimedReport(), with user_id added because this aggregate
     * spans every member of the organization. Focus minutes are deliberately not included (D7).
     *
     * @param  Collection<int, object>  $blockRows
     */
    private function reclaimedMinutesFromBlockRows(Collection $blockRows): int
    {
        $eventMinutes = [];

        foreach ($blockRows as $row) {
            $key = serialize([$row->user_id, $row->blocked_at, $row->event_type, $row->released_at]);
            $eventMinutes[$key] = max($eventMinutes[$key] ?? 0, (int) $row->time_saved_minutes);
        }

        return (int) array_sum($eventMinutes);
    }

    /**
     * @param  array<string, \Illuminate\Support\Collection<int, int|string>>  $participantIds
     */
    private function replaceDailyParticipants(Organization $organization, Carbon $date, string $reportVersion, array $participantIds): void
    {
        $keyId = OrganizationReportParticipant::currentFingerprintKeyId();
        $rows = [];

        foreach ($participantIds as $metricKey => $userIds) {
            foreach ($userIds->unique() as $userId) {
                $rows[] = [
                    'organization_id' => $organization->id,
                    'metric_key' => $metricKey,
                    'fingerprint_key_id' => $keyId,
                    'member_fingerprint' => OrganizationReportParticipant::fingerprintFor($organization->id, $userId),
                    'metric_date' => $date->toDateString(),
                    'report_version' => $reportVersion,
                ];
            }
        }

        DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', $date->toDateString())
            ->delete();

        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('organization_report_participants')->insert($chunk);
        }
    }

    private function scoreEmotion(string $emotion): float
    {
        $normalized = strtolower(trim($emotion));

        return self::EMOTION_SCORES[$normalized] ?? 3.0;
    }

    private function normalizedEmotion(string $emotion): string
    {
        $normalized = strtolower(trim($emotion));

        return array_key_exists($normalized, self::EMOTION_SCORES) ? $normalized : 'other';
    }
}
