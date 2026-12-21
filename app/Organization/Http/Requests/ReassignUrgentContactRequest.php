<?php

namespace App\Organization\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReassignUrgentContactRequest extends FormRequest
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
            'urgent_contact_user_id' => ['sometimes', 'nullable', 'integer'],
            'urgent_contact_user_ids' => ['sometimes', 'nullable', 'array'],
            'urgent_contact_user_ids.*' => ['required', 'integer', 'distinct'],
            'urgent_instructions' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
