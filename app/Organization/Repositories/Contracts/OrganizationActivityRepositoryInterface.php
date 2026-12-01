<?php

namespace App\Organization\Repositories\Contracts;

use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\ActivityTimeframe;
use App\Organization\Models\Organization;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

/**
 * Queries shared by organization events and workshops.
 */
interface OrganizationActivityRepositoryInterface
{
    public function paginateFor(
        Organization $organization,
        ?ActivityStatus $status,
        ?ActivityTimeframe $when,
        ?string $search,
        int $perPage,
    ): LengthAwarePaginator;

    public function create(Organization $organization, array $data): Model;

    /** Reloads the record and locks its row until the transaction ends. */
    public function lock(Model $record): Model;

    public function save(Model $record): void;

    public function delete(Model $record): void;
}
