<?php

namespace App\Repositories;

use App\Models\ChallengeLog;
use App\Repositories\Contracts\ChallengeLogRepositoryInterface;

class ChallengeLogRepository implements ChallengeLogRepositoryInterface
{
    public function getByUser(int $userId)
    {
        return ChallengeLog::where('user_id', $userId)
            ->orderByDesc('created_at')
            ->get();
    }

    public function create(array $data)
    {
        return ChallengeLog::create($data);
    }
}
