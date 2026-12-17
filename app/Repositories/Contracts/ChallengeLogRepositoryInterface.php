<?php

namespace App\Repositories\Contracts;

interface ChallengeLogRepositoryInterface
{
    public function getByUser(int $userId);

    public function create(array $data);
}
