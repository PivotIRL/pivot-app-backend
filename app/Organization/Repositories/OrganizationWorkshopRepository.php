<?php

namespace App\Organization\Repositories;

use App\Organization\Models\Organization;
use App\Organization\Repositories\Contracts\OrganizationWorkshopRepositoryInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrganizationWorkshopRepository extends OrganizationActivityRepository implements OrganizationWorkshopRepositoryInterface
{
    protected function recordsOf(Organization $organization): HasMany
    {
        return $organization->workshops();
    }
}
