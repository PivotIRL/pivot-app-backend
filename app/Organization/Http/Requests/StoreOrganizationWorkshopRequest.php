<?php

namespace App\Organization\Http\Requests;

class StoreOrganizationWorkshopRequest extends StoreOrganizationActivityRequest
{
    protected function typeRules(): array
    {
        return [
            'facilitator_name' => ['required', 'string', 'max:120'],
            // Unlike events, a workshop is a small group, so a capacity is required.
            'capacity' => ['required', 'integer', 'between:1,10000'],
        ];
    }
}
