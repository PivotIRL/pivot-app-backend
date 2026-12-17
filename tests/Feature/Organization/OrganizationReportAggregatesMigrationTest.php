<?php

namespace Tests\Feature\Organization;

use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDailyMetric;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationReportAggregatesMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_migration_adds_daily_columns_weekly_table_uniqueness_and_preserves_existing_data(): void
    {
        $organization = Organization::factory()->create();
        $day = now()->utc()->subDay()->toDateString();
        $daily = OrganizationDailyMetric::query()->create([
            'organization_id' => $organization->id,
            'metric_date' => $day,
            'eligible_members' => 20,
            'active_members' => 18,
            'focus_minutes' => 600,
        ]);

        $this->dropTaskSevenSchema();
        $migration = require app_path('Organization/Database/Migrations/2026_12_10_000001_add_missing_organization_report_aggregates_table.php');
        $migration->up();

        $expectedTypes = [
            'challenges_completed' => 'integer',
            'challenge_participants' => 'integer',
            'blocking_members' => 'integer',
            'mood_responders' => 'integer',
            'mood_distribution' => 'jsonb',
            'goals_total' => 'integer',
            'goals_completed' => 'integer',
            'screen_time_minutes' => 'bigint',
            'group_sessions' => 'integer',
            'group_participants' => 'integer',
            'articles_assigned' => 'integer',
            'articles_saved' => 'integer',
        ];

        foreach ($expectedTypes as $column => $expectedType) {
            $actualType = DB::table('information_schema.columns')
                ->whereRaw('table_schema = current_schema()')
                ->where('table_name', 'organization_daily_metrics')
                ->where('column_name', $column)
                ->value('data_type');
            $this->assertSame($expectedType, $actualType, $column);
            $this->assertSame(
                'YES',
                DB::table('information_schema.columns')
                    ->whereRaw('table_schema = current_schema()')
                    ->where('table_name', 'organization_daily_metrics')
                    ->where('column_name', $column)
                    ->value('is_nullable'),
                $column.' must be nullable',
            );
        }

        $this->assertTrue(Schema::hasTable('organization_weekly_metrics'));
        foreach ([
            'id',
            'organization_id',
            'week_start',
            'active_members',
            'distinct_participants',
            'created_at',
            'updated_at',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('organization_weekly_metrics', $column));
        }

        $foreignKey = DB::selectOne(
            <<<'SQL'
                SELECT ccu.table_name, ccu.column_name
                FROM information_schema.table_constraints AS tc
                JOIN information_schema.key_column_usage AS kcu
                  ON tc.constraint_catalog = kcu.constraint_catalog
                 AND tc.constraint_schema = kcu.constraint_schema
                 AND tc.constraint_name = kcu.constraint_name
                JOIN information_schema.constraint_column_usage AS ccu
                  ON tc.constraint_catalog = ccu.constraint_catalog
                 AND tc.constraint_schema = ccu.constraint_schema
                 AND tc.constraint_name = ccu.constraint_name
                WHERE tc.constraint_type = 'FOREIGN KEY'
                  AND tc.table_schema = current_schema()
                  AND tc.table_name = 'organization_weekly_metrics'
                  AND kcu.column_name = 'organization_id'
            SQL,
        );
        $this->assertNotNull($foreignKey);
        $this->assertSame('organizations', $foreignKey->table_name);
        $this->assertSame('id', $foreignKey->column_name);

        $organizationIdType = DB::table('information_schema.columns')
            ->whereRaw('table_schema = current_schema()')
            ->where('table_name', 'organization_weekly_metrics')
            ->where('column_name', 'organization_id')
            ->value('data_type');
        $this->assertSame('bigint', $organizationIdType);

        DB::table('organization_weekly_metrics')->insert([
            'organization_id' => $organization->id,
            'week_start' => '2026-12-07',
            'active_members' => 20,
            'distinct_participants' => 18,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::transaction(function () use ($organization) {
                DB::table('organization_weekly_metrics')->insert([
                    'organization_id' => $organization->id,
                    'week_start' => '2026-12-07',
                    'active_members' => 21,
                    'distinct_participants' => 19,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
            $this->fail('Duplicate organization/week rows must be rejected.');
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            $this->assertTrue(true);
        }

        $preserved = OrganizationDailyMetric::query()->findOrFail($daily->id);
        $this->assertSame(20, $preserved->eligible_members);
        $this->assertSame(18, $preserved->active_members);
        $this->assertSame(600, $preserved->focus_minutes);
        $this->assertTrue(Schema::hasTable('organization_report_participants'));
        $this->assertTrue(Schema::hasColumn('organization_daily_metrics', 'report_version'));
        $this->assertTrue(Schema::hasColumn('organization_daily_metrics', 'eligible_members'));
    }

    public function test_migration_down_removes_only_task_seven_schema_additions(): void
    {
        $organization = Organization::factory()->create();
        OrganizationDailyMetric::query()->create([
            'organization_id' => $organization->id,
            'metric_date' => now()->utc()->subDay()->toDateString(),
            'eligible_members' => 20,
            'active_members' => 20,
            'focus_minutes' => 300,
        ]);

        $migration = require app_path('Organization/Database/Migrations/2026_12_10_000001_add_missing_organization_report_aggregates_table.php');
        $migration->down();

        $this->assertFalse(Schema::hasTable('organization_weekly_metrics'));
        foreach ([ 
            'challenges_completed',
            'challenge_participants',
            'blocking_members',
            'mood_responders',
            'mood_distribution',
            'goals_total',
            'goals_completed',
            'screen_time_minutes',
            'group_sessions',
            'group_participants',
            'articles_assigned',
            'articles_saved',
        ] as $column) {
            $this->assertFalse(Schema::hasColumn('organization_daily_metrics', $column));
        }

        $this->assertSame(20, (int) DB::table('organization_daily_metrics')->value('eligible_members'));
        $this->assertSame(20, (int) DB::table('organization_daily_metrics')->value('active_members'));
        $this->assertSame(300, (int) DB::table('organization_daily_metrics')->value('focus_minutes'));
        $this->assertTrue(Schema::hasTable('organization_report_participants'));
        $this->assertTrue(Schema::hasColumn('organization_daily_metrics', 'report_version'));
        $this->assertTrue(Schema::hasTable('organization_daily_metrics'));
    }

    private function dropTaskSevenSchema(): void
    {
        Schema::dropIfExists('organization_weekly_metrics');

        Schema::table('organization_daily_metrics', function (Blueprint $table) {
            $table->dropColumn([
                'challenges_completed',
                'challenge_participants',
                'blocking_members',
                'mood_responders',
                'mood_distribution',
                'goals_total',
                'goals_completed',
                'screen_time_minutes',
                'group_sessions',
                'group_participants',
                'articles_assigned',
                'articles_saved',
            ]);
        });
    }
}
