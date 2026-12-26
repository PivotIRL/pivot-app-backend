<?php

use App\Models\Activity;
use App\Organization\Jobs\ActivateOrganizationContracts;
use App\Organization\Jobs\AggregateOrganizationDailyMetrics;
use App\Organization\Jobs\ExpireOrganizationContracts;
use App\Organization\Jobs\PurgeExpiredOrganizationMetrics;
use App\Organization\Jobs\ReconcileOrganizationSeats;
use App\Support\InstructionFormatter;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('activities:normalize-instructions', function () {
    $updated = 0;

    Activity::query()
        ->whereNotNull('instruction')
        ->chunkById(500, function ($activities) use (&$updated) {
            foreach ($activities as $activity) {
                $normalized = InstructionFormatter::normalize($activity->instruction);

                if ($normalized !== $activity->instruction) {
                    $activity->instruction = $normalized;
                    $activity->save();
                    $updated++;
                }
            }
        });

    $this->info("Normalized instructions for {$updated} activities.");
})->purpose('Normalize activities instruction text format and fix common key/format issues.');

// Aggregate yesterday's organization metrics BEFORE raw logs > 30 days are purged.
// Both use their own 'reports' queue: a worker must run with --queue=reports, or neither is ever processed.
Schedule::job(new AggregateOrganizationDailyMetrics, 'reports')->dailyAt('00:30');
Schedule::job(new PurgeExpiredOrganizationMetrics, 'reports')->dailyAt('01:00');
// TEMPORARY PAUSE (safety): app:purge-old-usage-logs is not scheduled. Nothing yet guarantees that a date was
// aggregated before its raw logs are deleted, and deleted raw logs cannot be rebuilt. While paused, raw logs are
// kept longer than 30 days. Do not run the command by hand. Restore the schedule only once the purge checks that
// aggregation succeeded for the dates it would delete.
Schedule::command('notifications:send-engagement')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('notifications:send-global')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::command('organization:advance-focus-sessions')->everyMinute()->withoutOverlapping();
Schedule::job(new ExpireOrganizationContracts)->daily();
Schedule::job(new ActivateOrganizationContracts)->daily();
Schedule::job(new ReconcileOrganizationSeats)->daily();

Artisan::command('membership:cancel-lifetime-renewals', function () {
    \Illuminate\Support\Facades\DB::table('lifetime_renewal_cancellations as c')
        ->join('membership_attempts as a', function ($join) {
            $join->on('c.checkout_key', '=', 'a.idempotency_key')->on('c.user_id', '=', 'a.user_id');
        })->where('a.operation', 'change')->where('a.status', 'completed')->where('c.status', '!=', 'completed')
        ->where(fn ($q) => $q->whereNull('c.next_attempt_at')->orWhere('c.next_attempt_at', '<=', now()))
        ->select('c.id')->distinct()->orderBy('c.id')->limit(100)->get()
        ->each(fn ($row) => \App\Jobs\StopRenewalAfterLifetime::dispatch($row->id));
})->purpose('Retry renewal cancellation only after verified Lifetime checkout completion');
Schedule::command('membership:cancel-lifetime-renewals')->everyMinute()->withoutOverlapping();
