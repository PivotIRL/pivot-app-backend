<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PurgeOldAppLogs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:purge-old-usage-logs {--days=30 : Number of days to retain logs}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Disabled: raw app logs are kept until historical membership can be proven.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->error('deletion_disabled: raw logs are kept until historical membership can be proven. Nothing was deleted.');

        return Command::FAILURE;
    }
}
