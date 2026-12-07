<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationBaseline;
use App\Organization\Services\OrganizationReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationReportController extends Controller
{
    public function __construct(
        protected OrganizationReportService $reports,
    ) {}

    public function summary(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewReports', $organization);

        $range = (string) $request->query('range', '30d');

        return response()->json([
            'data' => $this->reports->summary($organization, $range),
        ]);
    }

    public function storeBaseline(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manageReportingSettings', $organization);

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

        return response()->json(['data' => $baseline], 201);
    }

    public function lockBaseline(Organization $organization, OrganizationBaseline $baseline): JsonResponse
    {
        Gate::authorize('manageReportingSettings', $organization);

        if ($baseline->locked_at === null) {
            $baseline->forceFill(['locked_at' => now()])->save();
        }

        return response()->json(['data' => $baseline->fresh()]);
    }

    public function exportCsv(Request $request, Organization $organization): StreamedResponse
    {
        Gate::authorize('viewReports', $organization);

        $range = (string) $request->query('range', '30d');
        $report = $this->reports->summary($organization, $range);
        $filename = "pivot-report-{$organization->slug}-{$report['range']}.csv";

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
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
            ]);
            foreach ($report['days'] as $day) {
                fputcsv($out, [
                    $day['date'],
                    $day['eligible_members'],
                    $day['active_members'],
                    $day['focus_minutes'],
                    $day['reclaimed_minutes'],
                    $day['monotasking_blocks'],
                    $day['blocked_opens'],
                    $day['context_switches_prevented'],
                    $day['challenges_accepted'],
                    $day['streak_users'],
                    $day['onboarding_completed'],
                    $day['mood_responses'],
                    $day['mood_average'] ?? '',
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
