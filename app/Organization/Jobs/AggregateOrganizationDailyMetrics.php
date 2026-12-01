<?php

namespace App\Organization\Jobs;

use App\Organization\Services\OrganizationMetricsAggregator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AggregateOrganizationDailyMetrics implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(OrganizationMetricsAggregator $aggregator): void
    {
        $aggregator->aggregateDate(now()->subDay());
    }
}
