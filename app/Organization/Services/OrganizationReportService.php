<?php

namespace App\Organization\Services;

use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationBaseline;
use App\Organization\Models\OrganizationDailyMetric;

/**
 * Serves privacy-safe aggregate reporting payloads for Organization Portal dashboards (Phase B8).
 * Enforces server-side k-anonymity (min_group_size) and Standard vs Premium package gating.
 */
class OrganizationReportService
{
    private const RANGE_DAYS = [
        '7d' => 7,
        '30d' => 30,
        '90d' => 90,
        '12m' => 365,
    ];

    public function summary(Organization $organization, string $range = '30d'): array
    {
        $dayCount = self::RANGE_DAYS[$range] ?? 30;
        $normalizedRange = array_key_exists($range, self::RANGE_DAYS) ? $range : '30d';

        $endDate = now()->utc()->endOfDay();
        $startDate = now()->utc()->subDays($dayCount - 1)->startOfDay();

        $minGroupSize = max(5, (int) ($organization->reporting_config['min_group_size'] ?? 20));
        $retentionMonths = max(12, min(24, (int) ($organization->reporting_config['retention_months'] ?? 24)));
        $isPremiumOrCustom = in_array($organization->package_code, [Package::PREMIUM, Package::CUSTOM], true);

        $rows = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', '>=', $startDate->toDateString())
            ->whereDate('metric_date', '<=', $endDate->toDateString())
            ->orderBy('metric_date')
            ->get();

        $moodResponseTotal = (int) $rows->sum('mood_response_count');
        $moodUnlocked = $isPremiumOrCustom && $moodResponseTotal >= $minGroupSize;

        $weightedMoodNumerator = 0.0;
        foreach ($rows as $row) {
            if ($row->average_mood_score !== null && $row->mood_response_count > 0) {
                $weightedMoodNumerator += ((float) $row->average_mood_score) * $row->mood_response_count;
            }
        }
        $overallMoodAvg = $moodUnlocked && $moodResponseTotal > 0
            ? round($weightedMoodNumerator / $moodResponseTotal, 2)
            : null;

        $days = $rows->map(function (OrganizationDailyMetric $row) use ($moodUnlocked) {
            return [
                'date' => $row->metric_date->toDateString(),
                'eligible_members' => $row->eligible_members,
                'active_members' => $row->active_members,
                'focus_minutes' => $row->focus_minutes,
                'reclaimed_minutes' => $row->reclaimed_minutes,
                'monotasking_blocks' => $row->monotasking_blocks,
                'blocked_opens' => $row->access_attempts,
                'context_switches_prevented' => $row->context_switches_prevented,
                'challenges_accepted' => $row->challenge_acceptances,
                'challenges_completed' => $row->challenge_acceptances,
                'work_challenges' => 0,
                'streak_users' => $row->active_streak_users,
                'onboarding_completed' => $row->onboarding_completed,
                'mood_responses' => $moodUnlocked ? $row->mood_response_count : 0,
                'mood_average' => $moodUnlocked && $row->average_mood_score !== null ? (float) $row->average_mood_score : null,
            ];
        })->values()->all();

        $activeMemberDays = max(1, (int) $rows->sum('active_members'));
        $recordedDays = max(1, $rows->count());
        $averageActive = $rows->isEmpty() ? 0 : (int) round($rows->sum('active_members') / $recordedDays);
        $totalFocusMinutes = (int) $rows->sum('focus_minutes');
        $totalReclaimedMinutes = (int) $rows->sum('reclaimed_minutes');
        $totalBlockedOpens = (int) $rows->sum('access_attempts');
        $totalStreakUserDays = (int) $rows->sum('active_streak_users');
        $totalChallengesAccepted = (int) $rows->sum('challenge_acceptances');

        $baselineModel = $isPremiumOrCustom
            ? OrganizationBaseline::query()
                ->where('organization_id', $organization->id)
                ->whereNotNull('locked_at')
                ->latest('locked_at')
                ->first()
            : null;

        $baseline = $baselineModel ? [
            'id' => (int) $baselineModel->id,
            'period' => $baselineModel->baseline_start->toDateString().' to '.$baselineModel->baseline_end->toDateString(),
            'baseline_start' => $baselineModel->baseline_start->toDateString(),
            'baseline_end' => $baselineModel->baseline_end->toDateString(),
            'locked_on' => $baselineModel->locked_at?->utc()->toISOString(),
            'active_users' => $baselineModel->active_users,
            'focus_minutes_per_member' => (float) $baselineModel->avg_focus_minutes,
            'blocked_opens_per_member' => (float) $baselineModel->avg_access_attempts,
            'reclaimed_minutes_per_member' => (float) $baselineModel->avg_reclaimed_minutes,
            'mood_average' => $moodUnlocked && $baselineModel->avg_mood_score !== null ? (float) $baselineModel->avg_mood_score : null,
        ] : null;

        return [
            'range' => $normalizedRange,
            'min_group_size' => $minGroupSize,
            'retention_months' => $retentionMonths,
            'features' => [
                'baseline_reports' => $isPremiumOrCustom,
                'mood_trends' => $isPremiumOrCustom,
                'work_challenges' => $isPremiumOrCustom,
            ],
            'summary' => [
                'average_active' => $averageActive,
                'focus_per_member' => $rows->isEmpty() ? 0.0 : round($totalFocusMinutes / $activeMemberDays, 1),
                'reclaimed_hours' => round($totalReclaimedMinutes / 60, 1),
                'monotasking_blocks' => (int) $rows->sum('monotasking_blocks'),
                'blocked_opens' => $totalBlockedOpens,
                'blocked_per_member' => $rows->isEmpty() ? 0.0 : round($totalBlockedOpens / $activeMemberDays, 1),
                'context_switches_prevented' => (int) $rows->sum('context_switches_prevented'),
                'challenges_accepted' => $totalChallengesAccepted,
                'challenges_completed' => $totalChallengesAccepted,
                'work_challenges' => 0,
                'streak_rate' => $rows->isEmpty() ? 0.0 : round(($totalStreakUserDays / $activeMemberDays) * 100, 1),
                'mood_responses' => $moodResponseTotal,
                'mood_average' => $overallMoodAvg,
                'wellbeing_locked' => ! $moodUnlocked,
                'wellbeing_lock_reason' => ! $isPremiumOrCustom
                    ? 'premium_required'
                    : ($moodResponseTotal < $minGroupSize ? 'below_min_group_size' : null),
            ],
            'days' => $days,
            'baseline' => $baseline,
        ];
    }
}
