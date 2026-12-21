<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationBaseline;
use App\Organization\Services\OrganizationAccessService;
use App\Organization\Services\OrganizationReportRules;
use App\Organization\Services\OrganizationReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationReportController extends Controller
{
    public function __construct(
        protected OrganizationReportService $reports,
        protected OrganizationReportRules $rules,
    ) {}

    public function summary(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewReports', $organization);

        $range = (string) $request->query('range', '30d');

        return response()->json([
            'data' => $this->reports->summary($organization, $range),
        ]);
    }

    public function engagement(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewReports', $organization);

        $range = (string) $request->query('range', '30d');

        return response()->json([
            'data' => $this->reports->engagement($organization, $range),
        ]);
    }

    public function productivity(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewReports', $organization);

        $range = (string) $request->query('range', '30d');

        return response()->json([
            'data' => $this->reports->productivity($organization, $range),
        ]);
    }

    public function challenges(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewReports', $organization);

        $range = (string) $request->query('range', '30d');

        return response()->json([
            'data' => $this->reports->challenges($organization, $range),
        ]);
    }

    public function wellbeing(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewReports', $organization);

        $range = (string) $request->query('range', '30d');

        return response()->json([
            'data' => $this->reports->wellbeing($organization, $range),
        ]);
    }

    public function baseline(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewReports', $organization);

        if (! $this->rules->featureAvailable($organization, 'baseline_reports')) {
            abort(403, 'The baseline report requires a Premium or Custom package.');
        }

        $range = (string) $request->query('range', '30d');

        return response()->json([
            'data' => $this->reports->baselineReport($organization, $range),
        ]);
    }

    public function storeBaseline(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manageReportingSettings', $organization);

        if (! $this->rules->featureAvailable($organization, 'baseline_reports')) {
            abort(403, 'Baseline operations require a Premium or Custom package.');
        }

        $data = $request->validate([
            'baseline_start' => ['required', 'date'],
            'baseline_end' => ['required', 'date', 'after_or_equal:baseline_start'],
            'active_users' => ['required', 'integer', 'min:0'],
            'avg_focus_minutes' => ['required', 'numeric', 'min:0'],
            'avg_access_attempts' => ['required', 'numeric', 'min:0'],
            'avg_reclaimed_minutes' => ['required', 'numeric', 'min:0'],
            'avg_mood_score' => ['nullable', 'numeric', 'between:1,5'],
            'source' => ['nullable', 'string', 'max:60'],
            'lock_now' => ['sometimes', 'boolean'],
        ]);

        $baseline = $organization->baselines()->create([
            'baseline_start' => $data['baseline_start'],
            'baseline_end' => $data['baseline_end'],
            'active_users' => $data['active_users'],
            'avg_focus_minutes' => $data['avg_focus_minutes'],
            'avg_access_attempts' => $data['avg_access_attempts'],
            'avg_reclaimed_minutes' => $data['avg_reclaimed_minutes'],
            'avg_mood_score' => $data['avg_mood_score'] ?? null,
            'source' => $data['source'] ?? 'admin_import',
            'locked_at' => ! empty($data['lock_now']) ? now() : null,
        ]);

        return response()->json(['data' => $this->reports->baselineResponseData($baseline)], 201);
    }

    public function lockBaseline(Organization $organization, OrganizationBaseline $baseline): JsonResponse
    {
        Gate::authorize('manageReportingSettings', $organization);

        if (! $this->rules->featureAvailable($organization, 'baseline_reports')) {
            abort(403, 'Baseline operations require a Premium or Custom package.');
        }

        if ($baseline->locked_at === null) {
            $baseline->forceFill(['locked_at' => now()])->save();
        }

        return response()->json(['data' => $this->reports->baselineResponseData($baseline->fresh())]);
    }

    public function exportCsv(Request $request, Organization $organization): StreamedResponse
    {
        Gate::authorize('viewReports', $organization);

        // Members may read the reports but not download them.
        if (app(OrganizationAccessService::class)->hasMemberAccessOnly($request->user(), $organization)) {
            abort(403, 'Exporting reports requires an administrative role.');
        }

        $range = (string) $request->query('range', '30d');
        $report = $this->reports->summary($organization, $range);
        $filename = "pivot-report-{$organization->slug}-{$report['range']}.csv";

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            $headers = [
                'date',
                'eligible_members',
                'active_members',
                'focus_minutes',
                'reclaimed_minutes',
                'monotasking_blocks',
                'blocked_opens',
                'context_switches_prevented',
                'challenges_accepted',
                'streak_users',
                'onboarding_completed',
                'mood_responses',
                'mood_average',
                'mood_distribution',
                'challenges_completed',
                'challenge_participants',
                'blocking_members',
                'goals_total',
                'goals_completed',
                'goal_completion_rate',
                'screen_time_minutes',
                'group_sessions',
                'group_participants',
                'articles_assigned',
                'articles_saved',
                'weekly_active_members',
                'weekly_distinct_participants',
                'seat_limit',
                'seats_used',
                'seats_available',
                'pending_invitations',
                'suppression_reasons',
                'record_type',
            ];
            fputcsv($out, $headers);

            $emptyRow = array_fill_keys($headers, '');
            if ($report['days'] === []) {
                $emptyRow['seat_limit'] = $report['summary']['seat_limit'];
                $emptyRow['seats_used'] = $report['summary']['seats_used'];
                $emptyRow['seats_available'] = $report['summary']['seats_available'];
                $emptyRow['pending_invitations'] = $report['summary']['pending_invitations'];
                $emptyRow['suppression_reasons'] = json_encode(
                    $report['summary']['suppression_reasons'] + ['report' => 'No daily metric data is available for this range.'],
                    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                );
                $emptyRow['record_type'] = 'summary';
                fputcsv($out, array_values($emptyRow));
            }
            foreach ($report['days'] as $day) {
                $row = $emptyRow;
                foreach ([
                    'date',
                    'eligible_members',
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
                    'streak_users',
                    'onboarding_completed',
                    'mood_responses',
                    'mood_average',
                    'goals_total',
                    'goals_completed',
                    'goal_completion_rate',
                    'screen_time_minutes',
                    'group_sessions',
                    'group_participants',
                    'articles_assigned',
                    'articles_saved',
                ] as $field) {
                    if (array_key_exists($field, $day)) {
                        $row[$field] = $day[$field] ?? '';
                    }
                }
                $row['mood_distribution'] = $day['mood_distribution'] === null
                    ? ''
                    : json_encode($day['mood_distribution'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $row['seat_limit'] = $report['summary']['seat_limit'];
                $row['seats_used'] = $report['summary']['seats_used'];
                $row['seats_available'] = $report['summary']['seats_available'];
                $row['pending_invitations'] = $report['summary']['pending_invitations'];
                $row['suppression_reasons'] = json_encode($day['suppression_reasons'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $row['record_type'] = 'daily';
                fputcsv($out, array_values($row));
            }

            foreach ($report['weekly']['active_members'] ?? [] as $week) {
                $row = $emptyRow;
                $row['date'] = $week['week_start'];
                $row['weekly_active_members'] = $week['active_members'] ?? '';
                $row['weekly_distinct_participants'] = $week['distinct_participants'] ?? '';
                $row['seat_limit'] = $report['summary']['seat_limit'];
                $row['seats_used'] = $report['summary']['seats_used'];
                $row['seats_available'] = $report['summary']['seats_available'];
                $row['pending_invitations'] = $report['summary']['pending_invitations'];
                $row['suppression_reasons'] = json_encode($week['suppression_reasons'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $row['record_type'] = 'weekly';
                fputcsv($out, array_values($row));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
