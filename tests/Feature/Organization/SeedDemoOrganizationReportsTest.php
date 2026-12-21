<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationReportParticipant;
use App\Organization\Services\DemoOrganizationReportData;
use App\Organization\Services\OrganizationMetricsAggregator;
use App\Organization\Support\DemoSeedGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class SeedDemoOrganizationReportsTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    private function database(): string
    {
        return (string) config('database.connections.'.config('database.default').'.database');
    }

    /** The two server-side opt-ins: the flag, and this exact database on the allowlist. */
    private function enableDemo(): void
    {
        config([
            'organization.demo_reports.enabled' => true,
            'organization.demo_reports.allowed_targets' => [DemoSeedGuard::target()['target']],
        ]);
    }

    /**
     * @return array{owner: string, admin: string, analyst: string} the temporary passwords the command printed
     */
    private function seedDemo(int $days = 60, array $extra = []): array
    {
        $this->enableDemo();

        $exit = Artisan::call('organization:reports:seed-demo', [
            '--days' => $days,
            '--execute' => true,
            '--confirm-database' => $this->database(),
            ...$extra,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);

        $passwords = [];
        foreach (['owner', 'admin', 'analyst'] as $role) {
            $this->assertSame(1, preg_match("/demo-{$role}@demo-reports\\.invalid\\s+(\\S+)/", $output, $match), "No password printed for {$role}.");
            $passwords[$role] = $match[1];
        }

        $this->assertStringNotContainsString((string) config('app.key'), $output, 'The command must never print APP_KEY.');

        return $passwords;
    }

    private function large(): Organization
    {
        return Organization::query()->where('slug', 'demo-reports-large')->firstOrFail();
    }

    private function small(): Organization
    {
        return Organization::query()->where('slug', 'demo-reports-small')->firstOrFail();
    }

    private function demoUser(string $role): User
    {
        return User::query()->where('email', "demo-{$role}@demo-reports.invalid")->firstOrFail();
    }

    // -------------------------------------------------------------------------------------------------
    // Seeding
    // -------------------------------------------------------------------------------------------------

    public function test_dry_run_writes_nothing(): void
    {
        $exit = Artisan::call('organization:reports:seed-demo', ['--days' => 30]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry run', Artisan::output());
        $this->assertSame(0, Organization::withTrashed()->where('slug', 'like', 'demo-reports-%')->count());
        $this->assertSame(0, User::query()->where('email', 'like', '%@demo-reports.invalid')->count());
    }

    public function test_writing_is_refused_without_every_confirmation(): void
    {
        $run = fn (array $options = []) => Artisan::call('organization:reports:seed-demo', [
            '--days' => 30, '--execute' => true, '--confirm-database' => $this->database(), ...$options,
        ]);
        $target = DemoSeedGuard::target()['target'];

        // Nothing configured: no flag and no allowlist.
        config(['organization.demo_reports.enabled' => false, 'organization.demo_reports.allowed_targets' => []]);
        $this->assertSame(1, $run());
        $output = Artisan::output();
        $this->assertStringContainsString('ORGANIZATION_DEMO_SEED_ENABLED', $output);
        $this->assertStringContainsString('ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS is empty', $output);

        // Flag on but no allowlist: --staging-confirmed and the right database name are not enough.
        config(['organization.demo_reports.enabled' => true]);
        $this->app['env'] = 'production';
        $this->assertSame(1, $run(['--staging-confirmed' => true]));
        $this->assertStringContainsString('ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS is empty', Artisan::output());

        // Allowlist names some other database (Production, say): refused whatever else is passed.
        foreach (['db.production.example:5432/pivot', '127.0.0.1:55432/pivot', '127.0.0.1:5432/pivot_scratch'] as $other) {
            config(['organization.demo_reports.allowed_targets' => [$other]]);
            $this->assertSame(1, $run(['--staging-confirmed' => true]), $other);
            $this->assertStringContainsString("This database ({$target}) is not in ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS", Artisan::output());
        }

        // Allowlisted, but the environment says production and --staging-confirmed is missing.
        config(['organization.demo_reports.allowed_targets' => [$target]]);
        $this->assertSame(1, $run());
        $this->assertStringContainsString('--staging-confirmed', Artisan::output());
        $this->app['env'] = 'testing';

        // Allowlisted, but the database name is missing or wrong.
        $this->assertSame(1, Artisan::call('organization:reports:seed-demo', ['--days' => 30, '--execute' => true]));
        $this->assertSame(1, $run(['--confirm-database' => 'not_this_one']));

        // A connection URL can hide the real target, so it is refused even when everything else matches.
        config(['database.connections.'.config('database.default').'.url' => 'pgsql://elsewhere/pivot']);
        $this->assertSame(1, $run());
        $this->assertStringContainsString('cannot be verified', Artisan::output());

        $this->assertSame(0, Organization::withTrashed()->where('slug', 'like', 'demo-reports-%')->count());
        $this->assertSame(0, User::query()->where('email', 'like', '%@demo-reports.invalid')->count());
    }

    public function test_the_allowlist_alone_with_every_confirmation_allows_a_production_looking_environment(): void
    {
        $this->enableDemo();
        $this->app['env'] = 'production';

        $this->assertSame([], DemoSeedGuard::refusals($this->database(), true));
        $this->assertNotSame([], DemoSeedGuard::refusals($this->database(), false));
        $this->assertNotSame([], DemoSeedGuard::refusals(null, true));

        $this->app['env'] = 'testing';
    }

    public function test_seed_creates_two_premium_active_demo_organizations(): void
    {
        $this->seedDemo(60);

        foreach ([$this->large(), $this->small()] as $organization) {
            $this->assertSame(Package::PREMIUM, $organization->package_code);
            $this->assertSame(OrganizationStatus::ACTIVE, $organization->status);
            $this->assertTrue($organization->isDemoSeed());
            $this->assertSame(60, DB::table('organization_daily_metrics')->where('organization_id', $organization->id)->count());
        }

        $this->assertSame(42, $this->large()->memberships()->where('status', 'active')->count());
        $this->assertSame(12, $this->small()->memberships()->where('status', 'active')->count());
        $this->assertSame(3, DB::table('organization_dashboard_accounts')->count());
        $this->assertSame(3, DB::table('organization_role_assignments')->where('organization_id', $this->large()->id)->count());
        $this->assertSame(3, DB::table('organization_role_assignments')->where('organization_id', $this->small()->id)->count());
        $this->assertSame(1, DB::table('organization_baselines')->where('organization_id', $this->large()->id)->whereNotNull('locked_at')->count());
    }

    public function test_seeded_data_is_consistent_with_the_aggregator_rules(): void
    {
        $this->seedDemo(60);
        $demo = app(DemoOrganizationReportData::class);

        $this->assertSame([], $demo->verify($this->large()->fresh()));
        $this->assertSame([], $demo->verify($this->small()->fresh()));

        $large = $this->large();
        $keyId = OrganizationReportParticipant::currentFingerprintKeyId();

        // Exactly the aggregator's 20 metric keys, all on the current fingerprint key.
        $keys = DB::table('organization_report_participants')->where('organization_id', $large->id)->distinct()->pluck('metric_key')->sort()->values()->all();
        $expected = DemoOrganizationReportData::METRIC_KEYS;
        sort($expected);
        $this->assertSame($expected, $keys);
        $this->assertSame(0, DB::table('organization_report_participants')->where('organization_id', $large->id)->where('fingerprint_key_id', '!=', $keyId)->count());

        // A participant fingerprint is the one OrganizationReportParticipant computes for a real member.
        $member = $this->demoUser('owner');
        $this->assertTrue(DB::table('organization_report_participants')->where('organization_id', $large->id)
            ->where('member_fingerprint', OrganizationReportParticipant::fingerprintFor($large->id, $member->id))->exists());

        // The first seeded date is the organization's creation date, so no date is missing.
        $this->assertSame(
            $large->created_at->copy()->utc()->toDateString(),
            DB::table('organization_daily_metrics')->where('organization_id', $large->id)->min('metric_date'),
        );
        $this->assertSame(
            now('UTC')->subDay()->toDateString(),
            DB::table('organization_daily_metrics')->where('organization_id', $large->id)->max('metric_date'),
        );
    }

    public function test_seeding_is_deterministic_and_reseed_replaces_only_the_demo_data(): void
    {
        $this->seedDemo(30);
        $firstFocus = (int) DB::table('organization_daily_metrics')->where('organization_id', $this->large()->id)->sum('focus_minutes');
        $firstOrganizationId = $this->large()->id;

        // A second plain seed is refused because the demo organizations already exist.
        $this->enableDemo();
        $this->assertSame(1, Artisan::call('organization:reports:seed-demo', [
            '--days' => 30, '--execute' => true, '--confirm-database' => $this->database(),
        ]));
        $this->assertStringContainsString('already exists', Artisan::output());

        $unrelated = Organization::factory()->create(['status' => OrganizationStatus::ACTIVE]);
        $this->seedDemo(30, ['--reseed' => true]);

        $this->assertNotSame($firstOrganizationId, $this->large()->id);
        $this->assertSame($firstFocus, (int) DB::table('organization_daily_metrics')->where('organization_id', $this->large()->id)->sum('focus_minutes'));
        $this->assertSame(1, Organization::query()->where('slug', 'demo-reports-large')->count());
        $this->assertTrue(Organization::query()->whereKey($unrelated->id)->exists());
        $this->assertSame(0, DB::table('organization_daily_metrics')->where('organization_id', $firstOrganizationId)->count());
    }

    /** Makes the consistency check report a problem, as if the generated data were inconsistent. */
    private function failVerification(): void
    {
        $this->partialMock(DemoOrganizationReportData::class, function ($mock) {
            $mock->shouldReceive('verify')->andReturn(['forced: daily rows do not match the participants.']);
        });
    }

    private function demoRowCount(): int
    {
        $orgIds = DB::table('organizations')->where('slug', 'like', 'demo-reports-%')->pluck('id')->all();

        return count($orgIds)
            + User::query()->where('email', 'like', '%@demo-reports.invalid')->count()
            + DB::table('organization_dashboard_accounts')->where('email', 'like', '%@demo-reports.invalid')->count()
            + DB::table('user_profiles')->count()
            + DB::table('organization_daily_metrics')->count()
            + DB::table('organization_weekly_metrics')->count()
            + DB::table('organization_report_participants')->count()
            + DB::table('organization_memberships')->count()
            + DB::table('organization_role_assignments')->count()
            + DB::table('organization_invitations')->count()
            + DB::table('organization_baselines')->count();
    }

    public function test_a_failed_verification_rolls_back_the_whole_seed_and_prints_no_passwords(): void
    {
        $this->enableDemo();
        $before = $this->demoRowCount();
        $this->assertSame(0, $before);
        $level = DB::transactionLevel();
        $this->failVerification();

        $exit = Artisan::call('organization:reports:seed-demo', [
            '--days' => 30, '--execute' => true, '--confirm-database' => $this->database(),
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('forced: daily rows do not match the participants.', $output);
        $this->assertStringContainsString('rolled back', $output);
        // Passwords are shown only after a successful commit.
        $this->assertStringNotContainsString('Temporary test accounts', $output);
        $this->assertDoesNotMatchRegularExpression('/demo-(owner|admin|analyst)@demo-reports\.invalid\s+\S+/', $output);

        $this->assertSame(0, Organization::withTrashed()->where('slug', 'like', 'demo-reports-%')->count());
        $this->assertSame(0, User::query()->where('email', 'like', '%@demo-reports.invalid')->count());
        $this->assertSame(0, $this->demoRowCount(), 'A rolled back seed must leave no organization, user or report row.');
        $this->assertSame($level, DB::transactionLevel(), 'The command must not leave a transaction open.');
    }

    public function test_a_failed_verification_during_reseed_keeps_the_previous_demo_data(): void
    {
        $this->seedDemo(30);
        $organizationId = $this->large()->id;
        $focus = (int) DB::table('organization_daily_metrics')->where('organization_id', $organizationId)->sum('focus_minutes');
        $before = $this->demoRowCount();
        $this->assertGreaterThan(0, $before);

        $this->failVerification();
        $exit = Artisan::call('organization:reports:seed-demo', [
            '--days' => 30, '--execute' => true, '--reseed' => true, '--confirm-database' => $this->database(),
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('Removed existing demo data', $output);
        $this->assertStringNotContainsString('Temporary test accounts', $output);

        // The cleanup that ran inside the same transaction was rolled back too: the old demo data is intact.
        $this->assertSame($organizationId, $this->large()->id);
        $this->assertSame($focus, (int) DB::table('organization_daily_metrics')->where('organization_id', $organizationId)->sum('focus_minutes'));
        $this->assertSame($before, $this->demoRowCount());
        $this->assertSame(54, User::query()->where('email', 'like', '%@demo-reports.invalid')->count());
    }

    public function test_temporary_passwords_work_and_are_not_stored_in_source(): void
    {
        $passwords = $this->seedDemo(30);

        foreach ($passwords as $role => $password) {
            $this->assertGreaterThanOrEqual(20, strlen($password));
            $this->assertTrue(Hash::check($password, $this->demoUser($role)->password));
            $this->postJson('/api/v1/organization/auth/login', [
                'email' => "demo-{$role}@demo-reports.invalid",
                'password' => $password,
            ])->assertOk();
        }

        $this->assertNotSame($passwords['owner'], $passwords['admin']);
    }

    // -------------------------------------------------------------------------------------------------
    // Aggregation protection
    // -------------------------------------------------------------------------------------------------

    public function test_no_aggregation_path_rebuilds_a_demo_organization_but_normal_ones_still_aggregate(): void
    {
        $this->seedDemo(30);
        $large = $this->large();
        $yesterday = now('UTC')->subDay()->startOfDay();
        $before = DB::table('organization_daily_metrics')->where('organization_id', $large->id)->whereDate('metric_date', $yesterday)->first();
        $participantsBefore = DB::table('organization_report_participants')->where('organization_id', $large->id)->count();
        $weeklyBefore = DB::table('organization_weekly_metrics')->where('organization_id', $large->id)->orderBy('week_start')->get()->toArray();

        $normal = Organization::factory()->create(['status' => OrganizationStatus::ACTIVE]);
        $this->makeMember($normal);
        $aggregator = app(OrganizationMetricsAggregator::class);

        // The nightly path.
        $aggregator->aggregateDate($yesterday);
        // The per-organization entry points (aggregateOrganizationForDate and writeForDate), which exist today.
        // The backfill command and the raw-log date sealer are not released yet; once they are, they reach
        // the aggregator through these same two methods, so this guard covers them without a separate test.
        $aggregator->aggregateOrganizationForDate($large, $yesterday->copy());
        $aggregator->aggregateOrganizationForDate($this->small(), $yesterday->copy());
        $aggregator->writeForDate($large, $yesterday->copy());
        // A date the demo organization has no row for must not get one either.
        $aggregator->writeForDate($large, $yesterday->copy()->subDays(400));

        $after = DB::table('organization_daily_metrics')->where('organization_id', $large->id)->whereDate('metric_date', $yesterday)->first();
        $this->assertSame($before->report_version, $after->report_version);
        $this->assertEquals($before, $after);
        $this->assertSame($participantsBefore, DB::table('organization_report_participants')->where('organization_id', $large->id)->count());
        $this->assertEquals($weeklyBefore, DB::table('organization_weekly_metrics')->where('organization_id', $large->id)->orderBy('week_start')->get()->toArray());
        $this->assertSame(30, DB::table('organization_daily_metrics')->where('organization_id', $large->id)->count());

        // Normal organizations are unaffected: the same run aggregated this one.
        $this->assertFalse($normal->isDemoSeed());
        $this->assertSame(1, DB::table('organization_daily_metrics')->where('organization_id', $normal->id)->whereDate('metric_date', $yesterday)->count());
        $this->assertSame(1, (int) DB::table('organization_daily_metrics')->where('organization_id', $normal->id)->value('eligible_members'));
    }

    public function test_only_an_explicit_true_marker_protects_an_organization(): void
    {
        foreach ([null, ['demo_seed' => false], ['demo_seed' => 'yes'], ['retention_months' => 12]] as $config) {
            $this->assertFalse(Organization::factory()->make(['reporting_config' => $config])->isDemoSeed());
        }

        $this->assertTrue(Organization::factory()->make(['reporting_config' => ['demo_seed' => true]])->isDemoSeed());
    }

    // -------------------------------------------------------------------------------------------------
    // Cleanup
    // -------------------------------------------------------------------------------------------------

    public function test_cleanup_deletes_only_the_demo_data(): void
    {
        $this->seedDemo(30);

        $normal = Organization::factory()->create(['status' => OrganizationStatus::ACTIVE]);
        $normalUser = $this->makeMember($normal);
        DB::table('organization_daily_metrics')->insert(['organization_id' => $normal->id, 'metric_date' => now('UTC')->subDay()->toDateString(), 'report_version' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $usersBefore = User::query()->where('email', 'not like', '%@demo-reports.invalid')->count();

        // A dry run deletes nothing.
        $this->assertSame(0, Artisan::call('organization:reports:cleanup-demo'));
        $this->assertStringContainsString('Dry run', Artisan::output());
        $this->assertSame(2, Organization::query()->where('slug', 'like', 'demo-reports-%')->count());

        // Refused without the confirmations.
        $this->assertSame(1, Artisan::call('organization:reports:cleanup-demo', ['--execute' => true]));
        $this->assertSame(2, Organization::query()->where('slug', 'like', 'demo-reports-%')->count());

        $this->assertSame(0, Artisan::call('organization:reports:cleanup-demo', [
            '--execute' => true, '--confirm-database' => $this->database(),
        ]));

        $this->assertSame(0, Organization::withTrashed()->where('slug', 'like', 'demo-reports-%')->count());
        $this->assertSame(0, User::query()->where('email', 'like', '%@demo-reports.invalid')->count());
        foreach (['organization_daily_metrics', 'organization_weekly_metrics', 'organization_report_participants', 'organization_baselines', 'organization_memberships', 'organization_role_assignments', 'organization_invitations'] as $table) {
            $this->assertSame(0, DB::table($table)->whereNotIn('organization_id', [$normal->id])->count(), "{$table} still holds demo rows.");
        }
        $this->assertSame(0, DB::table('organization_dashboard_accounts')->whereIn('email', ['demo-owner@demo-reports.invalid', 'demo-admin@demo-reports.invalid', 'demo-analyst@demo-reports.invalid'])->count());

        // Everything else is untouched.
        $this->assertTrue(Organization::query()->whereKey($normal->id)->exists());
        $this->assertSame(1, DB::table('organization_daily_metrics')->where('organization_id', $normal->id)->count());
        $this->assertSame($usersBefore, User::query()->count());
    }

    public function test_cleanup_refuses_when_it_cannot_prove_the_data_is_demo_data(): void
    {
        $this->seedDemo(30);
        $demo = app(DemoOrganizationReportData::class);

        // A demo slug without the marker is never touched.
        $large = $this->large();
        $config = $large->reporting_config;
        unset($config['demo_seed']);
        $large->forceFill(['reporting_config' => $config])->save();
        $this->assertSame(1, Artisan::call('organization:reports:cleanup-demo'));
        $this->assertStringContainsString('no demo_seed marker', Artisan::output());
        $this->assertTrue(Organization::query()->whereKey($large->id)->exists());

        // A recorded user without a demo email is never deleted.
        $config['demo_seed'] = true;
        $realUser = $this->makeUser();
        $config['demo_user_ids'] = [...$config['demo_user_ids'], $realUser->id];
        $large->forceFill(['reporting_config' => $config])->save();
        try {
            $demo->cleanup();
            $this->fail('Cleanup should have refused to delete a user without a demo email.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('demo-reports.invalid', $exception->getMessage());
        }
        $this->assertTrue(User::query()->whereKey($realUser->id)->exists());

        // A demo user who also belongs to a real organization is never deleted.
        $config['demo_user_ids'] = array_values(array_diff($config['demo_user_ids'], [$realUser->id]));
        $large->forceFill(['reporting_config' => $config])->save();
        \App\Organization\Models\OrganizationMembership::factory()->create([
            'organization_id' => Organization::factory()->create()->id,
            'user_id' => $this->demoUser('owner')->id,
            'status' => 'suspended',
        ]);
        try {
            $demo->cleanup();
            $this->fail('Cleanup should have refused to delete a user who belongs to another organization.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('not a demo organization', $exception->getMessage());
        }
        $this->assertSame(2, Organization::query()->where('slug', 'like', 'demo-reports-%')->count());
    }

    public function test_cleanup_refuses_when_a_real_person_or_invitation_is_inside_a_demo_organization(): void
    {
        $this->seedDemo(30);
        $demo = app(DemoOrganizationReportData::class);
        $large = $this->large();

        // A real user who joined the demo organization.
        $realUser = $this->makeUser();
        $membership = \App\Organization\Models\OrganizationMembership::factory()->create([
            'organization_id' => $large->id,
            'user_id' => $realUser->id,
        ]);
        try {
            $demo->cleanup();
            $this->fail('Cleanup should have refused because a real user is a member.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('did not create', $exception->getMessage());
        }
        $this->assertTrue(User::query()->whereKey($realUser->id)->exists());
        $membership->delete();

        // An invitation to a real address.
        DB::table('organization_invitations')->insert([
            'organization_id' => $large->id, 'email' => 'someone@example.com', 'role' => 'ORG_MEMBER',
            'token_hash' => hash('sha256', 'x'), 'status' => 'pending', 'expires_at' => now()->addDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $demo->cleanup();
            $this->fail('Cleanup should have refused because of a real invitation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('invitations to addresses outside', $exception->getMessage());
        }

        // Nothing was deleted by either refusal.
        $this->assertSame(2, Organization::query()->where('slug', 'like', 'demo-reports-%')->count());
        $this->assertSame(30, DB::table('organization_daily_metrics')->where('organization_id', $large->id)->count());
        $this->assertSame(54, User::query()->where('email', 'like', '%@demo-reports.invalid')->count());
    }

    // -------------------------------------------------------------------------------------------------
    // Report APIs
    // -------------------------------------------------------------------------------------------------

    /**
     * @return list<array{0: string, 1: int}> range and the number of complete days it holds (the window ends today, which has no row)
     */
    public static function ranges(): array
    {
        return [['7d', 6], ['30d', 29], ['90d', 89], ['12m', 364]];
    }

    public function test_every_report_range_returns_data_for_owner_admin_and_analyst(): void
    {
        $this->seedDemo(365);
        $large = $this->large();

        foreach (['owner', 'admin', 'analyst'] as $role) {
            $this->actingAsDashboard($this->demoUser($role));

            foreach (self::ranges() as [$range, $dayCount]) {
                $summary = $this->getJson("/api/v1/organizations/{$large->id}/reports/summary?range={$range}")
                    ->assertOk()
                    ->assertJsonPath('data.range', $range)
                    ->assertJsonPath('data.min_group_size', 20)
                    ->assertJsonPath('data.summary.wellbeing_locked', false)
                    ->json('data');

                $this->assertCount($dayCount, $summary['days'], "{$role} {$range}");
                $this->assertNotNull($summary['summary']['focus_per_member']);
                $this->assertNotNull($summary['summary']['reclaimed_hours']);
                $this->assertNotNull($summary['summary']['mood_average']);
                $this->assertNotNull($summary['baseline']);
                $this->assertArrayNotHasKey('focus_minutes', $summary['summary']['suppression_reasons']);

                foreach ($summary['days'] as $day) {
                    $this->assertNotNull($day['focus_minutes'], "{$range} {$day['date']}");
                    $this->assertNotNull($day['eligible_members']);
                    $this->assertArrayNotHasKey('focus_minutes', $day['suppression_reasons']);
                }

                $engagement = $this->getJson("/api/v1/organizations/{$large->id}/reports/engagement?range={$range}")->assertOk()->json('data.data');
                $this->assertSame(42, $engagement['seat_usage']['seats_used']);
                $this->assertSame(3, $engagement['seat_usage']['pending_invitations']);
                $this->assertCount($dayCount, $engagement['daily_active_members']);
                $this->assertNotNull($engagement['daily_active_members'][0]['active_members']);

                foreach (['productivity', 'challenges', 'wellbeing'] as $report) {
                    $this->getJson("/api/v1/organizations/{$large->id}/reports/{$report}?range={$range}")->assertOk();
                }

                $baseline = $this->getJson("/api/v1/organizations/{$large->id}/reports/baseline?range={$range}")->assertOk()->json('data.data.metrics');
                $this->assertNotNull($baseline['focus_minutes_per_day']['percentage_change'], "{$role} {$range} baseline");
            }
        }
    }

    public function test_the_small_organization_is_suppressed_below_twenty_members(): void
    {
        $this->seedDemo(60);
        $small = $this->small();
        $this->actingAsDashboard($this->demoUser('analyst'));

        $summary = $this->getJson("/api/v1/organizations/{$small->id}/reports/summary?range=30d")->assertOk()->json('data');

        $this->assertNotEmpty($summary['days']);
        foreach ($summary['days'] as $day) {
            $this->assertNull($day['eligible_members']);
            $this->assertNull($day['focus_minutes']);
            $this->assertStringContainsString('Fewer than 20', $day['suppression_reasons']['eligible_members']);
            $this->assertStringContainsString('Fewer than 20', $day['suppression_reasons']['focus_minutes']);
        }
        $this->assertNull($summary['summary']['focus_per_member']);
        $this->assertNull($summary['summary']['reclaimed_hours']);
        $this->assertStringContainsString('Fewer than 20', $summary['summary']['suppression_reasons']['blocked_opens']);
        $this->assertTrue($summary['summary']['wellbeing_locked']);
        $this->assertSame('distinct_responder_counts_unavailable', $summary['summary']['wellbeing_lock_reason']);
        $this->assertSame(12, $summary['summary']['seats_used']);

        $baseline = $this->getJson("/api/v1/organizations/{$small->id}/reports/baseline?range=30d")->assertOk()->json('data.data.metrics');
        $this->assertNull($baseline['focus_minutes_per_day']['percentage_change']);
        $this->assertStringContainsString('Fewer than 20', $baseline['focus_minutes_per_day']['suppression_reason']);

        $engagement = $this->getJson("/api/v1/organizations/{$small->id}/reports/engagement?range=30d")->assertOk()->json('data');
        $this->assertNotEmpty($engagement['suppression_reasons']);
    }

    public function test_a_standard_package_loses_the_premium_reports(): void
    {
        $this->seedDemo(30);
        $large = $this->large();
        $large->forceFill(['package_code' => Package::STANDARD])->save();
        $this->actingAsDashboard($this->demoUser('owner'));

        $this->getJson("/api/v1/organizations/{$large->id}/reports/wellbeing?range=30d")->assertForbidden();
        $this->getJson("/api/v1/organizations/{$large->id}/reports/baseline?range=30d")->assertForbidden();
        $summary = $this->getJson("/api/v1/organizations/{$large->id}/reports/summary?range=30d")->assertOk()->json('data.summary');
        $this->assertTrue($summary['wellbeing_locked']);
        $this->assertSame('premium_required', $summary['wellbeing_lock_reason']);
        $this->assertNull($summary['mood_average']);
    }

    public function test_the_seeded_data_is_readable_through_the_mobile_report_routes(): void
    {
        $this->seedDemo(120);

        foreach (['owner', 'admin', 'analyst'] as $role) {
            \Laravel\Sanctum\Sanctum::actingAs($this->demoUser($role));

            foreach (['7d', '30d', '90d', '12m'] as $range) {
                foreach (['summary', 'engagement', 'productivity', 'challenges', 'wellbeing', 'baseline'] as $section) {
                    $this->getJson("/api/v1/organization/reports/{$section}?range={$range}")
                        ->assertOk()
                        ->assertJsonStructure(['data']);
                }
            }
        }

        \Laravel\Sanctum\Sanctum::actingAs($this->demoUser('owner'));
        $summary = $this->getJson('/api/v1/organization/reports/summary?range=30d')->assertOk()->json('data');
        $this->assertSame(20, $summary['min_group_size']);
        $this->assertNotEmpty($summary['days']);
        $this->assertNotNull($summary['summary']['focus_per_member']);

        // A plain demo member reads the same reports on mobile.
        $member = User::query()->where('email', 'demo-member-01@demo-reports.invalid')->firstOrFail();
        \Laravel\Sanctum\Sanctum::actingAs($member);
        $this->getJson('/api/v1/organization/reports/summary?range=7d')->assertOk()->assertJsonPath('data.min_group_size', 20);
    }

    public function test_a_demo_member_can_read_but_not_export_the_reports(): void
    {
        $this->seedDemo(30);
        $large = $this->large();
        $member = User::query()->where('email', 'demo-member-01@demo-reports.invalid')->firstOrFail();
        $this->actingAsDashboard($member);

        $this->getJson("/api/v1/organizations/{$large->id}/reports/summary?range=7d")->assertOk()->assertJsonPath('data.range', '7d');
        $this->getJson("/api/v1/organizations/{$large->id}/reports/export?range=7d")->assertForbidden();
    }
}
