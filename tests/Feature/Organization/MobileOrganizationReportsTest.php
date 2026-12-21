<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\Package;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationReportParticipant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class MobileOrganizationReportsTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private const SECTIONS = ['summary', 'engagement', 'productivity', 'challenges', 'wellbeing', 'baseline'];

    private const RANGES = ['7d', '30d', '90d', '12m'];

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    // ---------------------------------------------------------------- access

    public function test_owner_admin_and_analyst_can_read_every_section_and_range(): void
    {
        foreach ([OrganizationRole::ORG_OWNER, OrganizationRole::ORG_ADMIN, OrganizationRole::ORG_ANALYST] as $role) {
            $organization = $this->organization(Package::PREMIUM);
            $user = $this->makeOrgUser($organization, $role);
            Sanctum::actingAs($user);

            foreach (self::SECTIONS as $section) {
                foreach (self::RANGES as $range) {
                    $this->getJson("/api/v1/organization/reports/{$section}?range={$range}")
                        ->assertOk()
                        ->assertJsonStructure(['data']);
                }
            }
        }
    }

    public function test_range_defaults_to_thirty_days(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        Sanctum::actingAs($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson('/api/v1/organization/reports/engagement')
            ->assertOk()
            ->assertJsonPath('data.range', '30d');
    }

    public function test_plain_member_can_read_every_section_and_range(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        Sanctum::actingAs($this->makeMember($organization));

        foreach (self::SECTIONS as $section) {
            foreach (self::RANGES as $range) {
                $this->getJson("/api/v1/organization/reports/{$section}?range={$range}")
                    ->assertOk()
                    ->assertJsonStructure(['data']);
            }
        }
    }

    public function test_a_suspended_member_is_denied_the_reports(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $member = $this->makeMember($organization);
        $member->organizationMemberships()->update(['status' => \App\Organization\Enums\MembershipStatus::SUSPENDED]);
        Sanctum::actingAs($member);

        $this->getJson('/api/v1/organization/reports/summary')->assertForbidden();
    }

    public function test_user_without_active_membership_is_denied(): void
    {
        Sanctum::actingAs($this->makeUser());

        foreach (self::SECTIONS as $section) {
            $this->getJson("/api/v1/organization/reports/{$section}")
                ->assertForbidden()
                ->assertJsonPath('message', 'An active organization membership is required.');
        }
    }

    public function test_role_without_a_membership_is_not_enough(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $user = $this->makeUser();
        $this->grantRole($user, $organization, OrganizationRole::ORG_ANALYST);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/organization/reports/summary')->assertForbidden();
    }

    public function test_suspended_membership_is_denied(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $user = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        OrganizationMembership::query()->where('user_id', $user->id)->update(['status' => MembershipStatus::SUSPENDED->value]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/organization/reports/summary')->assertForbidden();
    }

    public function test_suspended_organization_is_denied_without_special_access(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);
        $organization->forceFill(['status' => OrganizationStatus::SUSPENDED])->save();
        Sanctum::actingAs($owner);

        foreach (self::SECTIONS as $section) {
            $this->getJson("/api/v1/organization/reports/{$section}")->assertForbidden();
        }
    }

    public function test_expired_contract_is_denied(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $organization->forceFill(['contract_end_at' => now()->subDay()])->save();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/organization/reports/summary')->assertForbidden();
    }

    public function test_pivot_staff_without_a_membership_gets_no_mobile_access(): void
    {
        $this->organization(Package::PREMIUM);
        Sanctum::actingAs($this->makeStaff(PivotRole::PIVOT_SUPER_ADMIN));

        $this->getJson('/api/v1/organization/reports/summary')->assertForbidden();
    }

    // ---------------------------------------------------------------- tokens

    public function test_missing_and_invalid_tokens_get_401(): void
    {
        $this->getJson('/api/v1/organization/reports/summary')->assertUnauthorized();
        $this->getJson('/api/v1/organization/reports/summary', ['Authorization' => 'Bearer not-a-real-token'])
            ->assertUnauthorized();
    }

    public function test_real_mobile_token_works_and_dashboard_token_is_rejected(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $user = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);

        $mobile = $user->createToken('mobile')->plainTextToken;
        $this->getJson('/api/v1/organization/reports/summary', ['Authorization' => 'Bearer '.$mobile])->assertOk();

        $this->app['auth']->forgetGuards();
        $account = $this->makeDashboardAccount($user);
        $dashboard = $account->createToken(OrganizationDashboardAccount::TOKEN_NAME, [OrganizationDashboardAccount::TOKEN_ABILITY])->plainTextToken;
        $this->getJson('/api/v1/organization/reports/summary', ['Authorization' => 'Bearer '.$dashboard])->assertUnauthorized();
    }

    // ------------------------------------------------------------ validation

    public function test_invalid_range_gets_422_on_every_section(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        Sanctum::actingAs($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        foreach (self::SECTIONS as $section) {
            $this->getJson("/api/v1/organization/reports/{$section}?range=1y")->assertStatus(422)->assertJsonValidationErrors('range');
            $this->getJson("/api/v1/organization/reports/{$section}?range[]=7d")->assertStatus(422);
        }
    }

    // ------------------------------------------------------ B4 same structure

    public function test_mobile_payload_equals_dashboard_payload_for_every_section_and_range(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 24);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $this->seedDailyMetric($organization, $users, now('UTC')->startOfDay()->subDay(), 22);
        $this->seedDailyMetric($organization, $users, now('UTC')->startOfDay()->subDays(3), 21);

        foreach (self::SECTIONS as $section) {
            foreach (self::RANGES as $range) {
                Sanctum::actingAs($admin);
                $mobile = $this->getJson("/api/v1/organization/reports/{$section}?range={$range}")->assertOk()->json();

                $this->actingAsDashboard($admin);
                $dashboard = $this->getJson("/api/v1/organizations/{$organization->id}/reports/{$section}?range={$range}")->assertOk()->json();

                $this->assertSame($dashboard, $mobile, "{$section}/{$range} differs between mobile and dashboard");
            }
        }
    }

    // ------------------------------------------------------------- isolation

    public function test_reports_come_only_from_the_users_own_organization_and_client_ids_are_ignored(): void
    {
        $a = $this->organization(Package::PREMIUM);
        $aUsers = $this->createMembers($a, 24);
        $aAdmin = $this->makeOrgUser($a, OrganizationRole::ORG_ADMIN);
        $aUsers[] = $aAdmin;
        $this->seedDailyMetric($a, $aUsers, now('UTC')->startOfDay()->subDay(), 22, 600);

        $b = $this->organization(Package::PREMIUM);
        $bUsers = $this->createMembers($b, 24);
        $bAdmin = $this->makeOrgUser($b, OrganizationRole::ORG_ADMIN);
        $bUsers[] = $bAdmin;
        $this->seedDailyMetric($b, $bUsers, now('UTC')->startOfDay()->subDay(), 23, 2300);

        Sanctum::actingAs($aAdmin);
        $own = $this->getJson('/api/v1/organization/reports/productivity?range=7d')->assertOk()->json();
        $spoofed = $this->getJson("/api/v1/organization/reports/productivity?range=7d&organization_id={$b->id}&organization={$b->id}")->assertOk()->json();

        $this->assertSame($own, $spoofed);
        $this->assertSame(10.0, (float) $own['data']['data']['focus_time_won_back']['period_reclaimed_hours']);

        Sanctum::actingAs($bAdmin);
        $other = $this->getJson('/api/v1/organization/reports/productivity?range=7d')->assertOk()->json();
        $this->assertSame(38.0, round((float) $other['data']['data']['focus_time_won_back']['period_reclaimed_hours']));
    }

    // ------------------------------------------------------------ privacy

    public function test_small_organization_is_suppressed_and_no_identity_leaks(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $users = $this->createMembers($organization, 12);
        $admin = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $users[] = $admin;
        $this->seedDailyMetric($organization, $users, now('UTC')->startOfDay()->subDay(), 13);
        Sanctum::actingAs($admin);

        $forbiddenKeys = ['user_id', 'email', 'name', 'member_fingerprint', 'fingerprint', 'member_id', 'users', 'members'];

        foreach (self::SECTIONS as $section) {
            $response = $this->getJson("/api/v1/organization/reports/{$section}?range=30d")->assertOk();
            $json = $response->getContent();

            $this->assertNoKeys($response->json(), $forbiddenKeys, $section);
            $this->assertStringNotContainsString('member_fingerprint', $json);
            foreach ($users as $user) {
                $this->assertStringNotContainsString($user->email, $json);
                $this->assertStringNotContainsString((string) $user->name, $json);
            }
        }

        $productivity = $this->getJson('/api/v1/organization/reports/productivity?range=30d')->assertOk();
        $productivity->assertJsonPath('data.min_group_size', 20)
            ->assertJsonPath('data.data.focus_time_won_back.period_reclaimed_hours', null)
            ->assertJsonPath('data.data.aggregate_screen_time.period_minutes', null);
        $this->assertNotEmpty($productivity->json('data.suppression_reasons'));
    }

    // ------------------------------------------------------ package gating

    public function test_standard_package_keeps_wellbeing_and_baseline_premium_only(): void
    {
        $organization = $this->organization(Package::STANDARD);
        Sanctum::actingAs($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson('/api/v1/organization/reports/wellbeing')
            ->assertForbidden()
            ->assertJsonPath('message', 'The wellbeing report requires a Premium or Custom package.');
        $this->getJson('/api/v1/organization/reports/baseline')
            ->assertForbidden()
            ->assertJsonPath('message', 'The baseline report requires a Premium or Custom package.');

        foreach (['summary', 'engagement', 'productivity', 'challenges'] as $section) {
            $this->getJson("/api/v1/organization/reports/{$section}")->assertOk();
        }
    }

    public function test_premium_and_custom_packages_can_read_wellbeing_and_baseline(): void
    {
        foreach ([Package::PREMIUM, Package::CUSTOM] as $package) {
            $organization = $this->organization($package);
            Sanctum::actingAs($this->makeOrgUser($organization, OrganizationRole::ORG_ANALYST));

            $this->getJson('/api/v1/organization/reports/wellbeing')->assertOk();
            $this->getJson('/api/v1/organization/reports/baseline')->assertOk();
        }
    }

    // ------------------------------------------------------- routes surface

    public function test_only_read_routes_exist_for_mobile_reports(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        Sanctum::actingAs($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->postJson('/api/v1/organization/reports/summary')->assertStatus(405);
        $this->postJson('/api/v1/organization/reports/baseline')->assertStatus(405);
        $this->getJson('/api/v1/organization/reports/export')->assertNotFound();
        $this->getJson('/api/v1/organization/reports/export.csv')->assertNotFound();
        $this->postJson('/api/v1/organization/reports/baseline/lock')->assertNotFound();
    }

    // ---------------------------------------------------------- rate limit

    public function test_rate_limit_returns_429_per_user_and_does_not_affect_others(): void
    {
        $organization = $this->organization(Package::PREMIUM);
        $first = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $second = $this->makeOrgUser($organization, OrganizationRole::ORG_ANALYST);

        Sanctum::actingAs($first);
        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/api/v1/organization/reports/summary')->assertOk();
        }

        $this->getJson('/api/v1/organization/reports/engagement')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', 'Too Many Attempts.')
            ->assertHeader('X-RateLimit-Limit', 30);

        Sanctum::actingAs($second);
        $this->getJson('/api/v1/organization/reports/summary')->assertOk();
    }

    // -------------------------------------------------- B2 can_view_reports

    public function test_hub_exposes_can_view_reports_without_role_information(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $matrix = [
            [OrganizationRole::ORG_OWNER, true],
            [OrganizationRole::ORG_ADMIN, true],
            [OrganizationRole::ORG_ANALYST, true],
            [OrganizationRole::ORG_MEMBER, true],
        ];

        foreach ($matrix as [$role, $expected]) {
            $user = $this->makeOrgUser($organization, $role);
            Sanctum::actingAs($user);
            $response = $this->getJson('/api/v1/organization/hub')->assertOk();
            $this->assertSame($expected, $response->json('data.can_view_reports'), $role->value);
            $this->assertStringNotContainsString('ORG_', $response->getContent());
        }

        Sanctum::actingAs($this->makeUser());
        $this->getJson('/api/v1/organization/hub')->assertOk()->assertJsonPath('data.can_view_reports', false);
    }

    public function test_hub_can_view_reports_is_false_for_a_suspended_organization(): void
    {
        $organization = $this->organization(Package::STANDARD);
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);
        $organization->forceFill(['status' => OrganizationStatus::SUSPENDED])->save();
        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/organization/hub')->assertOk()->assertJsonPath('data.can_view_reports', false);
    }

    // --------------------------------------------------------------- helpers

    private function organization(Package $package): Organization
    {
        return Organization::factory()->create([
            'package_code' => $package,
            'seat_limit' => 60,
            'reporting_config' => ['blended_hourly_rate' => 50],
        ]);
    }

    /**
     * @return list<User>
     */
    private function createMembers(Organization $organization, int $count): array
    {
        $users = [];
        for ($i = 0; $i < $count; $i++) {
            $users[] = $this->makeMember($organization);
        }

        return $users;
    }

    /**
     * @param  list<User>  $users
     */
    private function seedDailyMetric(Organization $organization, array $users, Carbon $day, int $active, int $reclaimedMinutes = 300): void
    {
        $version = (string) Str::uuid();
        $date = $day->toDateString();
        $now = now('UTC');

        DB::table('organization_daily_metrics')->insert([
            'organization_id' => $organization->id,
            'metric_date' => $date,
            'eligible_members' => count($users),
            'active_members' => $active,
            'access_attempts' => 6,
            'challenge_acceptances' => 0,
            'focus_minutes' => 600,
            'reclaimed_minutes' => $reclaimedMinutes,
            'monotasking_blocks' => 10,
            'context_switches_prevented' => 5,
            'active_streak_users' => 0,
            'mood_response_count' => 0,
            'average_mood_score' => null,
            'onboarding_completed' => 0,
            'challenges_completed' => 0,
            'challenge_participants' => 0,
            'blocking_members' => 0,
            'mood_responders' => 0,
            'mood_distribution' => null,
            'goals_total' => 0,
            'goals_completed' => 0,
            'screen_time_minutes' => 400,
            'group_sessions' => 0,
            'group_participants' => 0,
            'articles_assigned' => 0,
            'articles_saved' => 0,
            'report_version' => $version,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $rows = [];
        foreach (['focus_minutes', 'reclaimed_minutes', 'monotasking_blocks', 'blocked_opens', 'context_switches_prevented', 'screen_time_minutes'] as $key) {
            foreach ($users as $user) {
                $rows[] = [
                    'organization_id' => $organization->id,
                    'metric_key' => $key,
                    'fingerprint_key_id' => OrganizationReportParticipant::currentFingerprintKeyId(),
                    'member_fingerprint' => OrganizationReportParticipant::fingerprintFor($organization->id, $user->id),
                    'metric_date' => $date,
                    'report_version' => $version,
                ];
            }
        }
        DB::table('organization_report_participants')->insert($rows);

        DB::table('organization_weekly_metrics')->insertOrIgnore([
            'organization_id' => $organization->id,
            'week_start' => $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'active_members' => $active,
            'distinct_participants' => count($users),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  list<string>  $forbidden
     */
    private function assertNoKeys(mixed $node, array $forbidden, string $context): void
    {
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, $forbidden, "{$context} exposes key '{$key}'");
            }
            $this->assertNoKeys($value, $forbidden, $context);
        }
    }
}
