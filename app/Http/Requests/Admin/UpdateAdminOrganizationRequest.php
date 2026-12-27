<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\NormalizesOrganizationFormInput;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Http\Requests\UpdateOrganizationRequest;
use App\Organization\Models\Organization;
use App\Organization\Services\AdminOrganizationPortalUserService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Admin Dashboard form for editing an organization. Uses the same rules as the Organization API,
 * plus optional Corporate Portal contact login management.
 */
class UpdateAdminOrganizationRequest extends UpdateOrganizationRequest
{
    use NormalizesOrganizationFormInput;

    public function authorize(): bool
    {
        return Gate::allows('manage-organizations');
    }

    protected function shouldNormalizePortalUsers(): bool
    {
        return $this->has('portal_users') || $this->boolean('portal_users_submitted');
    }

    public function rules(): array
    {
        $administrativeRoles = array_map(
            static fn (OrganizationRole $role): string => $role->value,
            OrganizationRole::administrativeRoles(),
        );

        return [
            ...parent::rules(),
            'portal_users_submitted' => ['sometimes', 'boolean'],
            'portal_users' => ['sometimes', 'array'],
            'portal_users.*.user_id' => ['nullable', 'integer'],
            'portal_users.*.name' => ['required', 'string', 'max:255'],
            'portal_users.*.email' => ['required', 'string', 'email:rfc', 'max:255', 'distinct:ignore_case'],
            'portal_users.*.role' => ['required', 'string', Rule::in($administrativeRoles)],
            'portal_users.*.password' => ['nullable', 'string', 'max:72', Password::min(12)->mixedCase()->numbers()->symbols()],
            'portal_users.*.is_disabled' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator): void {
            if (! $this->shouldNormalizePortalUsers()) {
                return;
            }

            $organization = $this->route('organization');
            if (! $organization instanceof Organization) {
                return;
            }

            $portalUsers = app(AdminOrganizationPortalUserService::class);
            $activeUserIds = $portalUsers->activeUserIdsFor($organization);
            $seenUserIds = [];

            foreach ((array) $this->input('portal_users', []) as $index => $row) {
                $userId = isset($row['user_id']) && $row['user_id'] !== '' ? (int) $row['user_id'] : null;

                if ($userId !== null) {
                    if (! in_array($userId, $activeUserIds, true)) {
                        $validator->errors()->add("portal_users.{$index}.user_id", 'This portal user does not belong to this organization.');
                        continue;
                    }

                    if (in_array($userId, $seenUserIds, true)) {
                        $validator->errors()->add("portal_users.{$index}.user_id", 'Duplicate portal user entry.');
                        continue;
                    }

                    $seenUserIds[] = $userId;
                } elseif (empty($row['password']) && ! $validator->errors()->has("portal_users.{$index}.password")) {
                    $validator->errors()->add("portal_users.{$index}.password", 'A password is required for each new Corporate Portal user.');
                }

                $email = (string) ($row['email'] ?? '');
                if ($email === '' || $validator->errors()->has("portal_users.{$index}.email")) {
                    continue;
                }

                if ($conflict = $portalUsers->emailConflictMessage($email, $organization, $userId)) {
                    $validator->errors()->add("portal_users.{$index}.email", $conflict);
                }
            }
        });
    }

    protected function existingVolumeBands(): ?array
    {
        $organization = $this->route('organization');

        return $organization instanceof Organization
            ? ($organization->pricing_config['volume_bands'] ?? null)
            : null;
    }
}
