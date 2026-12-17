<?php

namespace App\Organization\Services;

use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class OrganizationReportRules
{
    private const RANGE_DAYS = [
        '7d' => 7,
        '30d' => 30,
        '90d' => 90,
        '12m' => 365,
    ];

    private const MIN_GROUP_SIZE = 20;

    private const PREMIUM_FEATURES = [
        'baseline_reports',
        'wellbeing_reports',
        'work_challenges',
    ];

    public function validateRange(string $range): string
    {
        if (! array_key_exists($range, self::RANGE_DAYS)) {
            throw ValidationException::withMessages([
                'range' => ['The selected report range is invalid. Supported values are 7d, 30d, 90d, and 12m.'],
            ]);
        }

        return $range;
    }

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    public function dateWindow(string $range, ?Carbon $asOf = null): array
    {
        $range = $this->validateRange($range);
        $end = ($asOf ?? now())->copy()->utc()->endOfDay();
        $start = $end->copy()->startOfDay()->subDays(self::RANGE_DAYS[$range] - 1);

        return ['start' => $start, 'end' => $end];
    }

    public function minimumGroupSize(): int
    {
        return self::MIN_GROUP_SIZE;
    }

    public function meetsMinimumGroupSize(int $distinctParticipants): bool
    {
        return $distinctParticipants >= self::MIN_GROUP_SIZE;
    }

    /**
     * @return array{value: mixed, suppression_reason: ?string}
     */
    public function behavioralValue(
        mixed $value,
        int $distinctParticipants,
        string $metric,
        string $period,
    ): array {
        if ($this->meetsMinimumGroupSize($distinctParticipants)) {
            return ['value' => $value, 'suppression_reason' => null];
        }

        return [
            'value' => null,
            'suppression_reason' => 'Fewer than '.self::MIN_GROUP_SIZE." distinct members contributed to {$metric} {$period}.",
        ];
    }

    /**
     * @return array{value: mixed, suppression_reason: ?string}
     */
    public function populationValue(mixed $value, int $distinctParticipants, string $period): array
    {
        if ($this->meetsMinimumGroupSize($distinctParticipants)) {
            return ['value' => $value, 'suppression_reason' => null];
        }

        return [
            'value' => null,
            'suppression_reason' => 'Fewer than '.self::MIN_GROUP_SIZE." distinct members were eligible {$period}.",
        ];
    }

    public function featureAvailable(Organization $organization, string $feature): bool
    {
        if (in_array($feature, self::PREMIUM_FEATURES, true)) {
            return in_array($organization->package_code, [Package::PREMIUM, Package::CUSTOM], true);
        }

        return false;
    }

    /**
     * Existing summary flags, kept separate from future endpoint-specific features.
     *
     * @return array<string, bool>
     */
    public function summaryFeatures(Organization $organization): array
    {
        return [
            'baseline_reports' => $this->featureAvailable($organization, 'baseline_reports'),
            'mood_trends' => false,
            'wellbeing_reports' => $this->featureAvailable($organization, 'wellbeing_reports'),
            'work_challenges' => $this->featureAvailable($organization, 'work_challenges'),
        ];
    }
}
