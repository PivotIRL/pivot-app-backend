<?php

namespace App\Repositories\Contracts;

interface FocusSessionLogsRepositoryInterface
{
    public function getByUser(int $userId);

    public function insertBatch(array $records): bool;
}