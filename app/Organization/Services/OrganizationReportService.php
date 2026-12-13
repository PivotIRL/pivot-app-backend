<?php

namespace App\Organization\Services;

use App\Organization\Data\OrganizationReportResponse;
use App\Organization\Enums\InvitationStatus;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationBaseline;
use App\Organization\Models\OrganizationDailyMetric;
use App\Organization\Models\OrganizationReportParticipant;
use App\Organization\Models\OrganizationWeeklyMetric;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Serves privacy-safe aggregate reporting payloads for Organization Portal dashboards.
 */
class OrganizationReportService
{
    private const MOOD_SUPPRESSION_REASON = 'Mood data is hidden until distinct mood-responder counts are available.';

    private const BASELINE_SUPPRESSION_REASON = 'Baseline behavioral values are hidden because distinct contributor counts are not available.';

    private const SUMMARY_PARTICIPANT_METRICS = [
        'average_active' => 'active_members',
        'focus_per_member' => 'focus_minutes',
        'reclaimed_hours' => 'reclaimed_minutes',
        'monotasking_blocks' => 'monotasking_blocks',
        'blocked_opens' => 'blocked_opens',
        'blocked_per_member' => 'blocked_opens',
        'context_switches_prevented' => 'context_switches_prevented',
        'challenges_accepted' => 'challenges_accepted',
        'challenges_completed' => 'challenges_completed',
        'challenge_participants' => 'challenge_participants',
        'blocking_members' => 'blocking_members',
        'goals_total' => 'goals_total',
        'goals_completed' => 'goals_completed',
        'screen_time_minutes' => 'screen_time_minutes',
        'group_sessions' => 'group_participants',
        'group_participants' => 'group_participants',
        'articles_assigned' => 'articles_assigned',
        'articles_saved' => 'articles_saved',
        'mood_responses' => 'mood_responders',
        'mood_average' => 'mood_responders',
        'mood_distribution' => 'mood_responders',
        'streak_rate' => 'streak_rate',
    ];

    private const DAILY_PARTICIPANT_METRICS = [
        'active_members' => 'active_members',
        'focus_minutes' => 'focus_minutes',
        'reclaimed_minutes' => 'reclaimed_minutes',
        'monotasking_blocks' => 'monotasking_blocks',
        'blocked_opens' => 'blocked_opens',
        'context_switches_prevented' => 'context_switches_prevented',
        'challenges_accepted' => 'challenges_accepted',
        'challenges_completed' => 'challenges_completed',
        'challenge_participants' => 'challenge_participants',
        'blocking_members' => 'blocking_members',
        'goals_total' => 'goals_total',
        'goals_completed' => 'goals_completed',
        'screen_time_minutes' => 'screen_time_minutes',
        'group_sessions' => 'group_participants',
        'group_participants' => 'group_participants',
        'articles_assigned' => 'articles_assigned',
        'articles_saved' => 'articles_saved',
        'streak_users' => 'streak_rate',
        'onboarding_completed' => 'onboarding_completed',
        'mood_responses' => 'mood_responders',
        'mood_average' => 'mood_responders',
        'mood_distribution' => 'mood_responders',
    ];

    public function __construct(
        private readonly OrganizationReportRules $rules,
    ) {}

    public function summary(Organization $organization, string $range = '30d'): array
    {
        $normalizedRange = $this->rules->validateRange($range);
        $window = $this->rules->dateWindow($normalizedRange);
        $startDate = $window['start'];
        $endDate = $window['end'];

        $retentionMonths = max(12, min(24, (int) ($organization->reporting_config['retention_months'] ?? 24)));
        $summaryFeatures = $this->rules->summaryFeatures($organization);
        $baselineReportsAvailable = $summaryFeatures['baseline_reports'];

        $rows = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereDate('metric_date', '>=', $startDate->toDateString())
            ->whereDate('metric_date', '<=', $endDate->toDateString())
            ->orderBy('metric_date')
            ->get();

        $rangeParticipantCounts = $this->rangeParticipantCounts($organization, $startDate, $endDate, $rows);
        $dailyParticipantCounts = $this->dailyParticipantCounts($organization, $startDate, $endDate, $rows);

        $days = $rows->map(function (OrganizationDailyMetric $row) use ($dailyParticipantCounts, $organization) {
            $date = $row->metric_date->toDateString();
            $participantCounts = $dailyParticipantCounts[$date] ?? [];
            $suppressionReasons = [];
            $day = [
                'date' => $date,
                'eligible_members' => $row->eligible_members,
                'active_members' => $row->active_members,
                'focus_minutes' => $row->focus_minutes,
                'reclaimed_minutes' => $row->reclaimed_minutes,
                'monotasking_blocks' => $row->monotasking_blocks,
                'blocked_opens' => $row->access_attempts,
                'context_switches_prevented' => $row->context_switches_prevented,
                'challenges_accepted' => $row->challenge_acceptances,
                'challenges_completed' => $row->challenges_completed,
                'challenge_participants' => $row->challenge_participants,
                'blocking_members' => $row->blocking_members,
                'goals_total' => $row->goals_total,
                'goals_completed' => $row->goals_completed,
                'goal_completion_rate' => null,
                'screen_time_minutes' => $row->screen_time_minutes,
                'group_sessions' => $row->group_sessions,
                'group_participants' => $row->group_participants,
                'articles_assigned' => $row->articles_assigned,
                'articles_saved' => $row->articles_saved,
                'work_challenges' => null,
                'streak_users' => $row->active_streak_users,
                'onboarding_completed' => $row->onboarding_completed,
                'mood_responses' => $row->mood_response_count,
                'mood_average' => $row->average_mood_score === null ? null : (float) $row->average_mood_score,
                'mood_distribution' => $row->mood_distribution,
            ];

            $eligible = $this->rules->populationValue(
                $day['eligible_members'],
                (int) $row->eligible_members,
                "on {$date}",
            );
            $day['eligible_members'] = $eligible['value'];
            if ($eligible['suppression_reason'] !== null) {
                $suppressionReasons['eligible_members'] = $eligible['suppression_reason'];
            }

            foreach (self::DAILY_PARTICIPANT_METRICS as $field => $metricKey) {
                $behavioral = $this->rules->behavioralValue(
                    $day[$field],
                    (int) ($participantCounts[$metricKey] ?? 0),
                    $field,
                    "on {$date}",
                );
                $day[$field] = $behavioral['value'];
                if ($behavioral['suppression_reason'] !== null) {
                    $suppressionReasons[$field] = $behavioral['suppression_reason'];
                }
            }

            if ($row->challenges_completed === null) {
                $day['challenges_completed'] = null;
                $suppressionReasons['challenges_completed'] = "Completed challenge data is unavailable on {$date}.";
            }

            $suppressionReasons['work_challenges'] = 'Work challenge categories are not defined in the available activity data.';

            foreach ([
                'challenge_participants',
                'blocking_members',
                'goals_total',
                'goals_completed',
                'screen_time_minutes',
                'group_sessions',
                'group_participants',
                'articles_assigned',
                'articles_saved',
            ] as $field) {
                if ($row->{$field} === null) {
                    $day[$field] = null;
                    $suppressionReasons[$field] = ucfirst(str_replace('_', ' ', $field))." data is unavailable on {$date}.";
                }
            }

            if (! $this->rules->featureAvailable($organization, 'wellbeing_reports')) {
                foreach (['mood_responses', 'mood_average', 'mood_distribution'] as $field) {
                    $day[$field] = null;
                    $suppressionReasons[$field] = 'Wellbeing report metrics require a Premium or Custom package.';
                }
            } elseif ($row->mood_responders === null
                || ($row->mood_response_count > 0 && $row->average_mood_score === null)
                || $row->mood_distribution === null) {
                foreach (['mood_responses', 'mood_average', 'mood_distribution'] as $field) {
                    $day[$field] = null;
                    $suppressionReasons[$field] = "Distinct mood responder data is unavailable on {$date}.";
                }
            }

            if ($day['goals_total'] !== null && $day['goals_completed'] !== null) {
                if ($day['goals_total'] > 0) {
                    $day['goal_completion_rate'] = round(($day['goals_completed'] / $day['goals_total']) * 100, 1);
                } else {
                    $suppressionReasons['goal_completion_rate'] = 'No goals were recorded on '.$date.'.';
                }
            } else {
                $suppressionReasons['goal_completion_rate'] = "Goal achievement data is unavailable on {$date}.";
            }

            $day['suppression_reasons'] = $suppressionReasons;

            return $day;
        })->values()->all();

        $activeMemberDays = (int) $rows->sum('active_members');
        $recordedDays = max(1, $rows->count());
        $averageActive = $rows->isEmpty() ? 0 : (int) round($rows->sum('active_members') / $recordedDays);
        $totalFocusMinutes = (int) $rows->sum('focus_minutes');
        $totalReclaimedMinutes = (int) $rows->sum('reclaimed_minutes');
        $totalBlockedOpens = (int) $rows->sum('access_attempts');
        $totalStreakUserDays = (int) $rows->sum('active_streak_users');
        $totalChallengesAccepted = (int) $rows->sum('challenge_acceptances');
        $totalMoodResponses = (int) $rows->sum('mood_response_count');
        $totalMoodScore = 0.0;
        $moodDistribution = [];
        $moodDataAvailable = ! $rows->isEmpty();
        foreach ($rows as $row) {
            if ($row->mood_responders === null
                || ($row->mood_response_count > 0 && $row->average_mood_score === null)
                || $row->mood_distribution === null) {
                $moodDataAvailable = false;
            }
            $totalMoodScore += ((float) ($row->average_mood_score ?? 0)) * (int) $row->mood_response_count;
            foreach ((array) ($row->mood_distribution ?? []) as $emotion => $count) {
                $moodDistribution[(string) $emotion] = ($moodDistribution[(string) $emotion] ?? 0) + (int) $count;
            }
        }
        $averageMoodScore = $totalMoodResponses > 0
            ? round($totalMoodScore / $totalMoodResponses, 2)
            : null;
        $wellbeingPackageAvailable = $this->rules->featureAvailable($organization, 'wellbeing_reports');
        $wellbeingDataAvailable = ! $rows->isEmpty()
            && $rows->every(fn (OrganizationDailyMetric $row) => $row->mood_responders !== null)
            && $this->rules->meetsMinimumGroupSize((int) ($rangeParticipantCounts['mood_responders'] ?? 0));

        $baselineModel = $baselineReportsAvailable
            ? OrganizationBaseline::query()
                ->where('organization_id', $organization->id)
                ->whereNotNull('locked_at')
                ->latest('locked_at')
                ->first()
            : null;

        $baselineData = $baselineModel ? $this->baselineResponseData($baselineModel) : null;
        $baseline = $baselineModel && $baselineData ? [
            'id' => (int) $baselineModel->id,
            'period' => $baselineModel->baseline_start->toDateString().' to '.$baselineModel->baseline_end->toDateString(),
            'baseline_start' => $baselineModel->baseline_start->toDateString(),
            'baseline_end' => $baselineModel->baseline_end->toDateString(),
            'locked_on' => $baselineModel->locked_at?->utc()->toISOString(),
            'active_users' => $baselineData['active_users'],
            'focus_minutes_per_member' => null,
            'blocked_opens_per_member' => null,
            'reclaimed_minutes_per_member' => null,
            'mood_average' => null,
            'suppression_reasons' => [
                ...(isset($baselineData['suppression_reasons']['active_users'])
                    ? ['active_users' => $baselineData['suppression_reasons']['active_users']]
                    : []),
                'focus_minutes_per_member' => $baselineData['suppression_reasons']['avg_focus_minutes'],
                'blocked_opens_per_member' => $baselineData['suppression_reasons']['avg_access_attempts'],
                'reclaimed_minutes_per_member' => $baselineData['suppression_reasons']['avg_reclaimed_minutes'],
                'mood_average' => self::MOOD_SUPPRESSION_REASON,
            ],
        ] : null;

        $summary = [
            'average_active' => $rows->isEmpty() ? null : $averageActive,
            'focus_per_member' => $rows->isEmpty() || $activeMemberDays === 0 ? null : round($totalFocusMinutes / $activeMemberDays, 1),
            'reclaimed_hours' => $rows->isEmpty() ? null : round($totalReclaimedMinutes / 60, 1),
            'monotasking_blocks' => $rows->isEmpty() ? null : (int) $rows->sum('monotasking_blocks'),
            'blocked_opens' => $rows->isEmpty() ? null : $totalBlockedOpens,
            'blocked_per_member' => $rows->isEmpty() || $activeMemberDays === 0 ? null : round($totalBlockedOpens / $activeMemberDays, 1),
            'context_switches_prevented' => $rows->isEmpty() ? null : (int) $rows->sum('context_switches_prevented'),
            'challenges_accepted' => $rows->isEmpty() ? null : $totalChallengesAccepted,
            'challenges_completed' => $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->challenges_completed === null)
                ? null
                : (int) $rows->sum('challenges_completed'),
            'challenge_participants' => (int) ($rangeParticipantCounts['challenge_participants'] ?? 0),
            'blocking_members' => (int) ($rangeParticipantCounts['blocking_members'] ?? 0),
            'goals_total' => $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->goals_total === null)
                ? null
                : (int) $rows->sum('goals_total'),
            'goals_completed' => $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->goals_completed === null)
                ? null
                : (int) $rows->sum('goals_completed'),
            'screen_time_minutes' => $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->screen_time_minutes === null)
                ? null
                : (int) $rows->sum('screen_time_minutes'),
            'group_sessions' => $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->group_sessions === null)
                ? null
                : (int) $rows->sum('group_sessions'),
            'group_participants' => (int) ($rangeParticipantCounts['group_participants'] ?? 0),
            'articles_assigned' => $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->articles_assigned === null)
                ? null
                : (int) $rows->sum('articles_assigned'),
            'articles_saved' => $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->articles_saved === null)
                ? null
                : (int) $rows->sum('articles_saved'),
            'goal_completion_rate' => null,
            'work_challenges' => null,
            'streak_rate' => $rows->isEmpty() || $activeMemberDays === 0 ? null : round(($totalStreakUserDays / $activeMemberDays) * 100, 1),
            'mood_responses' => $moodDataAvailable ? $totalMoodResponses : null,
            'mood_average' => $moodDataAvailable ? $averageMoodScore : null,
            'mood_distribution' => $moodDataAvailable ? $moodDistribution : null,
            'wellbeing_locked' => ! $wellbeingPackageAvailable || ! $wellbeingDataAvailable,
            'wellbeing_lock_reason' => ! $wellbeingPackageAvailable
                ? 'premium_required'
                : (! $wellbeingDataAvailable ? 'distinct_responder_counts_unavailable' : null),
        ];
        if ($summary['goals_total'] !== null && $summary['goals_total'] > 0) {
            $summary['goal_completion_rate'] = round(((int) $summary['goals_completed'] / (int) $summary['goals_total']) * 100, 1);
        }
        $summarySuppressionReasons = [];

        foreach (self::SUMMARY_PARTICIPANT_METRICS as $field => $metricKey) {
            $behavioral = $this->rules->behavioralValue(
                $summary[$field],
                (int) ($rangeParticipantCounts[$metricKey] ?? 0),
                $field,
                'in the selected range',
            );
            $summary[$field] = $behavioral['value'];
            if ($behavioral['suppression_reason'] !== null) {
                $summarySuppressionReasons[$field] = $behavioral['suppression_reason'];
            }
        }

        if ($summary['goals_total'] !== null && $summary['goals_completed'] !== null && $summary['goals_total'] > 0) {
            $summary['goal_completion_rate'] = round(($summary['goals_completed'] / $summary['goals_total']) * 100, 1);
        } elseif ($summary['goals_total'] === 0) {
            $summary['goal_completion_rate'] = null;
            $summarySuppressionReasons['goal_completion_rate'] = 'No goals were recorded in the selected range.';
        } else {
            $summary['goal_completion_rate'] = null;
            $summarySuppressionReasons['goal_completion_rate'] = 'Goal completion rate is suppressed or unavailable for the selected range.';
        }

        foreach ([
            'challenges_completed',
            'challenge_participants',
            'blocking_members',
            'goals_total',
            'goals_completed',
            'screen_time_minutes',
            'group_sessions',
            'group_participants',
            'articles_assigned',
            'articles_saved',
        ] as $field) {
            if ($rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->{$field} === null)) {
                $summary[$field] = null;
                $summarySuppressionReasons[$field] = $rows->isEmpty()
                    ? ucfirst(str_replace('_', ' ', $field)).' data is unavailable for the selected range.'
                    : ucfirst(str_replace('_', ' ', $field)).' data is unavailable for part of the selected range.';
            }
        }

        $summarySuppressionReasons['work_challenges'] = 'Work challenge categories are not defined in the available activity data.';

        if (! $this->rules->featureAvailable($organization, 'wellbeing_reports')) {
            foreach (['mood_responses', 'mood_average', 'mood_distribution'] as $field) {
                $summary[$field] = null;
                $summarySuppressionReasons[$field] = 'Wellbeing report metrics require a Premium or Custom package.';
            }
        } elseif (! $moodDataAvailable) {
            foreach (['mood_responses', 'mood_average', 'mood_distribution'] as $field) {
                $summary[$field] = null;
                $summarySuppressionReasons[$field] = 'Distinct mood responder data is unavailable for the selected range.';
            }
        }

        if ($this->rules->meetsMinimumGroupSize((int) ($rangeParticipantCounts['challenges_completed'] ?? 0))
            && $rows->contains(fn (OrganizationDailyMetric $row) => $row->challenges_completed === null)) {
            $summary['challenges_completed'] = null;
            $summarySuppressionReasons['challenges_completed'] = 'Completed challenge data is unavailable for part of the selected range.';
        }

        $summary['seat_limit'] = (int) $organization->seat_limit;
        $summary['seats_used'] = (int) $organization->memberships()
            ->where('status', MembershipStatus::ACTIVE->value)
            ->distinct()
            ->count('user_id');
        $summary['seats_available'] = max(0, $summary['seat_limit'] - $summary['seats_used']);
        $summary['pending_invitations'] = (int) $organization->invitations()
            ->where('status', InvitationStatus::PENDING->value)
            ->where('expires_at', '>', now())
            ->count();
        $summary['suppression_reasons'] = $summarySuppressionReasons;

        $weeklyStart = $startDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weeklyEnd = $endDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weeklyMetrics = OrganizationWeeklyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('week_start', [$weeklyStart, $weeklyEnd])
            ->orderBy('week_start')
            ->get()
            ->map(function (OrganizationWeeklyMetric $metric) {
                $weekStart = $metric->week_start->toDateString();
                $active = $this->rules->behavioralValue(
                    (int) $metric->active_members,
                    (int) $metric->active_members,
                    'weekly_active_members',
                    "for the week starting {$weekStart}",
                );
                $participants = $this->rules->behavioralValue(
                    (int) $metric->distinct_participants,
                    (int) $metric->distinct_participants,
                    'weekly_distinct_participants',
                    "for the week starting {$weekStart}",
                );

                return [
                    'week_start' => $weekStart,
                    'active_members' => $active['value'],
                    'distinct_participants' => $participants['value'],
                    'suppression_reasons' => array_filter([
                        'active_members' => $active['suppression_reason'],
                        'distinct_participants' => $participants['suppression_reason'],
                    ]),
                ];
            })
            ->values()
            ->all();

        return [
            'range' => $normalizedRange,
            'period' => [
                'start' => $startDate->toDateString(),
                'end' => $endDate->toDateString(),
            ],
            'min_group_size' => $this->rules->minimumGroupSize(),
            'retention_months' => $retentionMonths,
            'features' => $summaryFeatures,
            'summary' => $summary,
            'days' => $days,
            'weekly' => [
                'active_members' => $weeklyMetrics,
            ],
            'baseline' => $baseline,
        ];
    }

    /**
     * Return privacy-safe engagement aggregates for an organization.
     *
     * @return array<string, mixed>
     */
    public function engagement(Organization $organization, string $range = '30d'): array
    {
        $range = $this->rules->validateRange($range);
        $window = $this->rules->dateWindow($range);
        $startDate = $window['start'];
        $endDate = $window['end'];

        $rows = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->orderBy('metric_date')
            ->get();
        $dailyParticipantCounts = $this->dailyParticipantCounts($organization, $startDate, $endDate, $rows);
        $rangeParticipantCounts = $this->rangeParticipantCounts($organization, $startDate, $endDate, $rows);
        $suppressionReasons = [];

        $dailyActiveMembers = $rows->map(function (OrganizationDailyMetric $row) use ($dailyParticipantCounts, &$suppressionReasons) {
            $date = $row->metric_date->toDateString();
            $result = $this->rules->behavioralValue(
                (int) $row->active_members,
                (int) ($dailyParticipantCounts[$date]['active_members'] ?? 0),
                'daily_active_members',
                "on {$date}",
            );

            if ($result['suppression_reason'] !== null) {
                $suppressionReasons["daily_active_members.{$date}"] = $result['suppression_reason'];
            }

            return [
                'date' => $date,
                'active_members' => $result['value'],
                'suppression_reason' => $result['suppression_reason'],
            ];
        })->values()->all();

        $firstWeek = $startDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $lastWeek = $endDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weeklyActiveMembers = OrganizationWeeklyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('week_start', [$firstWeek, $lastWeek])
            ->orderBy('week_start')
            ->get()
            ->map(function (OrganizationWeeklyMetric $row) use (&$suppressionReasons) {
                $weekStart = $row->week_start->toDateString();
                $result = $this->rules->behavioralValue(
                    (int) $row->active_members,
                    (int) $row->active_members,
                    'weekly_active_members',
                    "for the week starting {$weekStart}",
                );

                if ($result['suppression_reason'] !== null) {
                    $suppressionReasons["weekly_active_members.{$weekStart}"] = $result['suppression_reason'];
                }

                return [
                    'week_start' => $weekStart,
                    'active_members' => $result['value'],
                    'suppression_reason' => $result['suppression_reason'],
                ];
            })->values()->all();

        $seatLimit = (int) $organization->seat_limit;
        $seatsUsed = (int) $organization->memberships()
            ->where('status', MembershipStatus::ACTIVE->value)
            ->distinct()
            ->count('user_id');
        $pendingInvitationEmails = $organization->invitations()
            ->where('status', InvitationStatus::PENDING->value)
            ->where('expires_at', '>', now())
            ->pluck('email')
            ->map(fn (string $email) => mb_strtolower(trim($email)))
            ->unique()
            ->count();

        $invitedRecipients = $organization->invitations()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->pluck('email')
            ->map(fn (string $email) => mb_strtolower(trim($email)))
            ->unique()
            ->count();
        $joinedMembers = (int) $organization->memberships()
            ->whereBetween('joined_at', [$startDate, $endDate])
            ->distinct()
            ->count('user_id');
        $funnel = [
            'scope' => 'selected_range_distinct_stage_counts',
            'invited' => $invitedRecipients,
        ];

        foreach ([
            'joined' => $joinedMembers,
            'active' => (int) ($rangeParticipantCounts['active_members'] ?? 0),
        ] as $stage => $count) {
            $result = $this->rules->behavioralValue($count, $count, "funnel_{$stage}", 'in the selected range');
            $funnel[$stage] = $result['value'];

            if ($result['suppression_reason'] !== null) {
                $suppressionReasons["funnel.{$stage}"] = $result['suppression_reason'];
            }
        }
        $funnel['onboarded'] = null;
        $suppressionReasons['funnel.onboarded'] = 'Onboarding completion has no timestamp, so it cannot be reliably assigned to the selected date range.';

        $blockingAdoption = [];
        foreach ($rows as $row) {
            $date = $row->metric_date->toDateString();

            if ($row->blocking_members === null) {
                $blockingAdoption[] = [
                    'date' => $date,
                    'rate_percent' => null,
                    'suppression_reason' => "Blocking adoption data is unavailable on {$date}.",
                ];
                $suppressionReasons["blocking_adoption.{$date}"] = "Blocking adoption data is unavailable on {$date}.";

                continue;
            }

            $contributorCount = (int) ($dailyParticipantCounts[$date]['blocking_members'] ?? 0);
            $blockingResult = $this->rules->behavioralValue(
                (int) $row->blocking_members,
                $contributorCount,
                'blocking_adoption',
                "on {$date}",
            );

            if ((int) $row->eligible_members < $this->rules->minimumGroupSize()) {
                $blockingResult = $this->rules->populationValue(
                    null,
                    (int) $row->eligible_members,
                    "on {$date}",
                );
            }

            $rate = $blockingResult['value'] === null || (int) $row->eligible_members === 0
                ? null
                : round(((int) $blockingResult['value'] / (int) $row->eligible_members) * 100, 1);
            $reason = $blockingResult['suppression_reason'];
            $blockingAdoption[] = [
                'date' => $date,
                'rate_percent' => $rate,
                'suppression_reason' => $reason,
            ];

            if ($reason !== null) {
                $suppressionReasons["blocking_adoption.{$date}"] = $reason;
            }
        }

        $streakRateReason = 'Historical streak rate is unavailable because streak_logs stores current streak state, not reliable per-day history.';
        $suppressionReasons['streak_rate'] = $streakRateReason;

        return OrganizationReportResponse::make(
            $this->rules,
            $range,
            $startDate,
            $endDate,
            $this->rules->summaryFeatures($organization),
            [
                'seat_usage' => [
                    'seat_limit' => $seatLimit,
                    'seats_used' => $seatsUsed,
                    'seats_available' => max(0, $seatLimit - $seatsUsed),
                    'pending_invitations' => $pendingInvitationEmails,
                ],
                'daily_active_members' => $dailyActiveMembers,
                'weekly_active_members' => $weeklyActiveMembers,
                'funnel' => $funnel,
                'blocking_adoption' => $blockingAdoption,
                'streak_rate' => null,
            ],
            $suppressionReasons,
        );
    }

    /**
     * Return privacy-safe organization productivity aggregates.
     *
     * @return array<string, mixed>
     */
    public function productivity(Organization $organization, string $range = '30d'): array
    {
        $range = $this->rules->validateRange($range);
        $window = $this->rules->dateWindow($range);
        $startDate = $window['start'];
        $endDate = $window['end'];

        $rows = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->orderBy('metric_date')
            ->get();

        $suppressionReasons = [];
        $dailyParticipantCounts = $this->dailyParticipantCounts($organization, $startDate, $endDate, $rows);
        $rangeParticipantCounts = $this->rangeParticipantCounts($organization, $startDate, $endDate, $rows);

        if ($rows->isEmpty()) {
            $emptyRangeReason = 'No organization daily metric data is available for the selected range.';
            foreach ([
                'weekly_reclaimed_hours',
                'average_focus_time',
                'monotasking_blocks',
                'blocked_app_attempts',
                'context_switches_prevented',
                'estimated_productive_capacity_value',
                'screen_time',
            ] as $metric) {
                $suppressionReasons[$metric] = $emptyRangeReason;
            }
        }

        $totalReclaimedMinutes = $rows->isEmpty()
            ? null
            : (int) $rows->sum(fn (OrganizationDailyMetric $row) => (int) ($row->reclaimed_minutes ?? 0));
        $reclaimedResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => $suppressionReasons['weekly_reclaimed_hours']]
            : $this->rules->behavioralValue(
                $totalReclaimedMinutes,
                (int) ($rangeParticipantCounts['reclaimed_minutes'] ?? 0),
                'reclaimed_minutes',
                'in the selected range',
            );

        $weeklyReclaimedHours = $this->groupRowsByWeek(
            $organization,
            $rows,
            'reclaimed_minutes',
            'reclaimed_minutes',
            'reclaimed_hours',
            fn (OrganizationDailyMetric $row) => (int) ($row->reclaimed_minutes ?? 0),
            fn (int $value) => round($value / 60, 2),
            $suppressionReasons,
        );

        $totalFocusMinutes = $rows->isEmpty()
            ? null
            : (int) $rows->sum(fn (OrganizationDailyMetric $row) => (int) ($row->focus_minutes ?? 0));
        $activeMemberDays = $rows->isEmpty()
            ? 0
            : (int) $rows->sum(fn (OrganizationDailyMetric $row) => (int) ($row->active_members ?? 0));
        $focusResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => $suppressionReasons['average_focus_time']]
            : $this->rules->behavioralValue(
                $activeMemberDays > 0 ? round($totalFocusMinutes / $activeMemberDays, 2) : null,
                (int) ($rangeParticipantCounts['focus_minutes'] ?? 0),
                'average_focus_time',
                'in the selected range',
            );
        if ($activeMemberDays === 0 && $rows->isNotEmpty()) {
            $focusResult = [
                'value' => null,
                'suppression_reason' => 'Average focus time is unavailable because there are zero active member-days in the selected range.',
            ];
        }

        $dailyAverageFocus = $rows->map(function (OrganizationDailyMetric $row) use ($dailyParticipantCounts, &$suppressionReasons) {
            $date = $row->metric_date->toDateString();
            $participantCount = (int) ($dailyParticipantCounts[$date]['focus_minutes'] ?? 0);
            $activeMembers = (int) ($row->active_members ?? 0);
            $value = $activeMembers > 0
                ? round((int) ($row->focus_minutes ?? 0) / $activeMembers, 2)
                : null;
            $result = $activeMembers > 0
                ? $this->rules->behavioralValue($value, $participantCount, 'average_focus_time', "on {$date}")
                : [
                    'value' => null,
                    'suppression_reason' => "Average focus time is unavailable on {$date} because active_members is zero.",
                ];

            if ($result['suppression_reason'] !== null) {
                $suppressionReasons["average_focus_time.{$date}"] = $result['suppression_reason'];
            }

            return [
                'date' => $date,
                'minutes_per_active_member' => $result['value'],
                'suppression_reason' => $result['suppression_reason'],
            ];
        })->values()->all();

        $totalMonotasking = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->monotasking_blocks === null)
            ? null
            : (int) $rows->sum('monotasking_blocks');
        $monotaskingResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => $suppressionReasons['monotasking_blocks']]
            : ($totalMonotasking === null
                ? ['value' => null, 'suppression_reason' => 'Monotasking block data is unavailable for part of the selected range.']
                : $this->rules->behavioralValue(
                    $totalMonotasking,
                    (int) ($rangeParticipantCounts['monotasking_blocks'] ?? 0),
                    'monotasking_blocks',
                    'in the selected range',
                ));
        $weeklyMonotasking = $this->groupRowsByWeek(
            $organization,
            $rows,
            'monotasking_blocks',
            'monotasking_blocks',
            'monotasking_blocks',
            fn (OrganizationDailyMetric $row) => (int) ($row->monotasking_blocks ?? 0),
            fn (int $value) => $value,
            $suppressionReasons,
        );

        $totalBlockedAttempts = $rows->isEmpty()
            ? null
            : (int) $rows->sum('access_attempts');
        $blockedAttemptsResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => $suppressionReasons['blocked_app_attempts']]
            : $this->rules->behavioralValue(
                $totalBlockedAttempts,
                (int) ($rangeParticipantCounts['blocked_opens'] ?? 0),
                'blocked_app_attempts',
                'in the selected range',
            );
        $totalPrevented = $rows->isEmpty()
            ? null
            : (int) $rows->sum('context_switches_prevented');
        $preventedResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => $suppressionReasons['context_switches_prevented']]
            : $this->rules->behavioralValue(
                $totalPrevented,
                (int) ($rangeParticipantCounts['context_switches_prevented'] ?? 0),
                'context_switches_prevented',
                'in the selected range',
            );

        $distractionDaily = $rows->map(function (OrganizationDailyMetric $row) use ($dailyParticipantCounts, &$suppressionReasons) {
            $date = $row->metric_date->toDateString();
            $attemptResult = $this->rules->behavioralValue(
                (int) $row->access_attempts,
                (int) ($dailyParticipantCounts[$date]['blocked_opens'] ?? 0),
                'blocked_app_attempts',
                "on {$date}",
            );
            $preventedResult = $this->rules->behavioralValue(
                (int) $row->context_switches_prevented,
                (int) ($dailyParticipantCounts[$date]['context_switches_prevented'] ?? 0),
                'context_switches_prevented',
                "on {$date}",
            );
            if ($attemptResult['suppression_reason'] !== null) {
                $suppressionReasons["blocked_app_attempts.{$date}"] = $attemptResult['suppression_reason'];
            }
            if ($preventedResult['suppression_reason'] !== null) {
                $suppressionReasons["context_switches_prevented.{$date}"] = $preventedResult['suppression_reason'];
            }

            return [
                'date' => $date,
                'blocked_app_attempts' => $attemptResult['value'],
                'context_switches_prevented' => $preventedResult['value'],
                'suppression_reasons' => array_filter([
                    'blocked_app_attempts' => $attemptResult['suppression_reason'],
                    'context_switches_prevented' => $preventedResult['suppression_reason'],
                ]),
            ];
        })->values()->all();
        $weeklyBlockedAttempts = $this->groupRowsByWeek(
            $organization,
            $rows,
            'access_attempts',
            'blocked_opens',
            'blocked_app_attempts',
            fn (OrganizationDailyMetric $row) => (int) $row->access_attempts,
            fn (int $value) => $value,
            $suppressionReasons,
        );
        $weeklyPrevented = $this->groupRowsByWeek(
            $organization,
            $rows,
            'context_switches_prevented',
            'context_switches_prevented',
            'context_switches_prevented',
            fn (OrganizationDailyMetric $row) => (int) $row->context_switches_prevented,
            fn (int $value) => $value,
            $suppressionReasons,
        );

        $estimatedValue = null;
        if ($reclaimedResult['value'] !== null) {
            $hourlyRate = $organization->reporting_config['blended_hourly_rate'] ?? null;
            if (is_numeric($hourlyRate) && is_finite((float) $hourlyRate) && (float) $hourlyRate >= 0) {
                $estimatedValue = round(((int) $reclaimedResult['value'] / 60) * (float) $hourlyRate, 2);
            } else {
                $suppressionReasons['estimated_productive_capacity_value'] = 'The estimated productive capacity value is unavailable because reporting_config.blended_hourly_rate is missing or invalid.';
            }
        } elseif (($reclaimedResult['suppression_reason'] ?? null) !== null) {
            $suppressionReasons['estimated_productive_capacity_value'] = 'The estimated productive capacity value is unavailable because reclaimed-time data is suppressed.';
        }

        $totalScreenTimeMinutes = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->screen_time_minutes === null)
            ? null
            : (int) $rows->sum('screen_time_minutes');
        $screenResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => $suppressionReasons['screen_time']]
            : ($totalScreenTimeMinutes === null
                ? ['value' => null, 'suppression_reason' => 'Screen-time data is unavailable for part of the selected range.']
                : $this->rules->behavioralValue(
                    $totalScreenTimeMinutes,
                    (int) ($rangeParticipantCounts['screen_time_minutes'] ?? 0),
                    'screen_time',
                    'in the selected range',
                ));
        $dailyScreenTime = $rows->map(function (OrganizationDailyMetric $row) use ($dailyParticipantCounts, &$suppressionReasons) {
            $date = $row->metric_date->toDateString();
            if ($row->screen_time_minutes === null) {
                $result = [
                    'value' => null,
                    'suppression_reason' => "Screen-time data is unavailable on {$date}.",
                ];
            } else {
                $result = $this->rules->behavioralValue(
                    (int) $row->screen_time_minutes,
                    (int) ($dailyParticipantCounts[$date]['screen_time_minutes'] ?? 0),
                    'screen_time',
                    "on {$date}",
                );
            }
            if ($result['suppression_reason'] !== null) {
                $suppressionReasons["screen_time.{$date}"] = $result['suppression_reason'];
            }

            return [
                'date' => $date,
                'minutes' => $result['value'],
                'hours' => $result['value'] === null ? null : round(((int) $result['value']) / 60, 2),
                'suppression_reason' => $result['suppression_reason'],
            ];
        })->values()->all();
        $weeklyScreenTime = $this->groupRowsByWeek(
            $organization,
            $rows,
            'screen_time_minutes',
            'screen_time_minutes',
            'screen_time',
            fn (OrganizationDailyMetric $row) => (int) ($row->screen_time_minutes ?? 0),
            fn (int $value) => $value,
            $suppressionReasons,
        );

        if ($reclaimedResult['suppression_reason'] !== null) {
            $suppressionReasons['weekly_reclaimed_hours'] = $reclaimedResult['suppression_reason'];
        }
        if ($focusResult['suppression_reason'] !== null) {
            $suppressionReasons['average_focus_time'] = $focusResult['suppression_reason'];
        }
        if ($monotaskingResult['suppression_reason'] !== null) {
            $suppressionReasons['monotasking_blocks'] = $monotaskingResult['suppression_reason'];
        }
        if ($blockedAttemptsResult['suppression_reason'] !== null) {
            $suppressionReasons['blocked_app_attempts'] = $blockedAttemptsResult['suppression_reason'];
        }
        if ($preventedResult['suppression_reason'] !== null) {
            $suppressionReasons['context_switches_prevented'] = $preventedResult['suppression_reason'];
        }
        if ($screenResult['suppression_reason'] !== null) {
            $suppressionReasons['screen_time'] = $screenResult['suppression_reason'];
        }

        return OrganizationReportResponse::make(
            $this->rules,
            $range,
            $startDate,
            $endDate,
            $this->rules->summaryFeatures($organization),
            [
                'focus_time_won_back' => [
                    'period_reclaimed_hours' => $reclaimedResult['value'] === null ? null : round(((int) $reclaimedResult['value']) / 60, 2),
                    'weekly_reclaimed_hours' => $weeklyReclaimedHours,
                ],
                'average_focus_time' => [
                    'period_minutes_per_active_member_per_day' => $focusResult['value'],
                    'daily' => $dailyAverageFocus,
                ],
                'uninterrupted_focus_blocks' => [
                    'period_total' => $monotaskingResult['value'],
                    'weekly' => $weeklyMonotasking,
                ],
                'distractions_stopped' => [
                    'blocked_app_attempts' => $blockedAttemptsResult['value'],
                    'context_switches_prevented' => $preventedResult['value'],
                    'daily' => $distractionDaily,
                    'weekly_blocked_app_attempts' => $weeklyBlockedAttempts,
                    'weekly_context_switches_prevented' => $weeklyPrevented,
                ],
                'estimated_productive_capacity_value' => $estimatedValue,
                'aggregate_screen_time' => [
                    'period_minutes' => $screenResult['value'],
                    'period_hours' => $screenResult['value'] === null ? null : round(((int) $screenResult['value']) / 60, 2),
                    'daily' => $dailyScreenTime,
                    'weekly' => $weeklyScreenTime,
                ],
            ],
            $suppressionReasons,
        );
    }

    /**
     * Return the Premium organization wellbeing aggregates.
     *
     * @return array<string, mixed>
     */
    public function wellbeing(Organization $organization, string $range = '30d'): array
    {
        if (! $this->rules->featureAvailable($organization, 'wellbeing_reports')) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(
                403,
                'The wellbeing report requires a Premium or Custom package.',
            );
        }

        $range = $this->rules->validateRange($range);
        $window = $this->rules->dateWindow($range);
        $startDate = $window['start'];
        $endDate = $window['end'];

        $rows = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->orderBy('metric_date')
            ->get();

        $suppressionReasons = [];
        $rangeParticipants = $this->rangeParticipantCounts($organization, $startDate, $endDate, $rows);
        $moodParticipantCount = (int) ($rangeParticipants['mood_responders'] ?? 0);

        $weeklyEnergy = [];
        $weeklyMoodDistribution = [];
        if ($rows->isNotEmpty()) {
            $rows->groupBy(fn (OrganizationDailyMetric $row) => $row->metric_date->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
                ->sortKeys()
                ->each(function (Collection $weekRows, string $weekStart) use (&$weeklyEnergy, &$weeklyMoodDistribution, &$suppressionReasons, $organization) {
                    $weekStartDate = Carbon::parse($weekStart)->utc()->startOfDay();
                    $weekEndDate = $weekStartDate->copy()->endOfWeek(Carbon::SUNDAY);
                    $weekParticipants = $this->rangeParticipantCounts(
                        $organization,
                        $weekStartDate,
                        $weekEndDate,
                        $weekRows,
                    );
                    $weekResponderCount = (int) ($weekParticipants['mood_responders'] ?? 0);
                    $responseCount = (int) $weekRows->sum('mood_response_count');
                    $weightedScoreTotal = (float) $weekRows->sum(
                        fn (OrganizationDailyMetric $row) => ((float) ($row->average_mood_score ?? 0))
                            * (int) $row->mood_response_count,
                    );
                    $averageScore = $responseCount > 0
                        ? $weightedScoreTotal / $responseCount
                        : null;

                    $energyResult = $averageScore === null
                        ? [
                            'value' => null,
                            'suppression_reason' => "Wellbeing data is unavailable for the week starting {$weekStart}.",
                        ]
                        : $this->rules->behavioralValue(
                            round((($averageScore - 1) * 25), 1),
                            $weekResponderCount,
                            'organizational_energy_index',
                            "for the week starting {$weekStart}",
                        );
                    $weeklyEnergy[] = [
                        'week_start' => $weekStart,
                        'energy_index' => $energyResult['value'],
                        'suppression_reason' => $energyResult['suppression_reason'],
                    ];
                    if ($energyResult['suppression_reason'] !== null) {
                        $suppressionReasons["organizational_energy_index.{$weekStart}"] = $energyResult['suppression_reason'];
                    }

                    $distribution = [];
                    foreach ($weekRows as $row) {
                        foreach ((array) ($row->mood_distribution ?? []) as $category => $count) {
                            $distribution[(string) $category] = ($distribution[(string) $category] ?? 0) + (int) $count;
                        }
                    }
                    $distributionResult = $this->rules->behavioralValue(
                        $distribution,
                        $weekResponderCount,
                        'mood_distribution',
                        "for the week starting {$weekStart}",
                    );
                    $weeklyMoodDistribution[] = [
                        'week_start' => $weekStart,
                        'distribution' => $distributionResult['value'],
                        'suppression_reason' => $distributionResult['suppression_reason'],
                    ];
                    if ($distributionResult['suppression_reason'] !== null) {
                        $suppressionReasons["mood_distribution.{$weekStart}"] = $distributionResult['suppression_reason'];
                    }
                });
        }

        $checkIns = (int) $rows->sum('mood_response_count');
        $checkInResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => 'No organization daily metric data is available for the selected range.']
            : $this->rules->behavioralValue(
                $checkIns,
                $moodParticipantCount,
                'check_ins',
                'in the selected range',
            );

        $distribution = [];
        foreach ($rows as $row) {
            foreach ((array) ($row->mood_distribution ?? []) as $category => $count) {
                $distribution[(string) $category] = ($distribution[(string) $category] ?? 0) + (int) $count;
            }
        }
        $distributionResult = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => 'No organization daily metric data is available for the selected range.']
            : $this->rules->behavioralValue(
                $distribution,
                $moodParticipantCount,
                'mood_distribution',
                'in the selected range',
            );

        $periodEnergy = null;
        $totalMoodResponses = (int) $rows->sum('mood_response_count');
        if ($rows->isNotEmpty() && $totalMoodResponses > 0) {
            $weightedScoreTotal = 0.0;
            foreach ($rows as $row) {
                $weightedScoreTotal += ((float) ($row->average_mood_score ?? 0)) * (int) $row->mood_response_count;
            }
            $periodAverageScore = $weightedScoreTotal / $totalMoodResponses;
            $periodEnergy = $this->rules->behavioralValue(
                round((($periodAverageScore - 1) * 25), 1),
                $moodParticipantCount,
                'organizational_energy_index',
                'in the selected range',
            );
        } else {
            $periodEnergy = [
                'value' => null,
                'suppression_reason' => 'Wellbeing data is unavailable for the selected range.',
            ];
        }

        foreach ([
            'organizational_energy_index' => $periodEnergy,
            'mood_distribution' => $distributionResult,
            'check_ins' => $checkInResult,
        ] as $metric => $result) {
            if ($result['suppression_reason'] !== null) {
                $suppressionReasons[$metric] = $result['suppression_reason'];
            }
        }

        return OrganizationReportResponse::make(
            $this->rules,
            $range,
            $startDate,
            $endDate,
            $this->rules->summaryFeatures($organization),
            [
                'organizational_energy_index' => [
                    'period_value' => $periodEnergy['value'],
                    'weekly' => $weeklyEnergy,
                ],
                'mood_distribution' => $distributionResult['value'],
                'weekly_mood_distribution' => $weeklyMoodDistribution,
                'check_in_count' => $checkInResult['value'],
            ],
            $suppressionReasons,
        );
    }

    /**
     * Return privacy-safe organization challenge and team-activity aggregates.
     *
     * @return array<string, mixed>
     */
    public function challenges(Organization $organization, string $range = '30d'): array
    {
        $range = $this->rules->validateRange($range);
        $window = $this->rules->dateWindow($range);
        $startDate = $window['start'];
        $endDate = $window['end'];

        $rows = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->orderBy('metric_date')
            ->get();
        $suppressionReasons = [];
        $dailyParticipants = $this->dailyParticipantCounts($organization, $startDate, $endDate, $rows);
        $rangeParticipants = $this->rangeParticipantCounts($organization, $startDate, $endDate, $rows);

        $participantCount = (int) ($rangeParticipants['challenge_participants'] ?? 0);
        $eligibleMembers = $rows->isEmpty()
            ? 0
            : (int) $rows->max(fn (OrganizationDailyMetric $row) => (int) $row->eligible_members);
        $participation = $this->rules->behavioralValue(
            $participantCount,
            $participantCount,
            'challenge_participation',
            'in the selected range',
        );
        $participationData = [
            'took_part' => $participation['value'],
            'not_yet' => null,
            'participation_percentage' => null,
            'denominator' => null,
        ];
        if ($participation['value'] !== null) {
            // "Not yet" is itself a group of people, so it must also meet the minimum group size.
            // The denominator and percentage are hidden with it, because either one together with
            // took_part gives the not-yet count back.
            $notYetCount = max(0, $eligibleMembers - $participantCount);
            if ($this->rules->meetsMinimumGroupSize($notYetCount)) {
                $participationData['denominator'] = $eligibleMembers;
                $participationData['not_yet'] = $notYetCount;
                $participationData['participation_percentage'] = $eligibleMembers > 0
                    ? round(min(1, $participantCount / $eligibleMembers) * 100, 1)
                    : null;
            } else {
                $suppressionReasons['challenge_participation.not_yet'] = 'Fewer than '.$this->rules->minimumGroupSize()
                    .' distinct members have not taken part in the selected range, so not_yet, denominator and participation_percentage are hidden.';
            }
        }
        if ($participation['suppression_reason'] !== null) {
            $suppressionReasons['challenge_participation'] = $participation['suppression_reason'];
        }

        $acceptedCount = $rows->isEmpty() ? null : (int) $rows->sum('challenge_acceptances');
        $completedCount = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->challenges_completed === null)
            ? null
            : (int) $rows->sum('challenges_completed');
        $accepted = $rows->isEmpty()
            ? ['value' => null, 'suppression_reason' => 'No organization daily metric data is available for the selected range.']
            : $this->rules->behavioralValue(
                $acceptedCount,
                (int) ($rangeParticipants['challenges_accepted'] ?? 0),
                'accepted_challenges',
                'in the selected range',
            );
        $completed = $completedCount === null
            ? ['value' => null, 'suppression_reason' => 'Completed challenge data is unavailable for part of the selected range.']
            : $this->rules->behavioralValue(
                $completedCount,
                (int) ($rangeParticipants['challenges_completed'] ?? 0),
                'completed_challenges',
                'in the selected range',
            );
        // Acceptances are counted on the day they were made and completions on the day they
        // finished, so a range can hold completions of challenges accepted before it. The ratio
        // is capped at 100% so it never reports more completions than acceptances.
        $completionPercentage = $accepted['value'] !== null
            && $completed['value'] !== null
            && (int) $accepted['value'] > 0
            ? round(min(1, (int) $completed['value'] / (int) $accepted['value']) * 100, 1)
            : null;

        $dailyChallenges = $rows->map(function (OrganizationDailyMetric $row) use ($dailyParticipants, &$suppressionReasons) {
            $date = $row->metric_date->toDateString();
            $acceptedDay = $this->rules->behavioralValue(
                (int) $row->challenge_acceptances,
                (int) ($dailyParticipants[$date]['challenges_accepted'] ?? 0),
                'accepted_challenges',
                "on {$date}",
            );
            $completedDay = $row->challenges_completed === null
                ? ['value' => null, 'suppression_reason' => "Completed challenge data is unavailable on {$date}."]
                : $this->rules->behavioralValue(
                    (int) $row->challenges_completed,
                    (int) ($dailyParticipants[$date]['challenges_completed'] ?? 0),
                    'completed_challenges',
                    "on {$date}",
                );
            foreach ([
                "accepted_challenges.{$date}" => $acceptedDay,
                "completed_challenges.{$date}" => $completedDay,
            ] as $reasonKey => $result) {
                if ($result['suppression_reason'] !== null) {
                    $suppressionReasons[$reasonKey] = $result['suppression_reason'];
                }
            }

            return [
                'date' => $date,
                'accepted' => $acceptedDay['value'],
                'completed' => $completedDay['value'],
            ];
        })->values()->all();

        $weeklyAccepted = $this->groupRowsByWeek(
            $organization,
            $rows,
            'challenge_acceptances',
            'challenges_accepted',
            'accepted_challenges',
            fn (OrganizationDailyMetric $row) => (int) $row->challenge_acceptances,
            fn (int $value) => $value,
            $suppressionReasons,
        );
        $weeklyCompleted = $this->groupRowsByWeek(
            $organization,
            $rows,
            'challenges_completed',
            'challenges_completed',
            'completed_challenges',
            fn (OrganizationDailyMetric $row) => (int) ($row->challenges_completed ?? 0),
            fn (int $value) => $value,
            $suppressionReasons,
        );

        $goalTotal = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->goals_total === null)
            ? null
            : (int) $rows->sum('goals_total');
        $goalCompleted = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->goals_completed === null)
            ? null
            : (int) $rows->sum('goals_completed');
        $goal = $goalTotal === null
            ? ['value' => null, 'suppression_reason' => 'Goal achievement data is unavailable for part of the selected range.']
            : $this->rules->behavioralValue(
                $goalCompleted,
                (int) ($rangeParticipants['goals_completed'] ?? 0),
                'goal_achievement',
                'in the selected range',
            );
        $goalPercentage = $goal['value'] !== null && $goalTotal > 0
            ? round(((int) $goal['value'] / $goalTotal) * 100, 1)
            : null;
        $weeklyGoals = $this->weeklyGoalAchievement($organization, $rows, $suppressionReasons);

        $groupSessions = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->group_sessions === null)
            ? ['value' => null, 'suppression_reason' => 'Group challenge session data is unavailable for the selected range.']
            : $this->rules->behavioralValue(
                (int) $rows->sum('group_sessions'),
                (int) ($rangeParticipants['group_participants'] ?? 0),
                'group_challenges',
                'in the selected range',
            );
        $groupParticipants = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->group_participants === null)
            ? ['value' => null, 'suppression_reason' => 'Group challenge participant data is unavailable for the selected range.']
            : $this->rules->behavioralValue(
                (int) $rows->sum(fn (OrganizationDailyMetric $row) => (int) $row->group_participants),
                (int) ($rangeParticipants['group_participants'] ?? 0),
                'group_challenge_participants',
                'in the selected range',
            );
        $weeklyGroupSessions = $this->groupRowsByWeek(
            $organization,
            $rows,
            'group_sessions',
            'group_participants',
            'group_challenge_sessions',
            fn (OrganizationDailyMetric $row) => (int) ($row->group_sessions ?? 0),
            fn (int $value) => $value,
            $suppressionReasons,
        );
        $weeklyGroupParticipants = $this->groupRowsByWeek(
            $organization,
            $rows,
            'group_participants',
            'group_participants',
            'group_challenge_participants',
            fn (OrganizationDailyMetric $row) => (int) ($row->group_participants ?? 0),
            fn (int $value) => $value,
            $suppressionReasons,
        );

        $articlesAssigned = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->articles_assigned === null)
            ? ['value' => null, 'suppression_reason' => 'Assigned article data is unavailable for the selected range.']
            : $this->rules->behavioralValue(
                (int) $rows->sum('articles_assigned'),
                (int) ($rangeParticipants['articles_assigned'] ?? 0),
                'articles_assigned',
                'in the selected range',
            );
        $articlesSaved = $rows->isEmpty() || $rows->contains(fn (OrganizationDailyMetric $row) => $row->articles_saved === null)
            ? ['value' => null, 'suppression_reason' => 'Saved article data is unavailable for the selected range.']
            : $this->rules->behavioralValue(
                (int) $rows->sum('articles_saved'),
                (int) ($rangeParticipants['articles_saved'] ?? 0),
                'articles_saved',
                'in the selected range',
            );
        $dailyArticles = $rows->map(function (OrganizationDailyMetric $row) use ($dailyParticipants, &$suppressionReasons) {
            $date = $row->metric_date->toDateString();
            $assigned = $row->articles_assigned === null
                ? ['value' => null, 'suppression_reason' => "Assigned article data is unavailable on {$date}."]
                : $this->rules->behavioralValue(
                    (int) $row->articles_assigned,
                    (int) ($dailyParticipants[$date]['articles_assigned'] ?? 0),
                    'articles_assigned',
                    "on {$date}",
                );
            $saved = $row->articles_saved === null
                ? ['value' => null, 'suppression_reason' => "Saved article data is unavailable on {$date}."]
                : $this->rules->behavioralValue(
                    (int) $row->articles_saved,
                    (int) ($dailyParticipants[$date]['articles_saved'] ?? 0),
                    'articles_saved',
                    "on {$date}",
                );
            foreach ([
                "articles_assigned.{$date}" => $assigned,
                "articles_saved.{$date}" => $saved,
            ] as $reasonKey => $result) {
                if ($result['suppression_reason'] !== null) {
                    $suppressionReasons[$reasonKey] = $result['suppression_reason'];
                }
            }

            return ['date' => $date, 'assigned' => $assigned['value'], 'saved' => $saved['value']];
        })->values()->all();
        $weeklyArticlesAssigned = $this->groupRowsByWeek(
            $organization,
            $rows,
            'articles_assigned',
            'articles_assigned',
            'articles_assigned',
            fn (OrganizationDailyMetric $row) => (int) ($row->articles_assigned ?? 0),
            fn (int $value) => $value,
            $suppressionReasons,
        );
        $weeklyArticlesSaved = $this->groupRowsByWeek(
            $organization,
            $rows,
            'articles_saved',
            'articles_saved',
            'articles_saved',
            fn (OrganizationDailyMetric $row) => (int) ($row->articles_saved ?? 0),
            fn (int $value) => $value,
            $suppressionReasons,
        );

        foreach ([
            'accepted_challenges' => $accepted,
            'completed_challenges' => $completed,
            'goal_achievement' => $goal,
            'group_challenges' => $groupSessions,
            'group_challenge_participants' => $groupParticipants,
            'articles_assigned' => $articlesAssigned,
            'articles_saved' => $articlesSaved,
        ] as $metric => $result) {
            if ($result['suppression_reason'] !== null) {
                $suppressionReasons[$metric] = $result['suppression_reason'];
            }
        }

        return OrganizationReportResponse::make(
            $this->rules,
            $range,
            $startDate,
            $endDate,
            $this->rules->summaryFeatures($organization),
            [
                'challenge_participation' => $participationData,
                'accepted_vs_completed' => [
                    'accepted' => $accepted['value'],
                    'completed' => $completed['value'],
                    'completion_percentage' => $completionPercentage,
                    'daily' => $dailyChallenges,
                    'weekly_accepted' => $weeklyAccepted,
                    'weekly_completed' => $weeklyCompleted,
                ],
                'goal_achievement' => [
                    'period_percentage' => $goalPercentage,
                    'total_goals' => $goal['value'] === null ? null : $goalTotal,
                    'completed_goals' => $goal['value'],
                    'weekly' => $weeklyGoals,
                ],
                'group_challenges' => [
                    'sessions' => $groupSessions['value'],
                    'distinct_participants' => $groupParticipants['value'],
                    'weekly_sessions' => $weeklyGroupSessions,
                    'weekly_participants' => $weeklyGroupParticipants,
                ],
                'articles' => [
                    'assigned' => $articlesAssigned['value'],
                    'saved' => $articlesSaved['value'],
                    'daily' => $dailyArticles,
                    'weekly_assigned' => $weeklyArticlesAssigned,
                    'weekly_saved' => $weeklyArticlesSaved,
                    'reads_reported' => false,
                ],
                'work_category_challenges' => [
                    'value' => null,
                    'status' => 'deferred',
                    'reason' => 'D4: no reliable WORK category challenge definition is available.',
                ],
            ],
            $suppressionReasons,
        );
    }

    /**
     * Compare a locked organization baseline with the selected current period.
     *
     * @return array<string, mixed>
     */
    public function baselineReport(Organization $organization, string $range = '30d'): array
    {
        $range = $this->rules->validateRange($range);
        $window = $this->rules->dateWindow($range);
        $startDate = $window['start'];
        $endDate = $window['end'];

        $rows = OrganizationDailyMetric::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('metric_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->orderBy('metric_date')
            ->get();

        $baseline = $organization->baselines()
            ->whereNotNull('locked_at')
            ->latest('locked_at')
            ->first();

        $suppressionReasons = [];
        if ($baseline === null) {
            $reason = 'No locked baseline is available for this organization.';
            $baselineData = null;
            $metrics = [
                'focus_minutes_per_day' => $this->unavailableBaselineMetric($reason),
                'blocked_opens_per_day' => $this->unavailableBaselineMetric($reason),
                'reclaimed_minutes_per_day' => $this->unavailableBaselineMetric($reason),
                'average_mood' => $this->unavailableBaselineMetric($reason),
            ];
            foreach (array_keys($metrics) as $metric) {
                $suppressionReasons[$metric] = $reason;
            }
        } else {
            $baselineData = [
                'id' => (int) $baseline->id,
                'period' => [
                    'start' => $baseline->baseline_start->toDateString(),
                    'end' => $baseline->baseline_end->toDateString(),
                ],
                'locked_at' => $baseline->locked_at?->utc()->toISOString(),
                'source' => $baseline->source,
                'active_users' => $this->rules->meetsMinimumGroupSize((int) $baseline->active_users)
                    ? (int) $baseline->active_users
                    : null,
            ];

            $rangeParticipants = $this->rangeParticipantCounts($organization, $startDate, $endDate, $rows);
            // Baseline values are per-member daily averages (avg_focus_minutes and friends), so the
            // current period uses the same unit: the metric total divided by active member-days.
            $activeMemberDays = (int) $rows->sum(fn (OrganizationDailyMetric $row) => (int) ($row->active_members ?? 0));
            $perActiveMemberDay = fn (string $column) => $rows->isEmpty() || $activeMemberDays === 0
                ? null
                : round((int) $rows->sum($column) / $activeMemberDays, 2);
            $currentFocus = $perActiveMemberDay('focus_minutes');
            $currentBlocked = $perActiveMemberDay('access_attempts');
            $currentReclaimed = $perActiveMemberDay('reclaimed_minutes');

            $moodResponses = (int) $rows->sum('mood_response_count');
            $currentMood = null;
            if ($moodResponses > 0) {
                $weightedMood = 0.0;
                foreach ($rows as $row) {
                    $weightedMood += ((float) ($row->average_mood_score ?? 0)) * (int) $row->mood_response_count;
                }
                $currentMood = round($weightedMood / $moodResponses, 2);
            }

            $baselineEligible = (int) $baseline->active_users;
            $metrics = [
                'focus_minutes_per_day' => $this->baselineComparison(
                    (float) $baseline->avg_focus_minutes,
                    $currentFocus,
                    $baselineEligible,
                    (int) ($rangeParticipants['focus_minutes'] ?? 0),
                    'focus_minutes_per_day',
                    'focus minutes per day',
                    $suppressionReasons,
                ),
                'blocked_opens_per_day' => $this->baselineComparison(
                    (float) $baseline->avg_access_attempts,
                    $currentBlocked,
                    $baselineEligible,
                    (int) ($rangeParticipants['blocked_opens'] ?? 0),
                    'blocked_opens_per_day',
                    'blocked opens per day',
                    $suppressionReasons,
                ),
                'reclaimed_minutes_per_day' => $this->baselineComparison(
                    (float) $baseline->avg_reclaimed_minutes,
                    $currentReclaimed,
                    $baselineEligible,
                    (int) ($rangeParticipants['reclaimed_minutes'] ?? 0),
                    'reclaimed_minutes_per_day',
                    'reclaimed minutes per day',
                    $suppressionReasons,
                ),
                'average_mood' => $this->baselineComparison(
                    $baseline->avg_mood_score === null ? null : (float) $baseline->avg_mood_score,
                    $currentMood,
                    $baselineEligible,
                    (int) ($rangeParticipants['mood_responders'] ?? 0),
                    'average_mood',
                    'average mood',
                    $suppressionReasons,
                ),
            ];
        }

        return OrganizationReportResponse::make(
            $this->rules,
            $range,
            $startDate,
            $endDate,
            $this->rules->summaryFeatures($organization),
            [
                'baseline' => $baselineData,
                'current_period' => [
                    'start' => $startDate->toDateString(),
                    'end' => $endDate->toDateString(),
                ],
                'metrics' => $metrics,
            ],
            $suppressionReasons,
        );
    }

    /**
     * @return array{baseline_value: null, current_value: null, percentage_change: null, suppression_reason: string}
     */
    private function unavailableBaselineMetric(string $reason): array
    {
        return [
            'baseline_value' => null,
            'current_value' => null,
            'percentage_change' => null,
            'suppression_reason' => $reason,
        ];
    }

    /**
     * @param  array<string, string>  $suppressionReasons
     * @return array{baseline_value: ?float, current_value: ?float, percentage_change: ?float, suppression_reason: ?string}
     */
    private function baselineComparison(
        ?float $baselineValue,
        ?float $currentValue,
        int $baselineParticipants,
        int $currentParticipants,
        string $metricKey,
        string $metric,
        array &$suppressionReasons,
    ): array {
        $reason = null;

        if ($baselineParticipants < $this->rules->minimumGroupSize()) {
            $reason = 'Fewer than '.$this->rules->minimumGroupSize().' distinct members were eligible in the baseline period.';
        } elseif (! $this->rules->meetsMinimumGroupSize($currentParticipants)) {
            $result = $this->rules->behavioralValue(
                null,
                $currentParticipants,
                $metric,
                'in the selected range',
            );
            $reason = $result['suppression_reason'];
        } elseif ($baselineValue === null) {
            $reason = "Baseline {$metric} data is unavailable.";
        } elseif ($currentValue === null) {
            $reason = "Current {$metric} data is unavailable for the selected range.";
        } elseif ($baselineValue === 0.0) {
            $reason = "Percentage change is unavailable because the baseline {$metric} value is zero.";
        }

        $percentageChange = $reason === null
            ? round((($currentValue - $baselineValue) / $baselineValue) * 100, 1)
            : null;

        $suppressionReasons[$metricKey] = $reason;
        if ($reason === null) {
            unset($suppressionReasons[$metricKey]);
        }

        return [
            'baseline_value' => $reason === null ? $baselineValue : null,
            'current_value' => $reason === null ? $currentValue : null,
            'percentage_change' => $percentageChange,
            'suppression_reason' => $reason,
        ];
    }

    /**
     * Return a baseline payload with values that lack distinct-contributor evidence suppressed.
     *
     * @return array<string, mixed>
     */
    public function baselineResponseData(OrganizationBaseline $baseline): array
    {
        $data = $baseline->toArray();
        $reasons = [];

        $activeUsers = $this->rules->populationValue(
            $data['active_users'],
            (int) $baseline->active_users,
            'in the baseline period',
        );
        $data['active_users'] = $activeUsers['value'];
        if ($activeUsers['suppression_reason'] !== null) {
            $reasons['active_users'] = $activeUsers['suppression_reason'];
        }

        foreach (['avg_focus_minutes', 'avg_access_attempts', 'avg_reclaimed_minutes', 'avg_mood_score'] as $field) {
            $data[$field] = null;
            $reasons[$field] = self::BASELINE_SUPPRESSION_REASON;
        }

        $data['suppression_reasons'] = $reasons;

        return $data;
    }

    /**
     * @param  Collection<int, OrganizationDailyMetric>  $rows
     * @return list<array<string, mixed>>
     */
    private function weeklyGoalAchievement(
        Organization $organization,
        Collection $rows,
        array &$suppressionReasons,
    ): array {
        if ($rows->isEmpty()) {
            return [];
        }

        return $rows
            ->groupBy(fn (OrganizationDailyMetric $row) => $row->metric_date->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->map(function (Collection $weekRows, string $weekStart) use ($organization, &$suppressionReasons) {
                $weekRows = $weekRows->values();
                $totalGoals = $weekRows->contains(fn (OrganizationDailyMetric $row) => $row->goals_total === null)
                    ? null
                    : (int) $weekRows->sum('goals_total');
                $completedGoals = $weekRows->contains(fn (OrganizationDailyMetric $row) => $row->goals_completed === null)
                    ? null
                    : (int) $weekRows->sum('goals_completed');
                $weekStartDate = Carbon::parse($weekStart)->utc()->startOfDay();
                $participantCounts = $this->rangeParticipantCounts(
                    $organization,
                    $weekStartDate,
                    $weekStartDate->copy()->endOfWeek(Carbon::SUNDAY),
                    $weekRows,
                );
                $participantCount = (int) ($participantCounts['goals_completed'] ?? 0);

                if ($totalGoals === null || $completedGoals === null) {
                    $percentage = null;
                    $reason = "Goal achievement data is unavailable for the week starting {$weekStart}.";
                } elseif ($totalGoals === 0) {
                    $percentage = null;
                    $reason = "No goals were recorded for the week starting {$weekStart}.";
                } else {
                    $result = $this->rules->behavioralValue(
                        round(($completedGoals / $totalGoals) * 100, 1),
                        $participantCount,
                        'goal_achievement',
                        "for the week starting {$weekStart}",
                    );
                    $percentage = $result['value'];
                    $reason = $result['suppression_reason'];
                }

                if ($reason !== null) {
                    $suppressionReasons["goal_achievement.{$weekStart}"] = $reason;
                }

                // The weekly counts follow the same 20-member rule as the percentage: they are
                // released only when enough distinct members contributed that week, as for the
                // range-level total_goals and completed_goals.
                $countsReleased = $totalGoals !== null
                    && $completedGoals !== null
                    && $this->rules->meetsMinimumGroupSize($participantCount);

                return [
                    'week_start' => $weekStart,
                    'achievement_percentage' => $percentage,
                    'total_goals' => $countsReleased ? $totalGoals : null,
                    'completed_goals' => $countsReleased ? $completedGoals : null,
                    'suppression_reason' => $reason,
                ];
            })
            ->sortKeys()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, OrganizationDailyMetric>  $rows
     * @return list<array{week_start: string, value: mixed, suppression_reason: ?string}>
     */
    private function groupRowsByWeek(
        Organization $organization,
        Collection $rows,
        string $sourceField,
        string $participantMetricKey,
        string $outputField,
        callable $valueExtractor,
        callable $valueConverter,
        array &$suppressionReasons,
    ): array {
        if ($rows->isEmpty()) {
            return [];
        }

        $weekGroups = $rows->groupBy(
            fn (OrganizationDailyMetric $row) => $row->metric_date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
        );

        return $weekGroups->map(function (Collection $weekRows, string $weekStart) use (
            $organization,
            $sourceField,
            $participantMetricKey,
            $outputField,
            $valueExtractor,
            $valueConverter,
            &$suppressionReasons,
        ) {
            $weekRows = $weekRows->values();
            $weekStartDate = Carbon::parse($weekStart)->utc()->startOfDay();
            $weekEndDate = $weekStartDate->copy()->endOfWeek(Carbon::SUNDAY);
            $participantCounts = $this->rangeParticipantCounts(
                $organization,
                $weekStartDate,
                $weekEndDate,
                $weekRows,
            );

            if ($weekRows->contains(fn (OrganizationDailyMetric $row) => $row->{$sourceField} === null)) {
                $result = [
                    'value' => null,
                    'suppression_reason' => "{$outputField} data is unavailable for the week starting {$weekStart}.",
                ];
            } else {
                $rawValue = (int) $weekRows->sum(fn (OrganizationDailyMetric $row) => $valueExtractor($row));
                $result = $this->rules->behavioralValue(
                    $rawValue,
                    (int) ($participantCounts[$participantMetricKey] ?? 0),
                    $outputField,
                    "for the week starting {$weekStart}",
                );
            }

            if ($result['suppression_reason'] !== null) {
                $suppressionReasons["{$outputField}.{$weekStart}"] = $result['suppression_reason'];
            }

            return [
                'week_start' => $weekStart,
                $outputField => $result['value'] === null ? null : $valueConverter((int) $result['value']),
                'suppression_reason' => $result['suppression_reason'],
            ];
        })->sortKeys()->values()->all();
    }

    private function rangeParticipantCounts(
        Organization $organization,
        Carbon $startDate,
        Carbon $endDate,
        Collection $rows,
    ): array {
        $versions = $this->reportVersions($rows);

        if ($versions === []) {
            return [];
        }

        $query = DB::table('organization_report_participants as participants')
            ->where('participants.organization_id', $organization->id)
            ->where('participants.fingerprint_key_id', OrganizationReportParticipant::currentFingerprintKeyId())
            ->whereBetween('participants.metric_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->select('participants.metric_key')
            ->selectRaw('COUNT(DISTINCT member_fingerprint) AS distinct_members')
            ->groupBy('participants.metric_key');
        $this->constrainToReportVersions($query, $versions, 'participants');

        return $query->get()
            ->mapWithKeys(fn ($row) => [$row->metric_key => (int) $row->distinct_members])
            ->all();
    }

    private function dailyParticipantCounts(
        Organization $organization,
        Carbon $startDate,
        Carbon $endDate,
        Collection $rows,
    ): array {
        $versions = $this->reportVersions($rows);

        if ($versions === []) {
            return [];
        }

        $counts = [];

        $query = DB::table('organization_report_participants as participants')
            ->where('participants.organization_id', $organization->id)
            ->where('participants.fingerprint_key_id', OrganizationReportParticipant::currentFingerprintKeyId())
            ->whereBetween('participants.metric_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->select('participants.metric_date', 'participants.metric_key')
            ->selectRaw('COUNT(DISTINCT participants.member_fingerprint) AS distinct_members')
            ->groupBy('participants.metric_date', 'participants.metric_key');
        $this->constrainToReportVersions($query, $versions, 'participants');

        $query->get()
            ->each(function ($row) use (&$counts) {
                $date = Carbon::parse($row->metric_date)->toDateString();
                $counts[$date][$row->metric_key] = (int) $row->distinct_members;
            });

        return $counts;
    }

    /**
     * @return list<array{metric_date: string, report_version: string}>
     */
    private function reportVersions(Collection $rows): array
    {
        return $rows
            ->filter(fn (OrganizationDailyMetric $row) => $row->report_version !== null)
            ->map(fn (OrganizationDailyMetric $row) => [
                'metric_date' => $row->metric_date->toDateString(),
                'report_version' => $row->report_version,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{metric_date: string, report_version: string}>  $versions
     */
    private function constrainToReportVersions(Builder $query, array $versions, string $tableAlias): void
    {
        $query->where(function (Builder $query) use ($versions, $tableAlias) {
            foreach ($versions as $index => $version) {
                $constraint = fn (Builder $versionQuery) => $versionQuery
                    ->where("{$tableAlias}.metric_date", $version['metric_date'])
                    ->where("{$tableAlias}.report_version", $version['report_version']);

                if ($index === 0) {
                    $query->where($constraint);
                } else {
                    $query->orWhere($constraint);
                }
            }
        });
    }
}
