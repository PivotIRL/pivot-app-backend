<?php

/*
| One password-reset-code action in its own PHP process, used by OrganizationDashboardResetCodeConcurrencyTest
| to create real parallel load.
|
| php reset_code_worker.php confirm <email> <code> <start_at>
| php reset_code_worker.php issue   <account_id> <start_at>
|
| Every worker connects first and then waits until <start_at> (unix time, float), so all actions hit the
| database at the same moment. Prints OK / INVALID for confirm and ISSUED / SKIPPED for issue.
*/

use App\Organization\Exceptions\OrganizationDashboardAuthException;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Services\OrganizationDashboardResetCodeService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../../vendor/autoload.php';

$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $mode, $target, $argument, $startAt] = array_pad($argv, 5, null);

// The "issue" mode has no third argument, so its start time is the third value.
if ($mode === 'issue') {
    $startAt = $argument;
}

$service = app(OrganizationDashboardResetCodeService::class);
$account = $mode === 'issue' ? OrganizationDashboardAccount::findOrFail((int) $target) : null;
DB::connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(500);
}

try {
    if ($mode === 'issue') {
        echo $service->issue($account) === null ? 'SKIPPED' : 'ISSUED';
    } else {
        $service->confirm($target, $argument, 'Another-Pass-456!');
        echo 'OK';
    }
} catch (OrganizationDashboardAuthException) {
    echo 'INVALID';
}
