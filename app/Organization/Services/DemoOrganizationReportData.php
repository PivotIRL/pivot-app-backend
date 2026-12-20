<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\OrganizationType;
use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationReportParticipant;
use App\Organization\Support\DemoRandom;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds and removes the two demo organizations used to try the report APIs (organization:reports:seed-demo).
 *
 * Everything written here is marked so cleanup can find it and nothing else:
 *  - each organization has a fixed slug and reporting_config.demo_seed = true (which also stops every
 *    aggregation path from rebuilding it, see OrganizationMetricsAggregator::writeForDate());
 *  - every demo user has an @demo-reports.invalid email, and their ids are stored in the marker.
 *
 * Fingerprints come from OrganizationReportParticipant, so APP_KEY is never read or printed here. The data
 * follows the aggregator's rules: the same 20 metric keys, one report_version per day, every set a subset of
 * that day's roster, and daily columns derived from the sets.
 */
class DemoOrganizationReportData
{
    public const EMAIL_DOMAIN = 'demo-reports.invalid';

    public const SEED_VERSION = 1;

    /** Distinct members a metric needs before the report shows it (OrganizationReportRules::MIN_GROUP_SIZE). */
    private const VISIBLE_MINIMUM = 21;

    /** The members that join on the first day, so the roster is never below the 20-member threshold. */
    private const FOUNDING_MEMBERS = 24;

    /** The metric keys of OrganizationMetricsAggregator::writeForDate(), in the same order. */
    public const METRIC_KEYS = [
        'eligible_members', 'active_members', 'focus_minutes', 'reclaimed_minutes', 'monotasking_blocks',
        'blocked_opens', 'context_switches_prevented', 'challenges_accepted', 'challenges_completed',
        'challenge_participants', 'blocking_members', 'streak_rate', 'onboarding_completed', 'mood_responders',
        'goals_total', 'goals_completed', 'screen_time_minutes', 'group_participants', 'articles_assigned',
        'articles_saved',
    ];

    /** Daily column that must equal the distinct count of a participant key. */
    private const COLUMN_BY_KEY = [
        'eligible_members' => 'eligible_members',
        'active_members' => 'active_members',
        'blocking_members' => 'blocking_members',
        'challenge_participants' => 'challenge_participants',
        'mood_responders' => 'mood_responders',
        'group_participants' => 'group_participants',
        'onboarding_completed' => 'onboarding_completed',
        'streak_rate' => 'active_streak_users',
    ];

    private const EMOTIONS = [
        'happy' => 12, 'calm' => 14, 'focused' => 12, 'motivated' => 9, 'good' => 12, 'energised' => 7,
        'neutral' => 10, 'tired' => 8, 'stressed' => 7, 'anxious' => 4, 'overwhelmed' => 3,
    ];

    private const POSITIVE_EMOTIONS = ['happy', 'calm', 'focused', 'motivated', 'good', 'energised'];

    /**
     * @return array<string, array{slug: string, name: string, members: int, seat_limit: int, large: bool}>
     */
    public function profiles(): array
    {
        return [
            'large' => ['slug' => 'demo-reports-large', 'name' => 'Pivot Demo Reports (42 members)', 'members' => 42, 'seat_limit' => 50, 'large' => true],
            'small' => ['slug' => 'demo-reports-small', 'name' => 'Pivot Demo Reports (12 members)', 'members' => 12, 'seat_limit' => 25, 'large' => false],
        ];
    }

    /**
     * Counts what a seed would write, without touching the database.
     *
     * @return array<string, array<string, int>>
     */
    public function plan(int $days, ?Carbon $today = null): array
    {
        $today = ($today ?? now('UTC'))->copy()->utc()->startOfDay();
        $plan = [];

        foreach ($this->profiles() as $key => $profile) {
            $ids = range(1, $profile['members']);
            [$joinDay, $onboarded] = $this->roster($profile, $ids, $days);
            $generated = $this->generate($profile, $ids, $joinDay, $onboarded, $today->copy()->subDays($days), $days);
            $participantRows = 0;
            $weeks = [];

            foreach ($generated as $day) {
                $weeks[Carbon::parse($day['date'])->startOfWeek(Carbon::MONDAY)->toDateString()] = true;
                foreach ($day['sets'] as $set) {
                    $participantRows += count($set);
                }
            }

            $plan[$key] = [
                'new_users' => $profile['members'],
                'daily_rows' => count($generated),
                'participant_rows' => $participantRows,
                'weekly_rows' => count($weeks),
            ];
        }

        return $plan;
    }

    /**
     * Creates both demo organizations in one transaction.
     *
     * @return array{organizations: array<string, Organization>, accounts: array<string, string>}
     */
    public function seed(int $days, ?Carbon $today = null): array
    {
        $today = ($today ?? now('UTC'))->copy()->utc()->startOfDay();
        $this->assertNoneExist();

        return DB::transaction(function () use ($days, $today) {
            $start = $today->copy()->subDays($days);
            $organizations = [];
            $accounts = [];
            $roleUsers = [];

            foreach ($this->profiles() as $key => $profile) {
                $created = $this->seedOrganization($profile, $days, $start, $roleUsers);
                $organizations[$key] = $created['organization'];

                if ($profile['large']) {
                    $roleUsers = $created['role_users'];
                    $accounts = $created['accounts'];
                }
            }

            return ['organizations' => $organizations, 'accounts' => $accounts];
        });
    }

    /**
     * What cleanup would delete, after the safety checks. Throws if anything is not provably demo data.
     *
     * @return array<string, int>
     */
    public function cleanupPlan(): array
    {
        $scope = $this->cleanupScope();

        return $scope['counts'];
    }

    /**
     * Deletes both demo organizations and everything the seed created for them, in one transaction.
     *
     * @return array<string, int> rows deleted per table
     */
    public function cleanup(): array
    {
        return DB::transaction(function () {
            $scope = $this->cleanupScope();
            $orgIds = $scope['organization_ids'];
            $userIds = $scope['user_ids'];

            if ($orgIds === []) {
                return $scope['counts'];
            }

            $accountIds = DB::table('organization_dashboard_accounts')->whereIn('user_id', $userIds)->pluck('id')->all();
            $accountClass = (new OrganizationDashboardAccount)->getMorphClass();
            $userClass = (new User)->getMorphClass();

            DB::table('organization_report_participants')->whereIn('organization_id', $orgIds)->delete();
            DB::table('organization_weekly_metrics')->whereIn('organization_id', $orgIds)->delete();
            DB::table('organization_daily_metrics')->whereIn('organization_id', $orgIds)->delete();
            DB::table('organization_baselines')->whereIn('organization_id', $orgIds)->delete();
            DB::table('organization_invitations')->whereIn('organization_id', $orgIds)->delete();
            DB::table('organization_role_assignments')->whereIn('organization_id', $orgIds)->delete();
            DB::table('organization_memberships')->whereIn('organization_id', $orgIds)->delete();

            if ($accountIds !== []) {
                DB::table('personal_access_tokens')->where('tokenable_type', $accountClass)->whereIn('tokenable_id', $accountIds)->delete();
                DB::table('organization_dashboard_accounts')->whereIn('id', $accountIds)->delete();
            }

            if ($userIds !== []) {
                DB::table('personal_access_tokens')->where('tokenable_type', $userClass)->whereIn('tokenable_id', $userIds)->delete();
                DB::table('user_profiles')->whereIn('user_id', $userIds)->delete();
                DB::table('users')->whereIn('id', $userIds)->delete();
            }

            DB::table('organizations')->whereIn('id', $orgIds)->delete();

            return $scope['counts'];
        });
    }

    /**
     * Consistency checks for one seeded organization. Returns every violation found (empty = consistent).
     *
     * @return list<string>
     */
    public function verify(Organization $organization, ?Carbon $today = null): array
    {
        $today = ($today ?? now('UTC'))->copy()->utc()->startOfDay();
        $large = $organization->slug === $this->profiles()['large']['slug'];
        $keyId = OrganizationReportParticipant::currentFingerprintKeyId();
        $problems = [];

        $rows = DB::table('organization_daily_metrics')
            ->where('organization_id', $organization->id)
            ->orderBy('metric_date')
            ->get()
            ->keyBy(fn ($row) => Carbon::parse($row->metric_date)->toDateString());

        // Date coverage: one row for every complete UTC date from creation to yesterday.
        $expected = [];
        for ($date = $organization->created_at->copy()->utc()->startOfDay(); $date->lt($today); $date->addDay()) {
            $expected[] = $date->toDateString();
        }
        $missing = array_diff($expected, $rows->keys()->all());
        $extra = array_diff($rows->keys()->all(), $expected);
        if ($missing !== []) {
            $problems[] = count($missing).' dates have no daily row (first: '.reset($missing).').';
        }
        if ($extra !== []) {
            $problems[] = count($extra).' daily rows fall outside the expected dates.';
        }

        $foreignKey = DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->where('fingerprint_key_id', '!=', $keyId)
            ->count();
        if ($foreignKey > 0) {
            $problems[] = "{$foreignKey} participant rows use a fingerprint key other than the current one.";
        }

        $counts = [];
        DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->selectRaw('metric_date, metric_key, COUNT(DISTINCT member_fingerprint) AS c, COUNT(DISTINCT report_version) AS versions, MIN(report_version::text) AS version')
            ->groupBy('metric_date', 'metric_key')
            ->get()
            ->each(function ($row) use (&$counts, &$problems, $rows) {
                $date = Carbon::parse($row->metric_date)->toDateString();
                $counts[$date][$row->metric_key] = (int) $row->c;
                $daily = $rows->get($date);

                if ($daily === null || (int) $row->versions !== 1 || $row->version !== $daily->report_version) {
                    $problems[] = "{$date} {$row->metric_key}: participant report_version does not match the daily row.";
                }
            });

        foreach ($rows as $date => $row) {
            $day = $counts[$date] ?? [];

            foreach (self::METRIC_KEYS as $metricKey) {
                $count = $day[$metricKey] ?? 0;

                if ($large && $count < 20) {
                    $problems[] = "{$date} {$metricKey}: only {$count} distinct members (needs 20 to be visible).";
                }
                if (! $large && $count >= 20) {
                    $problems[] = "{$date} {$metricKey}: {$count} distinct members, but the small organization must stay under 20.";
                }
            }

            foreach (self::COLUMN_BY_KEY as $metricKey => $column) {
                if (($day[$metricKey] ?? 0) !== (int) $row->{$column}) {
                    $problems[] = "{$date}: {$column} is {$row->{$column}} but {$metricKey} has ".($day[$metricKey] ?? 0).' distinct members.';
                }
            }

            if ((int) $row->goals_completed > (int) $row->goals_total) {
                $problems[] = "{$date}: goals_completed exceeds goals_total.";
            }
            if ((int) $row->challenges_completed > (int) $row->challenge_acceptances) {
                $problems[] = "{$date}: challenges_completed exceeds challenge_acceptances.";
            }
            if (array_sum((array) json_decode((string) $row->mood_distribution, true)) !== (int) $row->mood_response_count) {
                $problems[] = "{$date}: mood_distribution does not add up to mood_response_count.";
            }
        }

        $weeks = DB::table('organization_report_participants')
            ->where('organization_id', $organization->id)
            ->where('fingerprint_key_id', $keyId)
            ->selectRaw("date_trunc('week', metric_date)::date AS week_start,
                COUNT(DISTINCT member_fingerprint) FILTER (WHERE metric_key = 'active_members') AS active,
                COUNT(DISTINCT member_fingerprint) FILTER (WHERE metric_key NOT IN ('onboarding_completed', 'eligible_members')) AS participants")
            ->groupBy('week_start')
            ->get()
            ->keyBy(fn ($row) => Carbon::parse($row->week_start)->toDateString());
        $stored = DB::table('organization_weekly_metrics')->where('organization_id', $organization->id)->get()
            ->keyBy(fn ($row) => Carbon::parse($row->week_start)->toDateString());

        if ($weeks->keys()->sort()->values()->all() !== $stored->keys()->sort()->values()->all()) {
            $problems[] = 'The weekly rows do not cover the same weeks as the participant rows.';
        }
        foreach ($weeks as $weekStart => $week) {
            $row = $stored->get($weekStart);

            if ($row !== null && ((int) $row->active_members !== (int) $week->active || (int) $row->distinct_participants !== (int) $week->participants)) {
                $problems[] = "Week {$weekStart}: stored weekly values differ from the participant rows.";
            }
        }

        return $problems;
    }

    // ---------------------------------------------------------------------------------------------------
    // Seeding
    // ---------------------------------------------------------------------------------------------------

    /**
     * @param  array{slug: string, name: string, members: int, seat_limit: int, large: bool}  $profile
     * @param  array<string, User>  $sharedRoleUsers  the large organization's Owner/Admin/Analyst, reused for the small one
     * @return array{organization: Organization, role_users: array<string, User>, accounts: array<string, string>}
     */
    private function seedOrganization(array $profile, int $days, Carbon $start, array $sharedRoleUsers): array
    {
        $now = now('UTC');
        $slugSuffix = $profile['large'] ? 'member' : 'small-member';
        $roleUsers = $sharedRoleUsers;
        $accounts = [];
        $users = [];

        if ($profile['large']) {
            foreach (['owner' => 'Owner', 'admin' => 'Admin', 'analyst' => 'Analyst'] as $roleKey => $label) {
                $password = Str::password(20);
                $user = $this->makeUser("Demo {$label}", "demo-{$roleKey}@".self::EMAIL_DOMAIN, $password);
                $roleUsers[$roleKey] = $user;
                $accounts[$user->email] = $password;
                $users[] = $user;
            }
        }

        $memberCount = $profile['members'] - ($profile['large'] ? 3 : 0);
        for ($i = 1; $i <= $memberCount; $i++) {
            $users[] = $this->makeUser(
                sprintf('Demo Member %02d', $i),
                sprintf('demo-%s-%02d@%s', $slugSuffix, $i, self::EMAIL_DOMAIN),
                Str::random(40),
            );
        }

        $memberIds = array_map(fn (User $user) => (int) $user->id, $users);
        [$joinDay, $onboarded] = $this->roster($profile, $memberIds, $days);

        $organization = Organization::query()->create([
            'name' => $profile['name'],
            'slug' => $profile['slug'],
            'organization_type' => OrganizationType::CORPORATE,
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'seat_limit' => $profile['seat_limit'],
            'contract_start_at' => $start,
            'contract_end_at' => $now->copy()->addYears(2),
            'timezone' => 'UTC',
            'country_code' => 'GB',
            'reporting_config' => [
                Organization::DEMO_SEED_KEY => true,
                'demo_seed_version' => self::SEED_VERSION,
                'demo_seeded_at' => $now->toIso8601String(),
                'demo_user_ids' => $memberIds,
                'retention_months' => 24,
            ],
        ]);
        // Created at the first seeded date, so the report expects a daily row from that date on.
        DB::table('organizations')->where('id', $organization->id)->update(['created_at' => $start, 'updated_at' => $now]);
        $organization->refresh();

        $membershipRows = [];
        $profileRows = [];
        foreach ($memberIds as $id) {
            $joinedAt = $start->copy()->addDays($joinDay[$id])->setTime(8, 0);
            $membershipRows[] = [
                'organization_id' => $organization->id,
                'user_id' => $id,
                'status' => MembershipStatus::ACTIVE->value,
                'joined_via' => 'work_email',
                'joined_at' => $joinedAt,
                'activated_at' => $joinedAt,
                'created_at' => $joinedAt,
                'updated_at' => $joinedAt,
            ];
            $profileRows[] = [
                'user_id' => $id,
                'onboarding_completed' => $onboarded[$id],
                'created_at' => $joinedAt,
                'updated_at' => $joinedAt,
            ];
        }
        DB::table('organization_memberships')->insert($membershipRows);
        DB::table('user_profiles')->insert($profileRows);

        // The three test accounts hold their role in both organizations; in the small one through the
        // role assignment alone (a role without a membership is usable).
        $roles = ['owner' => OrganizationRole::ORG_OWNER, 'admin' => OrganizationRole::ORG_ADMIN, 'analyst' => OrganizationRole::ORG_ANALYST];
        $assignments = [];
        foreach ($roles as $roleKey => $role) {
            $assignments[] = [
                'organization_id' => $organization->id,
                'user_id' => $roleUsers[$roleKey]->id,
                'role' => $role->value,
                'assigned_at' => $now,
            ];
        }
        DB::table('organization_role_assignments')->insert($assignments);

        if ($profile['large']) {
            foreach ($roleUsers as $user) {
                $account = new OrganizationDashboardAccount;
                $account->forceFill([
                    'user_id' => $user->id,
                    'email' => Str::lower($user->email),
                    'password' => $accounts[$user->email],
                    'password_set_at' => $now,
                ])->save();
            }

            $invitations = [];
            for ($i = 1; $i <= 3; $i++) {
                $invitations[] = [
                    'organization_id' => $organization->id,
                    'email' => sprintf('demo-invite-%02d@%s', $i, self::EMAIL_DOMAIN),
                    'role' => OrganizationRole::ORG_MEMBER->value,
                    'token_hash' => hash('sha256', Str::random(40)),
                    'status' => 'pending',
                    'expires_at' => $now->copy()->addDays(14),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('organization_invitations')->insert($invitations);
        }

        // A locked baseline from before the first seeded day. The small organization's baseline has fewer
        // than 20 eligible members, so its comparison is suppressed.
        DB::table('organization_baselines')->insert([
            'organization_id' => $organization->id,
            'baseline_start' => $start->copy()->subDays(60)->toDateString(),
            'baseline_end' => $start->copy()->subDays(31)->toDateString(),
            'active_users' => $profile['large'] ? self::FOUNDING_MEMBERS : $profile['members'],
            'avg_focus_minutes' => 28.0,
            'avg_access_attempts' => 9.0,
            'avg_reclaimed_minutes' => 11.0,
            'avg_mood_score' => 3.2,
            'source' => 'demo_seed',
            'locked_at' => $now,
        ]);

        $generated = $this->generate($profile, $memberIds, $joinDay, $onboarded, $start, $days);
        $this->persist($organization, $generated);

        return ['organization' => $organization, 'role_users' => $roleUsers, 'accounts' => $accounts];
    }

    private function makeUser(string $name, string $email, string $password): User
    {
        return User::query()->create(['name' => $name, 'email' => $email, 'password' => $password]);
    }

    /**
     * Join day (days after the first seeded date) and onboarding flag of every member.
     *
     * @param  array{large: bool}  $profile
     * @param  list<int>  $memberIds
     * @return array{0: array<int, int>, 1: array<int, bool>}
     */
    private function roster(array $profile, array $memberIds, int $days): array
    {
        $rng = new DemoRandom(crc32('roster-'.($profile['large'] ? 'large' : 'small')));
        $founders = $profile['large'] ? self::FOUNDING_MEMBERS : count($memberIds);
        $lateCount = max(0, count($memberIds) - $founders);
        $latest = max(1, min($days - 2, 250));
        $late = [];
        for ($i = 0; $i < $lateCount; $i++) {
            $late[] = $rng->int(min(14, $latest), $latest);
        }
        sort($late);

        $joinDay = [];
        $onboarded = [];
        foreach ($memberIds as $index => $id) {
            $joinDay[$id] = $index < $founders ? 0 : $late[$index - $founders];
            // Almost everyone has finished onboarding; one founder and a few later members have not.
            $onboarded[$id] = $index === $founders - 1 ? false : ($index < $founders ? true : $rng->float() < 0.9);
        }

        return [$joinDay, $onboarded];
    }

    /**
     * Pure data generation: no database access.
     *
     * @param  array{large: bool, slug?: string}  $profile
     * @param  list<int>  $memberIds
     * @param  array<int, int>  $joinDay
     * @param  array<int, bool>  $onboarded
     * @return list<array{date: string, sets: array<string, list<int>>, columns: array<string, mixed>}>
     */
    private function generate(array $profile, array $memberIds, array $joinDay, array $onboarded, Carbon $start, int $days): array
    {
        $large = $profile['large'];
        $rng = new DemoRandom(crc32('days-'.($large ? 'large' : 'small')));
        $floor = $large ? self::VISIBLE_MINIMUM : 0;
        $scores = \App\Organization\Services\OrganizationMetricsAggregator::EMOTION_SCORES;

        $propensity = [];
        foreach ($memberIds as $id) {
            $propensity[$id] = 0.55 + 0.45 * $rng->float();
        }

        $draw = function (array $parent, float $share) use ($rng, $floor, $propensity): array {
            $n = (int) round(count($parent) * $share * (0.92 + 0.16 * $rng->float()));
            $n = min(count($parent), max($n, min($floor, count($parent))));

            return $rng->weightedSample($parent, $n, $propensity);
        };
        $total = fn (array $users, int $min, int $max, float $scale = 1.0): int => (int) array_sum(
            array_map(fn () => (int) round($rng->int($min, $max) * $scale), $users),
        );

        $result = [];
        for ($k = 0; $k < $days; $k++) {
            $date = $start->copy()->addDays($k);
            $roster = array_values(array_filter($memberIds, fn (int $id) => $joinDay[$id] <= $k));
            $weekend = $date->isoWeekday() >= 6;
            $scale = $weekend ? 0.7 : 1.0;
            $trend = 0.85 + 0.15 * min(1, $k / 120);

            if ($large) {
                $poolSize = (int) round(count($roster) * ($weekend ? 0.7 : 0.88) * $trend * (0.94 + 0.12 * $rng->float()));
                $poolSize = min(count($roster), max($poolSize, 22));
            } else {
                $poolSize = (int) round(count($roster) * 0.75 * (0.9 + 0.2 * $rng->float()));
            }
            $pool = $rng->weightedSample($roster, $poolSize, $propensity);

            $focus = $draw($pool, 0.85);
            $monotasking = $draw($focus, 0.7);
            $attempted = $draw($pool, 0.78);
            $prevented = $draw($attempted, 0.75);
            $reclaimed = $draw($attempted, 0.7);
            $accepted = $draw($pool, 0.72);
            $completed = $draw($accepted, 0.75);
            $goals = $draw($pool, 0.8);
            $goalsDone = $draw($goals, 0.7);
            $screen = $draw($pool, 0.85);
            $assigned = $draw($pool, 0.9);
            $saved = $draw($pool, 0.55);
            $groups = $draw($pool, 0.6);
            $mood = $draw($pool, 0.62);
            $streak = $draw($roster, 0.6);
            $onboardedToday = array_values(array_filter($roster, fn (int $id) => $onboarded[$id]));
            $blocking = array_values(array_unique(array_merge($attempted, $prevented)));
            $participants = array_values(array_unique(array_merge($accepted, $completed)));
            $active = array_values(array_unique(array_merge(
                $focus, $blocking, $participants, $goals, $screen, $groups, $assigned, $saved, $mood,
            )));

            // Mood: responses of one or two per responder, drifting a little more positive over time.
            $weights = [];
            foreach (self::EMOTIONS as $emotion => $weight) {
                $weights[$emotion] = $weight * (in_array($emotion, self::POSITIVE_EMOTIONS, true) ? 1 + 0.4 * min(1, $k / 200) : 1);
            }
            $weightSum = array_sum($weights);
            $distribution = [];
            $scoreSum = 0.0;
            $responses = 0;
            foreach ($mood as $ignored) {
                for ($i = $rng->int(1, 2); $i > 0; $i--) {
                    $pick = $rng->float() * $weightSum;
                    foreach ($weights as $emotion => $weight) {
                        $pick -= $weight;
                        if ($pick <= 0) {
                            break;
                        }
                    }
                    $distribution[$emotion] = ($distribution[$emotion] ?? 0) + 1;
                    $scoreSum += $scores[$emotion];
                    $responses++;
                }
            }

            $attempts = $total($attempted, 2, 9, $scale);
            $acceptances = $total($accepted, 1, 3);
            $goalsTotal = $total($goals, 1, 3);

            $result[] = [
                'date' => $date->toDateString(),
                'sets' => [
                    'eligible_members' => $roster,
                    'active_members' => $active,
                    'focus_minutes' => $focus,
                    'reclaimed_minutes' => $reclaimed,
                    'monotasking_blocks' => $monotasking,
                    'blocked_opens' => $attempted,
                    'context_switches_prevented' => $prevented,
                    'challenges_accepted' => $accepted,
                    'challenges_completed' => $completed,
                    'challenge_participants' => $participants,
                    'blocking_members' => $blocking,
                    'streak_rate' => $streak,
                    'onboarding_completed' => $onboardedToday,
                    'mood_responders' => $mood,
                    'goals_total' => $goals,
                    'goals_completed' => $goalsDone,
                    'screen_time_minutes' => $screen,
                    'group_participants' => $groups,
                    'articles_assigned' => $assigned,
                    'articles_saved' => $saved,
                ],
                'columns' => [
                    'eligible_members' => count($roster),
                    'active_members' => count($active),
                    'access_attempts' => $attempts,
                    'challenge_acceptances' => $acceptances,
                    'focus_minutes' => $total($focus, 25, 95, $scale),
                    'reclaimed_minutes' => $total($reclaimed, 8, 45, $scale),
                    'monotasking_blocks' => max(count($monotasking), $total($monotasking, 1, 3, $scale)),
                    'context_switches_prevented' => min($attempts, $total($prevented, 1, 6, $scale)),
                    'active_streak_users' => count($streak),
                    'mood_response_count' => $responses,
                    'average_mood_score' => $responses > 0 ? round($scoreSum / $responses, 2) : null,
                    'onboarding_completed' => count($onboardedToday),
                    'challenges_completed' => min($acceptances, $total($completed, 1, 2)),
                    'challenge_participants' => count($participants),
                    'blocking_members' => count($blocking),
                    'mood_responders' => count($mood),
                    'mood_distribution' => $distribution,
                    'goals_total' => $goalsTotal,
                    'goals_completed' => min($goalsTotal, $total($goalsDone, 1, 2)),
                    'screen_time_minutes' => $total($screen, 90, 420, $scale),
                    'group_sessions' => $groups === [] ? 0 : max(1, (int) ceil(count($groups) / 5)),
                    'group_participants' => count($groups),
                    'articles_assigned' => count($assigned),
                    'articles_saved' => $total($saved, 1, 2),
                ],
            ];
        }

        return $result;
    }

    /**
     * @param  list<array{date: string, sets: array<string, list<int>>, columns: array<string, mixed>}>  $generated
     */
    private function persist(Organization $organization, array $generated): void
    {
        $now = now('UTC');
        $keyId = OrganizationReportParticipant::currentFingerprintKeyId();
        $fingerprints = [];
        $buffer = [];
        $weeks = [];

        $flush = function () use (&$buffer): void {
            foreach (array_chunk($buffer, 1000) as $chunk) {
                DB::table('organization_report_participants')->insert($chunk);
            }
            $buffer = [];
        };

        foreach ($generated as $day) {
            $version = (string) Str::uuid();
            $weekStart = Carbon::parse($day['date'])->startOfWeek(Carbon::MONDAY)->toDateString();

            DB::table('organization_daily_metrics')->insert([
                ...$day['columns'],
                'mood_distribution' => json_encode($day['columns']['mood_distribution'], JSON_THROW_ON_ERROR),
                'organization_id' => $organization->id,
                'metric_date' => $day['date'],
                'report_version' => $version,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($day['sets'] as $metricKey => $userIds) {
                foreach ($userIds as $userId) {
                    $fingerprint = $fingerprints[$userId] ??= OrganizationReportParticipant::fingerprintFor($organization->id, $userId);
                    $buffer[] = [
                        'organization_id' => $organization->id,
                        'metric_key' => $metricKey,
                        'fingerprint_key_id' => $keyId,
                        'member_fingerprint' => $fingerprint,
                        'metric_date' => $day['date'],
                        'report_version' => $version,
                    ];

                    if ($metricKey === 'active_members') {
                        $weeks[$weekStart]['active'][$userId] = true;
                    }
                    if (! in_array($metricKey, ['onboarding_completed', 'eligible_members'], true)) {
                        $weeks[$weekStart]['participants'][$userId] = true;
                    }
                }
            }

            if (count($buffer) >= 5000) {
                $flush();
            }
        }
        $flush();

        $weeklyRows = [];
        foreach ($weeks as $weekStart => $sets) {
            $weeklyRows[] = [
                'organization_id' => $organization->id,
                'week_start' => $weekStart,
                'active_members' => count($sets['active'] ?? []),
                'distinct_participants' => count($sets['participants'] ?? []),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('organization_weekly_metrics')->insert($weeklyRows);
    }

    // ---------------------------------------------------------------------------------------------------
    // Safety checks
    // ---------------------------------------------------------------------------------------------------

    private function assertNoneExist(): void
    {
        foreach ($this->profiles() as $profile) {
            if (Organization::withTrashed()->where('slug', $profile['slug'])->exists()) {
                throw new RuntimeException("An organization with the slug \"{$profile['slug']}\" already exists. Run organization:reports:cleanup-demo first, or pass --reseed.");
            }
        }

        if (DB::table('users')->where('email', 'like', '%@'.self::EMAIL_DOMAIN)->exists()) {
            throw new RuntimeException('Users with @'.self::EMAIL_DOMAIN.' emails already exist. Run organization:reports:cleanup-demo first.');
        }
    }

    /**
     * Resolves exactly what cleanup may touch and refuses if anything is not provably demo data.
     *
     * @return array{organization_ids: list<int|string>, user_ids: list<int>, counts: array<string, int>}
     */
    private function cleanupScope(): array
    {
        $organizations = Organization::withTrashed()
            ->whereIn('slug', array_column($this->profiles(), 'slug'))
            ->get();

        foreach ($organizations as $organization) {
            if (! $organization->isDemoSeed()) {
                throw new RuntimeException("Organization \"{$organization->slug}\" has a demo slug but no demo_seed marker. Refusing to touch it.");
            }
        }

        $orgIds = $organizations->pluck('id')->all();
        $userIds = $organizations
            ->flatMap(fn (Organization $organization) => (array) ($organization->reporting_config['demo_user_ids'] ?? []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($userIds !== []) {
            $notDemo = DB::table('users')
                ->whereIn('id', $userIds)
                ->where('email', 'not like', '%@'.self::EMAIL_DOMAIN)
                ->count();
            if ($notDemo > 0) {
                throw new RuntimeException("{$notDemo} recorded demo users do not have an @".self::EMAIL_DOMAIN.' email. Refusing to delete users.');
            }

            $elsewhere = DB::table('organization_memberships')->whereIn('user_id', $userIds)->whereNotIn('organization_id', $orgIds)->count()
                + DB::table('organization_role_assignments')->whereIn('user_id', $userIds)->whereNotIn('organization_id', $orgIds)->count();
            if ($elsewhere > 0) {
                throw new RuntimeException('A demo user belongs to an organization that is not a demo organization. Refusing to delete users.');
            }
        }

        // Anyone the seed did not create (a real person who joined a demo organization, an invitation to a
        // real address) means the organization is no longer pure demo data: refuse rather than delete it.
        if ($orgIds !== []) {
            $strangers = DB::table('organization_memberships')->whereIn('organization_id', $orgIds)->whereNotIn('user_id', $userIds)->count()
                + DB::table('organization_role_assignments')->whereIn('organization_id', $orgIds)->whereNotIn('user_id', $userIds)->count();
            if ($strangers > 0) {
                throw new RuntimeException('A demo organization holds members or role holders that the seed did not create. Refusing to delete it.');
            }

            $realInvitations = DB::table('organization_invitations')
                ->whereIn('organization_id', $orgIds)
                ->where('email', 'not like', '%@'.self::EMAIL_DOMAIN)
                ->count();
            if ($realInvitations > 0) {
                throw new RuntimeException('A demo organization holds invitations to addresses outside @'.self::EMAIL_DOMAIN.'. Refusing to delete it.');
            }
        }

        $count = fn (string $table, string $column, array $ids): int => $ids === [] ? 0 : DB::table($table)->whereIn($column, $ids)->count();

        return [
            'organization_ids' => $orgIds,
            'user_ids' => $userIds,
            'counts' => [
                'organizations' => count($orgIds),
                'users' => $userIds === [] ? 0 : DB::table('users')->whereIn('id', $userIds)->count(),
                'dashboard_accounts' => $count('organization_dashboard_accounts', 'user_id', $userIds),
                'memberships' => $count('organization_memberships', 'organization_id', $orgIds),
                'role_assignments' => $count('organization_role_assignments', 'organization_id', $orgIds),
                'invitations' => $count('organization_invitations', 'organization_id', $orgIds),
                'baselines' => $count('organization_baselines', 'organization_id', $orgIds),
                'daily_metrics' => $count('organization_daily_metrics', 'organization_id', $orgIds),
                'weekly_metrics' => $count('organization_weekly_metrics', 'organization_id', $orgIds),
                'participants' => $count('organization_report_participants', 'organization_id', $orgIds),
            ],
        ];
    }
}
