<?php

namespace App\Repositories\Contracts;

interface StreakLogsRepositoryInterface
{
    public function getByUser(int $userId);

    public function updateOrCreateStreak(int $userId, array $data);
}