<?php

namespace App\Services;

use App\Models\UserProfile;
use App\Repositories\Contracts\UserProfileRepositoryInterface;

class ProfileService
{
    public function __construct(
        protected UserProfileRepositoryInterface $repository
    ) {}

   public function store(array $data): UserProfile
    {
        return $this->repository->create($data);
    }

    public function listForUser(int $userId)
    {
        return $this->repository->allForUser($userId);
    }

    public function getByUserId(int $userId): UserProfile
    {
        return $this->repository->findByUserId($userId);
    }

    public function update(UserProfile $profile, array $data): UserProfile
    {
        return $this->repository->update($profile, $data);
    }

    public function delete(UserProfile $profile): void
    {
        $this->repository->delete($profile);
    }
}
