<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UserUsageReportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'range' => ['sometimes', 'required', 'string', 'in:7d,30d'],
            'user_id' => ['prohibited'],
        ];
    }

    public function reportRange(): string
    {
        return $this->validated('range') ?? '7d';
    }
}
