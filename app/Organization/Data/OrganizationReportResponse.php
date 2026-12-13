<?php

namespace App\Organization\Data;

use App\Organization\Services\OrganizationReportRules;
use Illuminate\Support\Carbon;

/**
 * Common data envelope for organization report endpoints.
 *
 * @phpstan-type OrganizationReportPayload array{
 *     range: string,
 *     period: array{start: string, end: string},
 *     min_group_size: int,
 *     features: array<string, bool>,
 *     data: array<string, mixed>,
 *     suppression_reasons: array<string, string>
 * }
 */
class OrganizationReportResponse
{
    /**
     * @param  array<string, bool>  $features
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $suppressionReasons
     * @return array{
     *     range: string,
     *     period: array{start: string, end: string},
     *     min_group_size: int,
     *     features: array<string, bool>,
     *     data: array<string, mixed>,
     *     suppression_reasons: array<string, string>
     * }
     */
    public static function make(
        OrganizationReportRules $rules,
        string $range,
        Carbon $startDate,
        Carbon $endDate,
        array $features,
        array $data,
        array $suppressionReasons = [],
    ): array {
        return [
            'range' => $rules->validateRange($range),
            'period' => [
                'start' => $startDate->copy()->utc()->toDateString(),
                'end' => $endDate->copy()->utc()->toDateString(),
            ],
            'min_group_size' => $rules->minimumGroupSize(),
            'features' => $features,
            'data' => $data,
            'suppression_reasons' => $suppressionReasons,
        ];
    }
}
