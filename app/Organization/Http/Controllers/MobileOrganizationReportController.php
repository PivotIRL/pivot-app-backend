<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Models\Organization;
use App\Organization\Services\ActiveOrganizationResolver;
use App\Organization\Services\OrganizationReportRules;
use App\Organization\Services\OrganizationReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Read-only mobile access to the organization reports.
 *
 * The organization is never taken from the client: it is the authenticated user's own active
 * membership. Every payload comes from the same OrganizationReportService methods the dashboard
 * uses, so the response structures are identical. No export or baseline-writing route exists here.
 */
class MobileOrganizationReportController extends Controller
{
    public function __construct(
        protected OrganizationReportService $reports,
        protected OrganizationReportRules $rules,
        protected ActiveOrganizationResolver $activeOrganizations,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $organization = $this->authorizedOrganization($request);

        return response()->json(['data' => $this->reports->summary($organization, $this->range($request))]);
    }

    public function engagement(Request $request): JsonResponse
    {
        $organization = $this->authorizedOrganization($request);

        return response()->json(['data' => $this->reports->engagement($organization, $this->range($request))]);
    }

    public function productivity(Request $request): JsonResponse
    {
        $organization = $this->authorizedOrganization($request);

        return response()->json(['data' => $this->reports->productivity($organization, $this->range($request))]);
    }

    public function challenges(Request $request): JsonResponse
    {
        $organization = $this->authorizedOrganization($request);

        return response()->json(['data' => $this->reports->challenges($organization, $this->range($request))]);
    }

    public function wellbeing(Request $request): JsonResponse
    {
        $organization = $this->authorizedOrganization($request);

        return response()->json(['data' => $this->reports->wellbeing($organization, $this->range($request))]);
    }

    public function baseline(Request $request): JsonResponse
    {
        $organization = $this->authorizedOrganization($request);

        if (! $this->rules->featureAvailable($organization, 'baseline_reports')) {
            abort(403, 'The baseline report requires a Premium or Custom package.');
        }

        return response()->json(['data' => $this->reports->baselineReport($organization, $this->range($request))]);
    }

    private function authorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        $organization = $this->activeOrganizations->forUser((int) $user->id);

        if (! $organization) {
            throw new AccessDeniedHttpException('An active organization membership is required.');
        }

        Gate::forUser($user)->authorize('viewReports', $organization);

        return $organization;
    }

    /**
     * An absent range defaults to 30d. A non-string value (for example range[]=7d) becomes an
     * empty string so the shared rules reject it with the usual 422.
     */
    private function range(Request $request): string
    {
        $range = $request->query('range', '30d');

        return is_string($range) ? $range : '';
    }
}
