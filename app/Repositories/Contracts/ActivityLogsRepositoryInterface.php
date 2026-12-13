<?php

namespace App\Repositories\Contracts;

interface ActivityLogsRepositoryInterface
{
    public function getByUser(int $userId);

    public function insertBatch(array $records): bool;
}