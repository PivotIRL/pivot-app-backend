<?php

namespace App\Organization\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Used for both first-time setup and password reset. Exactly one of the emailed link token and the emailed
 * 6-digit code is the authorization. Format errors are rejected here, so they never use up a code attempt.
 */
class ResetOrganizationDashboardPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['nullable', 'required_without:code', 'prohibits:code', 'string', 'max:255'],
            'code' => ['nullable', 'required_without:token', 'string', 'digits:6'],
            'password' => ['required', 'string', 'max:72', 'confirmed', Password::min(12)->mixedCase()->numbers()->symbols()],
        ];
    }
}
