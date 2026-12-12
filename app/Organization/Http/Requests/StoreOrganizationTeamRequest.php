<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\TeamMemberRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrganizationTeamRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'members' => ['sometimes', 'array'],
            'members.*.user_id' => ['required_with:members', 'integer', 'distinct'],
            'members.*.role' => ['sometimes', 'string', Rule::in(array_column(TeamMemberRole::cases(), 'value'))],
        ];
    }
}
