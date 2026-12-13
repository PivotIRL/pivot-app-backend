<?php

namespace App\Http\Controllers;

use App\Http\Requests\UserUsageReportRequest;
use App\Services\UserUsageReportService;
use Illuminate\Http\JsonResponse;

class UserUsageReportController extends Controller
{
    public function __invoke(
        UserUsageReportRequest $request,
        UserUsageReportService $reportService
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'data' => $reportService->report(
                (int) $request->user()->getAuthIdentifier(),
                $request->reportRange(),
            ),
        ]);
    }
}
