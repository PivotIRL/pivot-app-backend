<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\ActivityStatus;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * Any subset of the writable fields. Rules that depend on the saved record (ended, status changes,
 * cross-field rules) are checked by the service while the row is locked.
 */
class UpdateOrganizationEventRequest extends StoreOrganizationEventRequest
{
    protected function enumFields(): array
    {
        return [
            ...parent::enumFields(),
            'status' => ActivityStatus::class,
        ];
    }

    public function messages(): array
    {
        // Edit accepts every status, so it lists them all instead of the create-only message.
        return $this->organizationMessages();
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['status'] = ['required', Rule::enum(ActivityStatus::class)];

        return array_map(fn (array $fieldRules) => ['sometimes', ...$fieldRules], $rules);
    }

    public function withValidator(Validator $validator): void
    {
        // Create's cross-field checks only see the submitted values, which is not enough for an edit.
    }
}
