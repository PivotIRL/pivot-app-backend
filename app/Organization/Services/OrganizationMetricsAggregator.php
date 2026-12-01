<?php

namespace App\Organization\Services;

use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDailyMetric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Privacy-safe daily telemetry aggregator into organization_daily_metrics (Phase B8).
 * Only stores organization-level group counts and averages — never per-user rows.
 */
class OrganizationMetricsAggregator
{
    private const EMOTION_SCORES = [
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
                    $this->aggregateOrganizationForDate($organization, $day, $dayEnd);
                    $count++;
                }
            });

        return $count;
    }

    public function aggregateOrganizationForDate(Organization $organization, Carbon $dayStart, ?Carbon $dayEnd = null): OrganizationDailyMetric
    {
        $start = $dayStart->copy()->utc()->startOfDay();
        $end = ($dayEnd ?? $start->copy()->endOfDay())->copy()->utc();

        $memberIds = DB::table('organization_memberships')
            ->where('organization_id', $organization->id)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->pluck('user_id')
            ->all();

        $eligibleMembers = count($memberIds);

        if ($eligibleMembers === 0) {
            return OrganizationDailyMetric::query()->updateOrCreate(
                ['organization_id' => $organization->id, 'metric_date' => $start->toDateString()],
                [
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
                ],
            );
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
            $activeUserIds = $activeUserIds->merge($focusRows->pluck('user_id'));
        }

        // App blocking logs
        $accessAttempts = 0;
        $contextSwitchesPrevented = 0;
        $savedBlockMinutes = 0;
        if (Schema::hasTable('app_block_logs')) {
            $blockRows = DB::table('app_block_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('blocked_at', [$start, $end])
                ->get(['user_id', 'attempted', 'success', 'time_saved_minutes']);
            $accessAttempts = (int) $blockRows->where('attempted', true)->count();
            $contextSwitchesPrevented = (int) $blockRows->where('success', true)->count();
            $savedBlockMinutes = (int) $blockRows->sum('time_saved_minutes');
            $activeUserIds = $activeUserIds->merge($blockRows->pluck('user_id'));
        }

        // Challenge & activity logs
        $challengeAcceptances = 0;
        if (Schema::hasTable('challenge_logs')) {
            $challengeRows = DB::table('challenge_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('created_at', [$start, $end])
                ->get(['user_id']);
            $challengeAcceptances += $challengeRows->count();
            $activeUserIds = $activeUserIds->merge($challengeRows->pluck('user_id'));
        }
        if (Schema::hasTable('activity_logs')) {
            $activityRows = DB::table('activity_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('created_at', [$start, $end])
                ->get(['user_id']);
            $challengeAcceptances += $activityRows->count();
            $activeUserIds = $activeUserIds->merge($activityRows->pluck('user_id'));
        }

        // Streaks
        $activeStreakUsers = 0;
        if (Schema::hasTable('streak_logs')) {
            $activeStreakUsers = (int) DB::table('streak_logs')
                ->whereIn('user_id', $memberIds)
                ->where('current_streak', '>', 0)
                ->whereDate('last_completed_date', '>=', $start->copy()->subDay()->toDateString())
                ->distinct('user_id')
                ->count('user_id');
        }

        // Emotion / Mood logs (aggregate only)
        $moodResponseCount = 0;
        $averageMoodScore = null;
        if (Schema::hasTable('emotion_logs')) {
            $emotionRows = DB::table('emotion_logs')
                ->whereIn('user_id', $memberIds)
                ->whereBetween('logged_at', [$start, $end])
                ->get(['user_id', 'emotion']);
            $activeUserIds = $activeUserIds->merge($emotionRows->pluck('user_id'));
            $scores = $emotionRows->map(fn ($row) => $this->scoreEmotion((string) $row->emotion))->all();
            $moodResponseCount = count($scores);
            if ($moodResponseCount > 0) {
                $averageMoodScore = round(array_sum($scores) / $moodResponseCount, 2);
            }
        }

        // Onboarding completion
        $onboardingCompleted = 0;
        if (Schema::hasTable('user_profiles')) {
            $onboardingCompleted = (int) DB::table('user_profiles')
                ->whereIn('user_id', $memberIds)
                ->where('onboarding_completed', true)
                ->count();
        }

        return OrganizationDailyMetric::query()->updateOrCreate(
            ['organization_id' => $organization->id, 'metric_date' => $start->toDateString()],
            [
                'eligible_members' => $eligibleMembers,
                'active_members' => $activeUserIds->unique()->count(),
                'access_attempts' => $accessAttempts,
                'challenge_acceptances' => $challengeAcceptances,
                'focus_minutes' => $focusMinutes,
                'reclaimed_minutes' => $savedBlockMinutes + $focusMinutes,
                'monotasking_blocks' => $monotaskingBlocks,
                'context_switches_prevented' => $contextSwitchesPrevented,
                'active_streak_users' => $activeStreakUsers,
                'mood_response_count' => $moodResponseCount,
                'average_mood_score' => $averageMoodScore,
                'onboarding_completed' => $onboardingCompleted,
            ],
        );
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
            }
        });

        return $deleted;
    }

    private function scoreEmotion(string $emotion): float
    {
        $normalized = strtolower(trim($emotion));

        return self::EMOTION_SCORES[$normalized] ?? 3.0;
    }
}
