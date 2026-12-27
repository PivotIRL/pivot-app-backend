<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\OrganizationRole;
use App\Organization\Http\Requests\Concerns\HasOrganizationValidationMessages;
use App\Organization\Models\Organization;
use App\Organization\Repositories\Contracts\OrganizationDomainRepositoryInterface;
use App\Organization\Support\OrganizationDomainRules;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrganizationInvitationRequest extends FormRequest
{
    use HasOrganizationValidationMessages;

    // Authorization (including which role may be invited) is handled in the controller.
    public function authorize(): bool
    {
        return true;
    }

    protected function enumFields(): array
    {
        return [
            'role' => OrganizationRole::class,
        ];
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['nullable', Rule::enum(OrganizationRole::class)],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:30'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('email')) {
                return;
            }

            $organization = $this->route('organization');
            if (! $organization instanceof Organization) {
                return;
            }

            $verifiedDomains = app(OrganizationDomainRepositoryInterface::class)->listVerifiedFor($organization);
            if ($verifiedDomains->isEmpty()) {
                return;
            }

            $email = (string) $this->input('email', '');
            if (! OrganizationDomainRules::emailMatchesVerifiedDomains($email, $verifiedDomains)) {
                $validator->errors()->add('email', OrganizationDomainRules::mismatchMessage($verifiedDomains));
            }
        });
    }

    public function role(): OrganizationRole
    {
        return $this->enum('role', OrganizationRole::class) ?? OrganizationRole::ORG_MEMBER;
    }

    public function invitationData(): array
    {
        return [
            'email' => $this->string('email')->value(),
            'role' => $this->role(),
            'expires_in_days' => $this->integer('expires_in_days') ?: null,
        ];
    }
}
