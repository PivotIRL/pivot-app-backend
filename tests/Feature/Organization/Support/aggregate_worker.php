<?php

/*
| One organization/date aggregation in its own PHP process, used by
| OrganizationMetricsAggregatorConcurrencyTest to create real parallel load.
|
| php aggregate_worker.php <organization_id> <metric_date> <start_at>
*/

use App\Organization\Models\Organization;
use App\Organization\Services\OrganizationMetricsAggregator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;

require __DIR__.'/../../../../vendor/autoload.php';

$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = (string) config('database.default');
ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

[, $organizationId, $date, $startAt] = $argv;
DB::connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(500);
}

$organization = Organization::query()->findOrFail($organizationId);
$metric = app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($organization, Carbon::parse($date));

echo $metric->report_version;
