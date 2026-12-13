<?php

namespace App\Repositories;

use App\Models\EmotionLogs;
use App\Repositories\Contracts\EmotionLogsRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EmotionLogsRepository implements EmotionLogsRepositoryInterface
{
    public function create(array $data)
    {
        return EmotionLogs::create($data);
    }

    public function insertBatch(array $records): bool
    {
        return DB::transaction(function () use ($records) {
            return EmotionLogs::insert($records);
        });
    }

    public function getEmotionCounts(): Collection
    {
        return EmotionLogs::query()
            ->selectRaw('emotion, COUNT(*) as count')
            ->groupBy('emotion')
            ->orderByDesc('count')
            ->pluck('count', 'emotion')
            ->map(fn($count) => (int) $count);
    }

    public function getEmotionCountsForUser(int $userId): Collection
    {
        return EmotionLogs::query()
            ->where('user_id', $userId)
            ->selectRaw('emotion, COUNT(*) as count')
            ->groupBy('emotion')
            ->orderByDesc('count')
            ->pluck('count', 'emotion')
            ->map(fn($count) => (int) $count);
    }
}
