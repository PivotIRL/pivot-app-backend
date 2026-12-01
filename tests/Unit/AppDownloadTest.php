<?php

namespace Tests\Unit;

use App\Models\AppDownload;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Checks the model and the SQL the migration would produce. Nothing connects to or changes a database. */
class AppDownloadTest extends TestCase
{
    public function test_model_uses_the_new_table_and_only_allows_date_and_downloads(): void
    {
        $model = new AppDownload(['id' => 99, 'date' => '2026-11-01', 'downloads' => 5]);

        $this->assertSame('app_downloads', $model->getTable());
        $this->assertSame(['date', 'downloads'], $model->getFillable());
        $this->assertNull($model->id);
        $this->assertSame('2026-11-01', $model->date);
    }

    public function test_downloads_keeps_two_decimals_and_negative_values(): void
    {
        foreach ([[5, '5.00'], [2.75, '2.75'], [0, '0.00'], [-1, '-1.00'], [-0.5, '-0.50']] as [$given, $stored]) {
            $this->assertSame($stored, (new AppDownload(['downloads' => $given]))->downloads);
        }
    }

    public function test_migration_creates_a_unique_date_and_a_decimal_downloads_column(): void
    {
        // A connection that fails if anything tries to open it.
        $connection = new PostgresConnection(fn () => throw new RuntimeException('No database in this test.'));
        $connection->useDefaultSchemaGrammar();
        $statements = [];

        Schema::shouldReceive('create')->once()->andReturnUsing(
            function (string $table, callable $define) use ($connection, &$statements) {
                $blueprint = new Blueprint($connection, $table);
                $blueprint->create();
                $define($blueprint);
                $statements = $blueprint->toSql();
            }
        );

        (require database_path('migrations/2026_11_30_000001_create_app_downloads_table.php'))->up();

        $sql = implode(";\n", $statements);
        $this->assertStringStartsWith('create table "app_downloads"', $sql);
        $this->assertStringContainsString('"date" date not null', $sql);
        $this->assertStringContainsString('"downloads" decimal(18, 2) not null', $sql);
        $this->assertStringContainsString('unique ("date")', $sql);
    }
}
