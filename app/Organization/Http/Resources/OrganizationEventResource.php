<?php

namespace App\Organization\Http\Resources;

/** @mixin \App\Organization\Models\OrganizationEvent */
class OrganizationEventResource extends OrganizationActivityResource
{
    protected function typeAttributes(): array
    {
        return ['category' => $this->category->value];
    }
}
