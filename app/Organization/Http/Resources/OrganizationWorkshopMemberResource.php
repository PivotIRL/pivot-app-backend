<?php

namespace App\Organization\Http\Resources;

use Illuminate\Http\Request;

/**
 * A workshop as a member (read-only dashboard access) sees it: the same fields without created_by.
 *
 * @mixin \App\Organization\Models\OrganizationWorkshop
 */
class OrganizationWorkshopMemberResource extends OrganizationWorkshopResource
{
    public function toArray(Request $request): array
    {
        $attributes = parent::toArray($request);

        unset($attributes['created_by']);

        return $attributes;
    }
}
