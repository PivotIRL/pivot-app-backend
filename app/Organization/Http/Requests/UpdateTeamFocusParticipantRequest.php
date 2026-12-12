<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\TeamFocusDndMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamFocusParticipantRequest extends FormRequest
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
            'dnd_mode' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in([
                    TeamFocusDndMode::PENDING->value,
                    TeamFocusDndMode::AUTO_MOBILE->value,
                    TeamFocusDndMode::MANUAL_ACKNOWLEDGED->value,
                ]),
            ],
        ];
    }
}
