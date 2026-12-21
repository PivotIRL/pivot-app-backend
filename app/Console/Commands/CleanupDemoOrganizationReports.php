<?php

namespace App\Console\Commands;

use App\Organization\Services\DemoOrganizationReportData;
use App\Organization\Support\DemoSeedGuard;
use Illuminate\Console\Command;
use RuntimeException;

class CleanupDemoOrganizationReports extends Command
{
    protected $signature = 'organization:reports:cleanup-demo
        {--execute : Delete the data. Without it the command only prints what it would delete}
        {--confirm-database= : The database name shown in the target summary}
        {--staging-confirmed : Needed when APP_ENV is production on the Staging server}';

    protected $description = 'Delete the demo report organizations and everything organization:reports:seed-demo created for them';

    public function handle(DemoOrganizationReportData $demo): int
    {
        $target = DemoSeedGuard::target();
        $this->line('Target: environment='.$target['environment'].' driver='.$target['driver'].' host='.$target['host'].' port='.$target['port'].' database='.$target['database'].' target='.$target['target']);

        try {
            $plan = $demo->cleanupPlan();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Would delete: '.collect($plan)->map(fn ($value, $name) => "{$name}={$value}")->implode(' '));

        if (! $this->option('execute')) {
            $this->info('Dry run: nothing was deleted. Add --execute (and the confirmations) to delete.');

            return self::SUCCESS;
        }

        $refusals = DemoSeedGuard::refusals($this->option('confirm-database') ?: null, (bool) $this->option('staging-confirmed'));
        if ($refusals !== []) {
            foreach ($refusals as $reason) {
                $this->error($reason);
            }

            return self::FAILURE;
        }

        try {
            $deleted = $demo->cleanup();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Deleted: '.collect($deleted)->map(fn ($value, $name) => "{$name}={$value}")->implode(' '));

        return self::SUCCESS;
    }
}
