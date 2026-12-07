<?php

namespace App\Organization\Http\Resources;

/** @mixin \App\Organization\Models\OrganizationWorkshop */
class OrganizationWorkshopResource extends OrganizationActivityResource
{
    protected function typeAttributes(): array
    {
        return ['facilitator_name' => $this->facilitator_name];
    }
}
