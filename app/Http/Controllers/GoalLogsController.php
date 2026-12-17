<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGoalLogsRequest;
use App\Services\AppLogs\GoalLogsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoalLogsController extends Controller
{
    public function __construct(
        protected GoalLogsService $goalLogsService
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $logs = $this->goalLogsService->getUserLogs($request->user()->id);

            return response()->json([
                'success' => true,
                'data' => $logs,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve goal logs.',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    public function store(StoreGoalLogsRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $this->goalLogsService->storeBatch(
                $request->user()->id,
                $validated['events']
            );

            return response()->json([
                'success' => true,
                'message' => 'Goal logs stored successfully.',
            ], 201);

        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create Goal log.',
                'error' => $th->getMessage()
            ], 500);
        }
    }
}