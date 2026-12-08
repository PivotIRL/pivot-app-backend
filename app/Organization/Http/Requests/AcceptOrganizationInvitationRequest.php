<?php

namespace App\Organization\Http\Requests;

use App\Organization\Http\Requests\Concerns\HasOrganizationValidationMessages;
use Illuminate\Foundation\Http\FormRequest;

class AcceptOrganizationInvitationRequest extends FormRequest
{
    use HasOrganizationValidationMessages;

    // Any signed-in user may try; the token or code and the invited email are checked by the service.
    public function authorize(): bool
    {
        return true;
    }

    // The link sends token + code; a typed code is sent alone; pending-invite modal may send invitation_id.
    public function rules(): array
    {
        return [
            'token' => ['required_without_all:code,invitation_id', 'nullable', 'string', 'max:128'],
            'code' => ['required_without_all:token,invitation_id', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{6}$/'],
            'invitation_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function token(): ?string
    {
        return $this->filled('token') ? $this->string('token')->value() : null;
    }

    public function code(): ?string
    {
        return $this->filled('code') ? $this->string('code')->value() : null;
    }

    public function invitationId(): ?int
    {
        return $this->filled('invitation_id') ? $this->integer('invitation_id') : null;
    }
}
