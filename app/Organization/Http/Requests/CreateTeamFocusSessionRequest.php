<?php

namespace App\Organization\Http\Requests;

use App\Organization\Services\OrganizationTeamFocusService;
use Illuminate\Foundation\Http\FormRequest;

class CreateTeamFocusSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:120'],
            'focus_duration_minutes' => ['sometimes', 'integer', 'min:5', 'max:180'],
            'activity_duration_minutes' => [
                'sometimes',
                'integer',
                'min:'.OrganizationTeamFocusService::MIN_ACTIVITY_DURATION_MINUTES,
                'max:'.OrganizationTeamFocusService::MAX_ACTIVITY_DURATION_MINUTES,
            ],
            'activity_id' => ['required', 'integer', 'exists:activities,id'],
            'urgent_contact_user_id' => ['required_without:urgent_contact_user_ids', 'nullable', 'integer'],
            'urgent_contact_user_ids' => ['required_without:urgent_contact_user_id', 'array', 'min:1'],
            'urgent_contact_user_ids.*' => ['required', 'integer', 'distinct'],
            'urgent_instructions' => ['nullable', 'string', 'max:1000'],
            'participant_user_ids' => ['required', 'array', 'min:1'],
            'participant_user_ids.*' => ['required', 'integer', 'distinct'],
        ];
    }
}
