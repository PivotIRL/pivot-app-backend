<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationReportParticipant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationEngagementReportTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_authorized_admin_receives_engagement_metrics_without_member_identifiers(): void
    {
        $organization = $this->organization(Package::PREMIUM, 25);
        $users = $this->createMembers($organization, 19, onboarded: true);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $this->createProfile($admin->id, true);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();
        $this->seedDailyAndWeeklyAggregates($organization, $users, $day);
        $this->seedDailyAndWeeklyAggregates($organization, $users, $day->copy()->subDay());
        $this->createPendingInvitation($organization, 'pending@example.test');
        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/engagement?range=7d")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'range',
                    'period' => ['start', 'end'],
                    'min_group_size',
                    'features',
                    'data' => [
                        'seat_usage' => ['seat_limit', 'seats_used', 'seats_available', 'pending_invitations'],
                        'daily_active_members' => [['date', 'active_members', 'suppression_reason']],
                        'weekly_active_members' => [['week_start', 'active_members', 'suppression_reason']],
                        'funnel' => ['scope', 'invited', 'joined', 'onboarded', 'active'],
                        'blocking_adoption' => [['date', 'rate_percent', 'suppression_reason']],
                        'streak_rate',
                    ],
                    'suppression_reasons',
                ],
            ])
            ->assertJsonPath('data.range', '7d')
            ->assertJsonPath('data.min_group_size', 20)
            ->assertJsonPath('data.data.seat_usage.seat_limit', 25)
            ->assertJsonPath('data.data.seat_usage.seats_used', 20)
            ->assertJsonPath('data.data.seat_usage.seats_available', 5)
            ->assertJsonPath('data.data.seat_usage.pending_invitations', 1)
            ->assertJsonPath('data.data.daily_active_members.0.active_members', 20)
            ->assertJsonPath('data.data.daily_active_members.1.active_members', 20)
            ->assertJsonPath('data.data.weekly_active_members.0.active_members', 20)
            ->assertJsonPath('data.data.funnel.scope', 'selected_range_distinct_stage_counts')
            ->assertJsonPath('data.data.funnel.invited', 1)
            ->assertJsonPath('data.data.funnel.joined', 20)
            ->assertJsonPath('data.data.funnel.onboarded', null)
            ->assertJsonPath('data.data.funnel.active', 20)
            ->assertJsonPath('data.data.blocking_adoption.0.rate_percent', 100)
            ->assertJsonPath('data.data.streak_rate', null)
            ->assertJsonPath(
                'data.suppression_reasons.streak_rate',
                'Historical streak rate is unavailable because streak_logs stores current streak state, not reliable per-day history.',
            );

        $this->assertSame(
            'Onboarding completion has no timestamp, so it cannot be reliably assigned to the selected date range.',
            $response->json('data.suppression_reasons')['funnel.onboarded'],
        );
        $this->assertCount(2, $response->json('data.data.daily_active_members'));
        foreach ($users as $user) {
            $this->assertStringNotContainsString($user->email, $response->getContent());
        }
        $this->assertStringNotContainsString('member_fingerprint', $response->getContent());
        $this->assertArrayNotHasKey('department_breakdown', $response->json('data.data'));
    }

    public function test_behavioral_values_are_suppressed_below_twenty_but_seats_and_invites_remain_visible(): void
    {
        $organization = $this->organization(Package::STANDARD, 30);
        $users = $this->createMembers($organization, 19, onboarded: true);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $day = now('UTC')->startOfDay()->subDay();
        $this->seedDailyAndWeeklyAggregates($organization, array_slice($users, 0, 19), $day, eligibleMembers: 20);
        $this->createPendingInvitation($organization, 'visible-invite@example.test');

        $this->actingAsDashboard($admin);
        $response = $this->getJson("/api/v1/organizations/{$organization->id}/reports/engagement?range=7d")
            ->assertOk()
            ->assertJsonPath('data.data.seat_usage.seats_used', 20)
            ->assertJsonPath('data.data.seat_usage.pending_invitations', 1)
            ->assertJsonPath('data.data.daily_active_members.0.active_members', null)
            ->assertJsonPath('data.data.weekly_active_members.0.active_members', null)
            ->assertJsonPath('data.data.funnel.joined', 20)
            ->assertJsonPath('data.data.funnel.onboarded', null)
            ->assertJsonPath('data.data.funnel.active', null)
            ->assertJsonPath('data.data.blocking_adoption.0.rate_percent', null)
            ->assertJsonPath('data.data.streak_rate', null);

        $reasons = $response->json('data.suppression_reasons');
        $this->assertSame(
            'Fewer than 20 distinct members contributed to daily_active_members on '.$day->toDateString().'.',
            $reasons['daily_active_members.'.$day->toDateString()],
        );
        $this->assertSame(
            'Fewer than 20 distinct members contributed to blocking_adoption on '.$day->toDateString().'.',
            $reasons['blocking_adoption.'.$day->toDateString()],
        );
    }

    public function test_tenant_scope_and_reports_view_permission_are_preserved(): void
    {
        $organization = $this->organization(Package::PREMIUM, 30);
        $otherOrganization = $this->organization(Package::PREMIUM, 30);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$otherOrganization->id}/reports/engagement")->assertNotFound();

        $member = $this->makeOrgUser($organization, OrganizationRole::ORG_MEMBER);
        $this->actingAsDashboard($member);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/engagement")->assertForbidden();
    }

    public function test_standard_and_premium_packages_can_read_the_core_engagement_report(): void
    {
        foreach ([[Package::STANDARD, false], [Package::PREMIUM, true]] as [$package, $premiumFeaturesAvailable]) {
            $organization = $this->organization($package, 10);
            $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

            $this->actingAsDashboard($admin);
            $this->getJson("/api/v1/organizations/{$organization->id}/reports/engagement?range=30d")
                ->assertOk()
                ->assertJsonPath('data.range', '30d')
                ->assertJsonPath('data.features.baseline_reports', $premiumFeaturesAvailable)
                ->assertJsonPath('data.features.work_challenges', $premiumFeaturesAvailable);
        }
    }

    public function test_unsupported_ranges_are_rejected_by_the_engagement_endpoint(): void
    {
        $organization = $this->organization(Package::STANDARD, 10);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $this->actingAsDashboard($admin);
        $this->getJson("/api/v1/organizations/{$organization->id}/reports/engagement?range=14d")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('range');
    }

    private function organization(Package $package, int $seatLimit): Organization
    {
        return Organization::factory()->create([
            'package_code' => $package,
            'seat_limit' => $seatLimit,
        ]);
    }

    /**
     * @return list<\App\Models\User>
     */
    private function createMembers(Organization $organization, int $count, bool $onboarded): array
    {
        $users = [];
        $joinedAt = now('UTC')->subDays(5);

        for ($index = 0; $index < $count; $index++) {
            $user = $this->makeMember($organization);
            $users[] = $user;

            $organization->memberships()
                ->where('user_id', $user->id)
                ->update([
                    'joined_at' => $joinedAt,
                    'activated_at' => $joinedAt,
                ]);
            $this->createProfile($user->id, $onboarded);
        }

        return $users;
    }

    private function createProfile(int $userId, bool $onboarded): void
    {
        $joinedAt = now('UTC')->subDays(5);

        DB::table('user_profiles')->insert([
            'user_id' => $userId,
            'onboarding_completed' => $onboarded,
            'created_at' => $joinedAt,
            'updated_at' => $joinedAt,
        ]);
    }

    /**
     * @param  list<\App\Models\User>  $users
     */
    private function seedDailyAndWeeklyAggregates(
        Organization $organization,
        array $users,
        Carbon $day,
        ?int $eligibleMembers = null,
    ): void {
        $version = (string) Str::uuid();
        $date = $day->toDateString();
        $now = now('UTC');

        DB::table('organization_daily_metrics')->insert([
            'organization_id' => $organization->id,
            'metric_date' => $date,
            'eligible_members' => $eligibleMembers ?? count($users),
            'active_members' => count($users),
            'active_streak_users' => count($users),
            'blocking_members' => count($users),
            'report_version' => $version,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $participantRows = [];
        foreach (['active_members', 'blocking_members', 'streak_rate'] as $metricKey) {
            foreach ($users as $user) {
                $participantRows[] = [
                    'organization_id' => $organization->id,
                    'metric_key' => $metricKey,
                    'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                    'member_fingerprint' => OrganizationReportParticipant::fingerprintFor(
                        $organization->id,
                        $user->id,
                    ),
                    'metric_date' => $date,
                    'report_version' => $version,
                ];
            }
        }
        DB::table('organization_report_participants')->insert($participantRows);

        $weekStart = $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        DB::table('organization_weekly_metrics')->insertOrIgnore([
            'organization_id' => $organization->id,
            'week_start' => $weekStart,
            'active_members' => count($users),
            'distinct_participants' => count($users),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createPendingInvitation(Organization $organization, string $email): void
    {
        DB::table('organization_invitations')->insert([
            'organization_id' => $organization->id,
            'email' => $email,
            'role' => 'ORG_MEMBER',
            'token_hash' => hash('sha256', $email),
            'status' => 'pending',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
