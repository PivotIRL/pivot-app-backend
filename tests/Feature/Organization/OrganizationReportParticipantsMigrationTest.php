<?php

namespace Tests\Feature\Organization;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationReportParticipantsMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_migration_adds_and_removes_bigint_participant_table_and_report_version(): void
    {
        $migration = require app_path('Organization/Database/Migrations/2026_12_09_000001_create_organization_report_participants_table.php');

        Schema::dropIfExists('organization_report_participants');
        Schema::table('organization_daily_metrics', function (Blueprint $table) {
            $table->dropColumn('report_version');
        });

        $migration->up();

        $organizationIdType = DB::table('information_schema.columns')
            ->whereRaw('table_schema = current_schema()')
            ->where('table_name', 'organization_report_participants')
            ->where('column_name', 'organization_id')
            ->value('data_type');
        $this->assertSame('bigint', $organizationIdType);
        $this->assertTrue(Schema::hasColumn('organization_daily_metrics', 'report_version'));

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
                  AND tc.table_name = 'organization_report_participants'
                  AND kcu.column_name = 'organization_id'
            SQL,
        );
        $this->assertNotNull($foreignKey);
        $this->assertSame('organizations', $foreignKey->table_name);
        $this->assertSame('id', $foreignKey->column_name);

        $migration->down();

        $this->assertFalse(Schema::hasTable('organization_report_participants'));
        $this->assertFalse(Schema::hasColumn('organization_daily_metrics', 'report_version'));
    }
}
