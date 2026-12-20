<?php

namespace App\Console\Commands;

use App\Organization\Exceptions\DemoSeedVerificationFailedException;
use App\Organization\Services\DemoOrganizationReportData;
use App\Organization\Support\DemoSeedGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SeedDemoOrganizationReports extends Command
{
    protected $signature = 'organization:reports:seed-demo
        {--days=365 : Complete UTC days of history, ending yesterday (7-400)}
        {--execute : Write the data. Without it the command only prints what it would do}
        {--reseed : Remove the existing demo organizations first (only those)}
        {--confirm-database= : The database name shown in the target summary}
        {--staging-confirmed : Needed when APP_ENV is production on the Staging server}';

    protected $description = 'Create two demo organizations (42 and 12 members) with a year of report data, for trying the report APIs';

    public function handle(DemoOrganizationReportData $demo): int
    {
        $days = (int) $this->option('days');
        if ($days < 7 || $days > 400) {
            $this->error('--days must be between 7 and 400.');

            return self::FAILURE;
        }

        $target = DemoSeedGuard::target();
        $this->line('Target: environment='.$target['environment'].' driver='.$target['driver'].' host='.$target['host'].' port='.$target['port'].' database='.$target['database'].' target='.$target['target']);

        $plan = $demo->plan($days);
        foreach ($plan as $key => $counts) {
            $this->line("  {$key}: ".collect($counts)->map(fn ($value, $name) => "{$name}={$value}")->implode(' '));
        }

        if (! $this->option('execute')) {
            $this->info('Dry run: nothing was written. Add --execute (and the confirmations) to write.');

            return self::SUCCESS;
        }

        $refusals = DemoSeedGuard::refusals($this->option('confirm-database') ?: null, (bool) $this->option('staging-confirmed'));
        if ($refusals !== []) {
            foreach ($refusals as $reason) {
                $this->error($reason);
            }

            return self::FAILURE;
        }

        // Cleanup (--reseed), seeding and verification share one transaction: if anything fails, including
        // a consistency check, every change is rolled back and the previous state (any old demo data) stays.
        $removed = null;

        try {
            $result = DB::transaction(function () use ($demo, $days, &$removed) {
                if ($this->option('reseed')) {
                    $removed = $demo->cleanup();
                }

                $seeded = $demo->seed($days);

                $problems = [];
                foreach ($seeded['organizations'] as $key => $organization) {
                    foreach ($demo->verify($organization->fresh()) as $problem) {
                        $problems[] = "{$key}: {$problem}";
                    }
                }

                if ($problems !== []) {
                    throw new DemoSeedVerificationFailedException($problems);
                }

                return $seeded;
            });
        } catch (DemoSeedVerificationFailedException $exception) {
            $this->error($exception->getMessage());
            foreach (array_slice($exception->problems, 0, 20) as $problem) {
                $this->error('  '.$problem);
            }
            $this->error('The transaction was rolled back. No demo data was added or removed.');

            return self::FAILURE;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        // Only reached after the commit.
        if ($removed !== null) {
            $this->line('Removed existing demo data: '.collect($removed)->map(fn ($value, $name) => "{$name}={$value}")->implode(' '));
        }

        foreach ($result['organizations'] as $key => $organization) {
            $this->line("Organization {$key}: id={$organization->id} slug={$organization->slug} package={$organization->package_code->value}");
            $this->info('  consistency checks passed');
        }

        $this->newLine();
        $this->warn('Temporary test accounts (shown once, not stored anywhere readable). Dashboard and mobile sign-in use the same email and password:');
        foreach ($result['accounts'] as $email => $password) {
            $this->line("  {$email}  {$password}");
        }

        return self::SUCCESS;
    }
}
