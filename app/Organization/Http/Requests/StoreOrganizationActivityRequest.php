<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\ActivityFormat;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Http\Requests\Concerns\HasOrganizationValidationMessages;
use App\Organization\Services\OrganizationActivityRules;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Create rules shared by organization events and workshops. Only validated fields are saved,
 * so read-only fields in the body are ignored.
 */
abstract class StoreOrganizationActivityRequest extends FormRequest
{
    use HasOrganizationValidationMessages {
        messages as organizationMessages;
    }

    // Authorization is handled by OrganizationPolicy in the controller.
    public function authorize(): bool
    {
        return true;
    }

    /** Rules for the fields only this type has. */
    abstract protected function typeRules(): array;

    protected function enumFields(): array
    {
        return ['format' => ActivityFormat::class];
    }

    public function messages(): array
    {
        return [
            ...$this->organizationMessages(),
            'status.'.Enum::class => 'The status must be one of: draft, published.',
        ];
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'description' => ['required', 'string', 'max:5000'],
            'format' => ['required', Rule::enum(ActivityFormat::class)],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'string', 'max:2048', 'url:https'],
            'starts_at' => ['required', 'date_format:'.OrganizationActivityRules::DATE_FORMATS],
            'ends_at' => ['required', 'date_format:'.OrganizationActivityRules::DATE_FORMATS],
            'status' => ['required', Rule::enum(ActivityStatus::class)->only([ActivityStatus::DRAFT, ActivityStatus::PUBLISHED])],
            ...$this->typeRules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $errors = $validator->errors();
            $format = $this->input('format');
            $date = fn (string $field) => ! $errors->has($field) && is_string($this->input($field))
                ? OrganizationActivityRules::toUtc($this->input($field))
                : null;

            $found = OrganizationActivityRules::errors(
                format: is_string($format) ? ActivityFormat::tryFrom($format) : null,
                location: $this->input('location'),
                meetingUrl: $this->input('meeting_url'),
                startsAt: $date('starts_at'),
                endsAt: $date('ends_at'),
                mustStartInFuture: true,
            );

            foreach ($found as $field => $message) {
                if (! $errors->has($field)) {
                    $errors->add($field, $message);
                }
            }
        });
    }

    /** Validated values with dates converted to UTC. */
    public function attributesToSave(): array
    {
        $data = $this->validated();

        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = OrganizationActivityRules::toUtc($data[$field]);
            }
        }

        return $data;
    }
}
