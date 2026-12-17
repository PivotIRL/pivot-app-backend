<?php

namespace App\Repositories;

use App\Models\FocusSessionLogs;
use App\Repositories\Contracts\FocusSessionLogsRepositoryInterface;

class FocusSessionLogsRepository implements FocusSessionLogsRepositoryInterface
{
    public function getByUser(int $userId)
    {
        return FocusSessionLogs::where('user_id', $userId)
            ->orderByDesc('started_at')
            ->get();
    }

    public function insertBatch(array $records): bool
    {
        return FocusSessionLogs::insert($records);
    }
}