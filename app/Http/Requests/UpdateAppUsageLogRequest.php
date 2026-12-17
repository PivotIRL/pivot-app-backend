<?php

namespace App\Http\Requests;

use App\Models\AppUsageLogs;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateAppUsageLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user) {
            return false;
        }

        $appUsageLog = $this->route('app_usage_log');
        if ($appUsageLog instanceof AppUsageLogs) {
            AppUsageLogs::query()
                ->where('user_id', $user->id)
                ->findOrFail($appUsageLog->getKey());
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'app_name' => ['sometimes', 'string', 'max:255'],
            'package_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ended_at' => ['sometimes', 'date'],
            'duration_minutes' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->hasAny(['app_name', 'package_name', 'ended_at', 'duration_minutes'])) {
                $validator->errors()->add('duration_minutes', 'At least one update field must be provided.');
            }
        });
    }
}
