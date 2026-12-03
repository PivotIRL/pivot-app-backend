<?php

namespace App\Organization\Http\Requests;

/**
 * Same email and password rules as the link-based reset, with the emailed 6-digit code in place of the token.
 * Format errors are rejected here, before the code is looked at, so they never use up an attempt.
 */
class ConfirmOrganizationDashboardResetCodeRequest extends ResetOrganizationDashboardPasswordRequest
{
    public function rules(): array
    {
        $rules = parent::rules();

        unset($rules['token']);

        return [
            ...$rules,
            'code' => ['required', 'string', 'digits:6'],
        ];
    }
}
