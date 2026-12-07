<?php

namespace App\Organization\Http\Requests;

use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\ActivityTimeframe;
use App\Organization\Http\Requests\Concerns\HasOrganizationValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * List filters for organization events and workshops, which accept the same ones.
 */
class ListOrganizationActivitiesRequest extends FormRequest
{
    use HasOrganizationValidationMessages;

    // Authorization is handled by OrganizationPolicy in the controller.
    public function authorize(): bool
    {
        return true;
    }

    protected function enumFields(): array
    {
        return [
            'status' => ActivityStatus::class,
            'when' => ActivityTimeframe::class,
        ];
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(ActivityStatus::class)],
            'when' => ['nullable', Rule::enum(ActivityTimeframe::class)],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function status(): ?ActivityStatus
    {
        return $this->enum('status', ActivityStatus::class);
    }

    // The "when" parameter. Not named when(), which Laravel uses for conditional calls.
    public function timeframe(): ?ActivityTimeframe
    {
        return $this->enum('when', ActivityTimeframe::class);
    }

    public function search(): ?string
    {
        return $this->validated('search');
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 25);
    }
}
