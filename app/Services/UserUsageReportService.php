<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UserUsageReportService
{
    private const ACCEPTED_CHALLENGE_STATUSES = ['started', 'completed', 'failed'];

    public function report(int $userId, string $range): array
    {
        $days = match ($range) {
            '7d' => 7,
            '30d' => 30,
            default => throw new InvalidArgumentException('Usage report range must be 7d or 30d.'),
        };

        $now = CarbonImmutable::now('UTC');
        $start = $now->startOfDay()->subDays($days - 1);
        $end = $now;
        $timestamps = [$start->toDateTimeString(), $end->toDateTimeString()];
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        $focusLogs = DB::table('focus_session_logs')
            ->where('user_id', $userId)
            ->whereBetween('started_at', $timestamps)
            ->get();

        $blockLogs = DB::table('app_block_logs')
            ->where('user_id', $userId)
            ->whereBetween('blocked_at', $timestamps)
            ->get();

        $usageLogs = DB::table('app_usage_logs')
            ->where('user_id', $userId)
            ->whereBetween('started_at', $timestamps)
            ->get();

        $challengeLogs = DB::table('challenge_logs')
            ->where('user_id', $userId)
            ->where(function ($query) use ($timestamps) {
                $query->whereBetween('created_at', $timestamps)
                    ->orWhereBetween('completed_at', $timestamps);
            })
            ->get();

        $activityLogs = DB::table('activity_logs')
            ->where('user_id', $userId)
            ->whereBetween('completed_at', $timestamps)
            ->get();

        $goalLogs = DB::table('goal_logs')
            ->where('user_id', $userId)
            ->whereBetween('goal_date', [$startDate, $endDate])
            ->get();

        $emotionLogs = DB::table('emotion_logs')
            ->where('user_id', $userId)
            ->whereBetween('logged_at', $timestamps)
            ->get();

        $groupParticipantLogs = DB::table('group_challenge_participants')
            ->where('user_id', $userId)
            ->where(function ($query) use ($timestamps) {
                $query->whereBetween('responded_at', $timestamps)
                    ->orWhereBetween('completed_at', $timestamps);
            })
            ->get();

        $assignedArticles = DB::table('user_daily_articles')
            ->where('user_id', $userId)
            ->whereBetween('assigned_date', [$startDate, $endDate])
            ->get(['assigned_date']);

        $savedArticles = DB::table('user_articles')
            ->where('user_id', $userId)
            ->whereBetween('created_at', $timestamps)
            ->get(['created_at']);

        $activityHobbies = $this->activityHobbyNames($challengeLogs, $activityLogs);
        $streak = DB::table('streak_logs')->where('user_id', $userId)->first();

        return [
            'range' => $range,
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'timezone' => 'UTC',
            ],
            'focus' => $this->focusReport($focusLogs, $start, $days),
            'time_reclaimed' => $this->timeReclaimedReport($blockLogs, $start, $days),
            'app_blocking' => $this->appBlockingReport($blockLogs, $start, $days),
            'screen_time' => $this->screenTimeReport($usageLogs, $start, $days),
            'challenges' => $this->challengeReport($challengeLogs, $activityHobbies, $start, $days),
            'activities' => $this->activityReport($activityLogs, $activityHobbies, $start, $days),
            'goals' => $this->goalReport($goalLogs),
            'streak' => [
                'current_streak' => $streak ? (int) $streak->current_streak : null,
                'longest_streak' => $streak ? (int) $streak->longest_streak : null,
                'active_days' => $this->activeDays(
                    $focusLogs,
                    $challengeLogs,
                    $activityLogs,
                    $goalLogs,
                    $groupParticipantLogs,
                    $startDate,
                    $endDate,
                ),
            ],
            'mood' => $this->moodReport($emotionLogs),
            'group_challenges' => $this->groupChallengeReport($groupParticipantLogs, $start, $days),
            'articles' => $this->articleReport($assignedArticles, $savedArticles, $start, $days),
        ];
    }

    private function focusReport(Collection $logs, CarbonImmutable $start, int $days): array
    {
        $daily = $this->dailySeries($start, $days, [
            'minutes' => 0,
            'completed_sessions' => 0,
            'incomplete_sessions' => 0,
        ]);

        foreach ($logs as $log) {
            $date = $this->dateOf($log->started_at);
            if (! isset($daily[$date])) {
                continue;
            }

            $daily[$date]['minutes'] += (int) $log->duration_minutes;
            $key = (bool) $log->completed ? 'completed_sessions' : 'incomplete_sessions';
            $daily[$date][$key]++;
        }

        $completed = array_sum(array_column($daily, 'completed_sessions'));
        $incomplete = array_sum(array_column($daily, 'incomplete_sessions'));
        $sessionCount = $completed + $incomplete;

        return [
            'total_minutes' => array_sum(array_column($daily, 'minutes')),
            'completed_sessions' => $completed,
            'incomplete_sessions' => $incomplete,
            'completion_rate_percent' => $sessionCount > 0
                ? round($completed / $sessionCount * 100, 2)
                : null,
            'daily' => array_values($daily),
        ];
    }

    private function timeReclaimedReport(Collection $logs, CarbonImmutable $start, int $days): array
    {
        $daily = $this->dailySeries($start, $days, ['minutes' => 0]);
        $events = [];

        foreach ($logs as $log) {
            // The ingestion service writes one row per app but repeats event-level minutes.
            $key = serialize([$log->blocked_at, $log->event_type, $log->released_at]);
            $events[$key] = [
                'date' => $this->dateOf($log->blocked_at),
                'minutes' => max($events[$key]['minutes'] ?? 0, (int) $log->time_saved_minutes),
            ];
        }

        foreach ($events as $event) {
            if (isset($daily[$event['date']])) {
                $daily[$event['date']]['minutes'] += $event['minutes'];
            }
        }

        return [
            'total_minutes' => array_sum(array_column($daily, 'minutes')),
            'daily' => array_values($daily),
        ];
    }

    private function appBlockingReport(Collection $logs, CarbonImmutable $start, int $days): array
    {
        $daily = $this->dailySeries($start, $days, [
            'attempts' => 0,
            'successful_pivots' => 0,
        ]);
        $topApps = [];
        $attempts = 0;
        $successes = 0;

        foreach ($logs as $log) {
            $date = $this->dateOf($log->blocked_at);
            $attempted = (bool) $log->attempted;
            $successful = (bool) $log->success;

            if ($attempted) {
                $attempts++;
                if (isset($daily[$date])) {
                    $daily[$date]['attempts']++;
                }
                $topApps[$log->app_name] = ($topApps[$log->app_name] ?? 0) + 1;
            }

            if ($successful) {
                $successes++;
                if (isset($daily[$date])) {
                    $daily[$date]['successful_pivots']++;
                }
            }
        }

        uksort($topApps, function (string $left, string $right) use ($topApps): int {
            return ($topApps[$right] <=> $topApps[$left]) ?: strcasecmp($left, $right);
        });

        return [
            'attempts' => $attempts,
            'successful_pivots' => $successes,
            'daily' => array_values($daily),
            'top_apps' => collect($topApps)
                ->take(5)
                ->map(fn (int $count, string $appName) => [
                    'app_name' => $appName,
                    'attempts' => $count,
                ])
                ->values()
                ->all(),
        ];
    }

    private function screenTimeReport(Collection $logs, CarbonImmutable $start, int $days): array
    {
        $daily = $this->dailySeries($start, $days, [
            'minutes' => 0,
            'app_opens' => 0,
        ]);
        $apps = [];

        foreach ($logs as $log) {
            $date = $this->dateOf($log->started_at);
            $minutes = (int) $log->duration_minutes;
            $opens = (int) $log->opened_count;

            if (isset($daily[$date])) {
                $daily[$date]['minutes'] += $minutes;
                $daily[$date]['app_opens'] += $opens;
            }

            $apps[$log->app_name] ??= ['minutes' => 0, 'app_opens' => 0];
            $apps[$log->app_name]['minutes'] += $minutes;
            $apps[$log->app_name]['app_opens'] += $opens;
        }

        uksort($apps, function (string $left, string $right) use ($apps): int {
            return ($apps[$right]['minutes'] <=> $apps[$left]['minutes']) ?: strcasecmp($left, $right);
        });

        return [
            'total_minutes' => array_sum(array_column($daily, 'minutes')),
            'total_app_opens' => array_sum(array_column($daily, 'app_opens')),
            'daily' => array_values($daily),
            'top_apps' => collect($apps)
                ->map(fn (array $totals, string $appName) => [
                    'app_name' => $appName,
                    'minutes' => $totals['minutes'],
                    'app_opens' => $totals['app_opens'],
                ])
                ->values()
                ->all(),
        ];
    }

    private function challengeReport(
        Collection $logs,
        array $activityHobbies,
        CarbonImmutable $start,
        int $days,
    ): array {
        $daily = $this->dailySeries($start, $days, ['accepted' => 0, 'completed' => 0]);
        $byHobby = [];
        $accepted = 0;
        $completed = 0;

        foreach ($logs as $log) {
            $acceptedDate = $this->dateOf($log->created_at);
            $isAccepted = in_array($log->status, self::ACCEPTED_CHALLENGE_STATUSES, true);

            if ($isAccepted && isset($daily[$acceptedDate])) {
                $accepted++;
                $daily[$acceptedDate]['accepted']++;
                $hobby = $activityHobbies[$log->challenge_id] ?? null;
                if ($hobby !== null) {
                    $byHobby[$hobby] ??= ['accepted' => 0, 'completed' => 0];
                    $byHobby[$hobby]['accepted']++;
                }
            }

            if ($log->status !== 'completed') {
                continue;
            }

            $completedDate = $this->dateOf($log->completed_at ?? $log->created_at);
            if (! isset($daily[$completedDate]) || ! isset($daily[$acceptedDate])) {
                continue;
            }

            $completed++;
            $daily[$completedDate]['completed']++;
            $hobby = $activityHobbies[$log->challenge_id] ?? null;
            if ($hobby !== null) {
                $byHobby[$hobby] ??= ['accepted' => 0, 'completed' => 0];
                $byHobby[$hobby]['completed']++;
            }
        }

        ksort($byHobby, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'accepted' => $accepted,
            'completed' => $completed,
            'completion_rate_percent' => $accepted > 0
                ? round($completed / $accepted * 100, 2)
                : null,
            'daily' => array_values($daily),
            'by_hobby' => collect($byHobby)
                ->map(fn (array $counts, string $hobby) => ['hobby' => $hobby] + $counts)
                ->values()
                ->all(),
        ];
    }

    private function activityReport(
        Collection $logs,
        array $activityHobbies,
        CarbonImmutable $start,
        int $days,
    ): array {
        $daily = $this->dailySeries($start, $days, ['completed' => 0, 'incomplete' => 0]);
        $byHobby = [];
        $completed = 0;
        $incomplete = 0;

        foreach ($logs as $log) {
            $date = $this->dateOf($log->completed_at);
            if (! isset($daily[$date])) {
                continue;
            }

            $key = (bool) $log->completed ? 'completed' : 'incomplete';
            $daily[$date][$key]++;
            if ($key === 'completed') {
                $completed++;
            } else {
                $incomplete++;
            }

            $hobby = $activityHobbies[$log->activity_id] ?? null;
            if ($hobby !== null) {
                $byHobby[$hobby] ??= ['completed' => 0, 'incomplete' => 0];
                $byHobby[$hobby][$key]++;
            }
        }

        ksort($byHobby, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'completed' => $completed,
            'incomplete' => $incomplete,
            'daily' => array_values($daily),
            'by_hobby' => collect($byHobby)
                ->map(fn (array $counts, string $hobby) => ['hobby' => $hobby] + $counts)
                ->values()
                ->all(),
        ];
    }

    private function goalReport(Collection $logs): array
    {
        $weeks = [];

        foreach ($logs as $log) {
            $weekStart = CarbonImmutable::parse($log->goal_date, 'UTC')
                ->startOfWeek(CarbonImmutable::MONDAY)
                ->toDateString();
            $weeks[$weekStart] ??= [
                'week_start' => $weekStart,
                'target_minutes' => 0,
                'achieved_minutes' => 0,
                'goals' => 0,
                'completed' => 0,
                'incomplete' => 0,
            ];

            $weeks[$weekStart]['target_minutes'] += (int) $log->target_minutes;
            $weeks[$weekStart]['achieved_minutes'] += (int) $log->achieved_minutes;
            $weeks[$weekStart]['goals']++;
            $weeks[$weekStart][(bool) $log->completed ? 'completed' : 'incomplete']++;
        }

        ksort($weeks);

        return ['weekly' => array_values($weeks)];
    }

    private function moodReport(Collection $logs): array
    {
        $distribution = [];
        $daily = [];

        foreach ($logs as $log) {
            $emotion = (string) $log->emotion;
            $date = $this->dateOf($log->logged_at);
            $distribution[$emotion] = ($distribution[$emotion] ?? 0) + 1;
            $daily[$date] ??= ['date' => $date, 'entries' => 0, 'distribution' => []];
            $daily[$date]['entries']++;
            $daily[$date]['distribution'][$emotion] = ($daily[$date]['distribution'][$emotion] ?? 0) + 1;
        }

        $formatDistribution = static function (array $counts): array {
            uksort($counts, function (string $left, string $right) use ($counts): int {
                return ($counts[$right] <=> $counts[$left]) ?: strcasecmp($left, $right);
            });

            return collect($counts)
                ->map(fn (int $count, string $emotion) => ['emotion' => $emotion, 'count' => $count])
                ->values()
                ->all();
        };

        ksort($daily);
        foreach ($daily as &$day) {
            $day['distribution'] = $formatDistribution($day['distribution']);
        }
        unset($day);

        return [
            'total_entries' => $logs->count(),
            'distribution' => $formatDistribution($distribution),
            'daily' => array_values($daily),
        ];
    }

    private function groupChallengeReport(Collection $logs, CarbonImmutable $start, int $days): array
    {
        $daily = $this->dailySeries($start, $days, ['joined' => 0, 'completed' => 0]);
        $joined = 0;
        $completed = 0;

        foreach ($logs as $log) {
            $joinedDate = $log->responded_at ? $this->dateOf($log->responded_at) : null;
            if (
                in_array($log->invite_status, ['accepted', 'left'], true)
                && $joinedDate !== null
                && isset($daily[$joinedDate])
            ) {
                $joined++;
                $daily[$joinedDate]['joined']++;
            }

            if ($log->completed_at) {
                $completedDate = $this->dateOf($log->completed_at);
                if (isset($daily[$completedDate])) {
                    $completed++;
                    $daily[$completedDate]['completed']++;
                }
            }
        }

        return [
            'joined' => $joined,
            'completed' => $completed,
            'daily' => array_values($daily),
        ];
    }

    private function articleReport(Collection $assigned, Collection $saved, CarbonImmutable $start, int $days): array
    {
        $daily = $this->dailySeries($start, $days, ['assigned' => 0, 'saved' => 0]);

        foreach ($assigned as $article) {
            $date = $this->dateOf($article->assigned_date);
            if (isset($daily[$date])) {
                $daily[$date]['assigned']++;
            }
        }

        foreach ($saved as $article) {
            $date = $this->dateOf($article->created_at);
            if (isset($daily[$date])) {
                $daily[$date]['saved']++;
            }
        }

        return [
            'assigned' => $assigned->count(),
            'saved' => $saved->count(),
            'read_count' => null,
            'read_count_unavailable_reason' => 'Article read events are not recorded; only assignments and saved articles are available.',
            'daily' => array_values($daily),
        ];
    }

    private function activeDays(
        Collection $focusLogs,
        Collection $challengeLogs,
        Collection $activityLogs,
        Collection $goalLogs,
        Collection $groupLogs,
        string $startDate,
        string $endDate,
    ): array {
        $days = [];

        foreach ($focusLogs as $log) {
            if ((bool) $log->completed) {
                $this->addActiveSource($days, $this->dateOf($log->started_at), 'focus_sessions', $startDate, $endDate);
            }
        }

        foreach ($challengeLogs as $log) {
            if ($log->status === 'completed') {
                $this->addActiveSource(
                    $days,
                    $this->dateOf($log->completed_at ?? $log->created_at),
                    'challenges',
                    $startDate,
                    $endDate,
                );
            }
        }

        foreach ($activityLogs as $log) {
            if ((bool) $log->completed && $log->completed_at) {
                $this->addActiveSource($days, $this->dateOf($log->completed_at), 'activities', $startDate, $endDate);
            }
        }

        foreach ($goalLogs as $log) {
            if ((bool) $log->completed) {
                $this->addActiveSource($days, $this->dateOf($log->goal_date), 'goals', $startDate, $endDate);
            }
        }

        foreach ($groupLogs as $log) {
            if ($log->completed_at) {
                $this->addActiveSource(
                    $days,
                    $this->dateOf($log->completed_at),
                    'group_challenges',
                    $startDate,
                    $endDate,
                );
            }
        }

        ksort($days);

        return collect($days)
            ->map(fn (array $sources, string $date) => [
                'date' => $date,
                'completion_sources' => array_values(array_unique($sources)),
            ])
            ->values()
            ->all();
    }

    private function addActiveSource(
        array &$days,
        string $date,
        string $source,
        string $startDate,
        string $endDate,
    ): void {
        if ($date < $startDate || $date > $endDate) {
            return;
        }

        $days[$date] ??= [];
        $days[$date][] = $source;
    }

    private function activityHobbyNames(Collection $challengeLogs, Collection $activityLogs): array
    {
        $activityIds = $challengeLogs->pluck('challenge_id')
            ->merge($activityLogs->pluck('activity_id'))
            ->unique()
            ->values();

        if ($activityIds->isEmpty()) {
            return [];
        }

        return DB::table('activities')
            ->join('hobbies', 'hobbies.id', '=', 'activities.hobby_id')
            ->whereIn('activities.id', $activityIds)
            ->pluck('hobbies.name', 'activities.id')
            ->all();
    }

    private function dailySeries(CarbonImmutable $start, int $days, array $values): array
    {
        $daily = [];

        for ($offset = 0; $offset < $days; $offset++) {
            $date = $start->addDays($offset)->toDateString();
            $daily[$date] = ['date' => $date] + $values;
        }

        return $daily;
    }

    private function dateOf(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->toDateString();
    }
}
