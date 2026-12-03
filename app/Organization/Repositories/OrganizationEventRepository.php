<?php

namespace App\Organization\Repositories;

use App\Organization\Models\Organization;
use App\Organization\Repositories\Contracts\OrganizationEventRepositoryInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrganizationEventRepository extends OrganizationActivityRepository implements OrganizationEventRepositoryInterface
{
    protected function recordsOf(Organization $organization): HasMany
    {
        return $organization->events();
    }
}
