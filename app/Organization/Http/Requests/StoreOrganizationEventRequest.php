<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\EventCategory;
use Illuminate\Validation\Rule;

class StoreOrganizationEventRequest extends StoreOrganizationActivityRequest
{
    protected function enumFields(): array
    {
        return [
            ...parent::enumFields(),
            'category' => EventCategory::class,
        ];
    }

    protected function typeRules(): array
    {
        return [
            'category' => ['required', Rule::enum(EventCategory::class)],
            'capacity' => ['nullable', 'integer', 'between:1,10000'],
        ];
    }
}
