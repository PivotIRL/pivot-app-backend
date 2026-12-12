<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\TeamMemberRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddOrganizationTeamMembersRequest extends FormRequest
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
            'members' => ['required', 'array', 'min:1'],
            'members.*.user_id' => ['required', 'integer', 'distinct'],
            'members.*.role' => ['sometimes', 'string', Rule::in(array_column(TeamMemberRole::cases(), 'value'))],
        ];
    }
}
