<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\NormalizesOrganizationFormInput;
use App\Organization\Enums\OrganizationDomainStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Http\Requests\StoreOrganizationRequest;
use App\Organization\Models\OrganizationDomain;
use App\Organization\Services\AdminOrganizationPortalUserService;
use App\Organization\Support\OrganizationDomainRules;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Admin Dashboard form for creating an organization. Uses the same rules as the Organization API,
 * plus required Corporate Portal contact logins and optional initial domains.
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
            'initial_domains' => ['nullable', 'string', 'max:2000'],
            'initial_domains_include_subdomains' => ['sometimes', 'boolean'],
            'initial_domains_verify' => ['sometimes', 'boolean'],
            'portal_users' => ['required', 'array', 'min:1'],
            'portal_users.*.name' => ['required', 'string', 'max:255'],
            'portal_users.*.email' => ['required', 'string', 'email:rfc', 'max:255', 'distinct:ignore_case'],
            'portal_users.*.role' => ['required', 'string', Rule::in($administrativeRoles)],
            'portal_users.*.password' => ['required', 'string', 'max:72', Password::min(12)->mixedCase()->numbers()->symbols()],
            'portal_users.*.is_disabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Parsed, normalized, deduplicated list of optional initial domains entered on the Create form.
     *
     * @return list<string>
     */
    public function parsedInitialDomains(): array
    {
        $raw = (string) $this->input('initial_domains', '');
        if (trim($raw) === '') {
            return [];
        }

        $parts = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map(
            static fn (string $part): string => OrganizationDomainRules::normalize($part),
            $parts,
        )));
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

            foreach ($this->parsedInitialDomains() as $domain) {
                if (! OrganizationDomainRules::isValidFormat($domain)) {
                    $validator->errors()->add('initial_domains', "Invalid domain format: \"{$domain}\". Enter hostnames like digitrends.pk or digitrends.co.");
                    break;
                }

                if (OrganizationDomainRules::isPersonalDomain($domain)) {
                    $validator->errors()->add('initial_domains', "Personal email providers cannot be added as an organization domain (\"{$domain}\").");
                    break;
                }

                $verifiedElsewhere = OrganizationDomain::query()
                    ->where('domain', $domain)
                    ->where('status', OrganizationDomainStatus::VERIFIED)
                    ->exists();

                if ($verifiedElsewhere) {
                    $validator->errors()->add('initial_domains', "The domain \"{$domain}\" is already verified by another organization.");
                    break;
                }
            }
        });
    }
}
