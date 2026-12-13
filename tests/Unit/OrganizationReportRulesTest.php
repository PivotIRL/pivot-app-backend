<?php

namespace Tests\Unit;

use App\Organization\Data\OrganizationReportResponse;
use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Services\OrganizationReportRules;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrganizationReportRulesTest extends TestCase
{
    public function test_supported_ranges_resolve_to_the_shared_utc_date_windows(): void
    {
        $rules = new OrganizationReportRules;
        $asOf = Carbon::parse('2026-04-15 14:31:22', 'UTC');
        $expectedStarts = [
            '7d' => '2026-04-09',
            '30d' => '2026-03-17',
            '90d' => '2026-01-16',
            '12m' => '2025-04-16',
        ];

        foreach ($expectedStarts as $range => $expectedStart) {
            $window = $rules->dateWindow($range, $asOf);

            $this->assertSame($expectedStart, $window['start']->toDateString(), $range);
            $this->assertSame('2026-04-15', $window['end']->toDateString(), $range);
            $this->assertSame('00:00:00', $window['start']->format('H:i:s'), $range);
            $this->assertSame('23:59:59', $window['end']->format('H:i:s'), $range);
            $this->assertSame('UTC', $window['start']->timezoneName, $range);
        }
    }

    public function test_invalid_range_is_rejected_with_a_validation_error(): void
    {
        $this->expectException(ValidationException::class);

        (new OrganizationReportRules)->validateRange('14d');
    }

    public function test_behavioral_values_are_suppressed_below_twenty_and_visible_at_twenty(): void
    {
        $rules = new OrganizationReportRules;

        $suppressed = $rules->behavioralValue(123, 19, 'focus_minutes', 'in the selected range');
        $visible = $rules->behavioralValue(123, 20, 'focus_minutes', 'in the selected range');

        $this->assertSame(20, $rules->minimumGroupSize());
        $this->assertFalse($rules->meetsMinimumGroupSize(19));
        $this->assertTrue($rules->meetsMinimumGroupSize(20));
        $this->assertNull($suppressed['value']);
        $this->assertSame(
            'Fewer than 20 distinct members contributed to focus_minutes in the selected range.',
            $suppressed['suppression_reason'],
        );
        $this->assertSame(123, $visible['value']);
        $this->assertNull($visible['suppression_reason']);
    }

    public function test_population_suppression_is_distinct_from_behavioral_metrics(): void
    {
        $rules = new OrganizationReportRules;

        $population = $rules->populationValue(19, 19, 'in the selected range');

        $this->assertNull($population['value']);
        $this->assertSame(
            'Fewer than 20 distinct members were eligible in the selected range.',
            $population['suppression_reason'],
        );

    }

    public function test_package_features_are_centralized_for_standard_premium_and_custom_packages(): void
    {
        $rules = new OrganizationReportRules;
        $standard = new Organization;
        $standard->package_code = Package::STANDARD;
        $premium = new Organization;
        $premium->package_code = Package::PREMIUM;
        $custom = new Organization;
        $custom->package_code = Package::CUSTOM;

        foreach (['baseline_reports', 'wellbeing_reports', 'work_challenges'] as $feature) {
            $this->assertFalse($rules->featureAvailable($standard, $feature), $feature);
            $this->assertTrue($rules->featureAvailable($premium, $feature), $feature);
            $this->assertTrue($rules->featureAvailable($custom, $feature), $feature);
        }
        $this->assertFalse($rules->featureAvailable($premium, 'unknown_feature'));
        $this->assertSame([
            'baseline_reports' => false,
            'mood_trends' => false,
            'wellbeing_reports' => false,
            'work_challenges' => false,
        ], $rules->summaryFeatures($standard));
        $this->assertSame([
            'baseline_reports' => true,
            'mood_trends' => false,
            'wellbeing_reports' => true,
            'work_challenges' => true,
        ], $rules->summaryFeatures($premium));
    }

    public function test_common_report_response_has_the_reusable_envelope_and_suppression_reasons(): void
    {
        $rules = new OrganizationReportRules;
        $window = $rules->dateWindow('7d', Carbon::parse('2026-04-15 14:31:22', 'UTC'));

        $response = OrganizationReportResponse::make(
            $rules,
            '7d',
            $window['start'],
            $window['end'],
            ['wellbeing_reports' => false],
            ['active_members' => null, 'seats_used' => 19, 'pending_invitations' => 1],
            ['active_members' => 'Fewer than 20 distinct members contributed.'],
        );

        $this->assertSame([
            'range',
            'period',
            'min_group_size',
            'features',
            'data',
            'suppression_reasons',
        ], array_keys($response));
        $this->assertSame('7d', $response['range']);
        $this->assertSame(['start' => '2026-04-09', 'end' => '2026-04-15'], $response['period']);
        $this->assertSame(20, $response['min_group_size']);
        $this->assertSame(['wellbeing_reports' => false], $response['features']);
        $this->assertSame([
            'active_members' => null,
            'seats_used' => 19,
            'pending_invitations' => 1,
        ], $response['data']);
        $this->assertSame(
            ['active_members' => 'Fewer than 20 distinct members contributed.'],
            $response['suppression_reasons'],
        );
    }
}
