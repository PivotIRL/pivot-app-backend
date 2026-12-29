<?php

namespace App\Organization\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Used for both first-time setup and password reset. Exactly one of these is the authorization: the
 * reset_token from verify-otp, the emailed 6-digit code, or the emailed link token. Format errors are
 * rejected here, so they never use up a code attempt.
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
            'reset_token' => ['nullable', 'required_without_all:code,token', 'string', 'max:255'],
            'token' => ['nullable', 'required_without_all:code,reset_token', 'prohibits:code,reset_token', 'string', 'max:255'],
            'code' => ['nullable', 'required_without_all:token,reset_token', 'prohibits:reset_token', 'string', 'digits:6'],
            'password' => ['required', 'string', 'max:72', 'confirmed', Password::min(12)->mixedCase()->numbers()->symbols()],
        ];
    }
}
