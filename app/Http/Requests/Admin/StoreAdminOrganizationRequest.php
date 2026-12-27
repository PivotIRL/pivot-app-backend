<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\NormalizesOrganizationFormInput;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Http\Requests\StoreOrganizationRequest;
use App\Organization\Services\AdminOrganizationPortalUserService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Admin Dashboard form for creating an organization. Uses the same rules as the Organization API,
 * plus required Corporate Portal contact logins.
 */
class StoreAdminOrganizationRequest extends StoreOrganizationRequest
{
    use NormalizesOrganizationFormInput;

    public function authorize(): bool
    {
        return Gate::allows('manage-organizations');
    }

    protected function shouldNormalizePortalUsers(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $administrativeRoles = array_map(
            static fn (OrganizationRole $role): string => $role->value,
            OrganizationRole::administrativeRoles(),
        );

        return [
            ...parent::rules(),
            'portal_users' => ['required', 'array', 'min:1'],
            'portal_users.*.name' => ['required', 'string', 'max:255'],
            'portal_users.*.email' => ['required', 'string', 'email:rfc', 'max:255', 'distinct:ignore_case'],
            'portal_users.*.role' => ['required', 'string', Rule::in($administrativeRoles)],
            'portal_users.*.password' => ['required', 'string', 'max:72', Password::min(12)->mixedCase()->numbers()->symbols()],
            'portal_users.*.is_disabled' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $portalUsers = app(AdminOrganizationPortalUserService::class);

            foreach ((array) $this->input('portal_users', []) as $index => $row) {
                $email = (string) ($row['email'] ?? '');
                if ($email === '' || $validator->errors()->has("portal_users.{$index}.email")) {
                    continue;
                }

                if ($conflict = $portalUsers->emailConflictMessage($email)) {
                    $validator->errors()->add("portal_users.{$index}.email", $conflict);
                }
            }
        });
    }
}
