<?php

namespace App\Organization\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Same field names as the mobile verify-otp. Format errors are rejected here, so they never use up an attempt.
 */
class VerifyOrganizationDashboardOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'otp' => ['required', 'string', 'digits:6'],
        ];
    }
}
