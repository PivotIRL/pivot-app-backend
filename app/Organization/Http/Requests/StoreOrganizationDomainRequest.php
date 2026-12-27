<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\OrganizationDomainStatus;
use App\Organization\Http\Requests\Concerns\HasOrganizationValidationMessages;
use App\Organization\Support\OrganizationDomainRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrganizationDomainRequest extends FormRequest
{
    use HasOrganizationValidationMessages;

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('domain'))) {
            $this->merge(['domain' => OrganizationDomainRules::normalize($this->input('domain'))]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'domain' => [
                'required',
                'string',
                'max:253',
                'regex:'.OrganizationDomainRules::DOMAIN_REGEX,
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && OrganizationDomainRules::isPersonalDomain($value)) {
                        $fail('Personal email providers cannot be used as an organization domain.');
                    }
                },
                // Pending claims by other organizations do not block; only a verified domain is taken.
                Rule::unique('organization_domains', 'domain')
                    ->where('organization_id', $this->route('organization')?->getKey()),
                Rule::unique('organization_domains', 'domain')
                    ->where('status', OrganizationDomainStatus::VERIFIED->value),
            ],
            'include_subdomains' => ['sometimes', 'boolean'],
        ];
    }
}
