<?php

namespace App\Console\Commands;

use App\Models\AppDownload;
use App\Services\AppStoreConnectService;
use App\Support\AppStoreSalesReportParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FetchAppDownloads extends Command
{
    /** Apple keeps daily sales reports for one year. */
    private const MAX_DAYS = 365;

    protected $signature = 'downloads:fetch {--days=7 : How many past days to read (1 to 365)}';

    protected $description = 'Save first-time iOS app downloads from App Store Connect sales reports';

    public function handle(AppStoreConnectService $appStore): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => self::MAX_DAYS],
        ]);

        if ($days === false) {
            $this->error('--days must be a whole number from 1 to '.self::MAX_DAYS.'.');

            return self::INVALID;
        }

        $appId = (string) config('services.app_store_connect.app_id');

        // Problems that would fail every date are reported once, before any request.
        try {
            foreach (['app_id', 'vendor_number'] as $setting) {
                if ((string) config("services.app_store_connect.{$setting}") === '') {
                    throw new RuntimeException("App Store Connect setting [{$setting}] is not configured.");
                }
            }

            $appStore->token();
        } catch (RuntimeException $exception) {
            return $this->stop($exception->getMessage());
        }

        // Apple's report dates are Pacific Time. Today's report does not exist yet.
        $today = now('America/Los_Angeles')->startOfDay();
        $saved = 0;
        $unavailable = 0;
        $failed = 0;

        for ($daysAgo = 1; $daysAgo <= $days; $daysAgo++) {
            $date = $today->copy()->subDays($daysAgo)->toDateString();

            try {
                $report = $appStore->dailySalesReport($date);
                $downloads = $report === null ? null : AppStoreSalesReportParser::firstTimeDownloads($report, $appId);
            } catch (RuntimeException $exception) {
                if (in_array($exception->getCode(), [401, 403], true)) {
                    return $this->stop($exception->getMessage().' Check the API key and its role.');
                }

                $failed++;
                $this->error("{$date}: {$exception->getMessage()}");
                Log::warning('App downloads: a report could not be processed.', [
                    'date' => $date,
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }

            // No report: leave the day as it is. Nothing is invented and nothing saved is removed.
            if ($downloads === null) {
                $unavailable++;
                $this->line("{$date}: no report");

                continue;
            }

            // Database errors are deliberately not caught: they would affect every date.
            AppDownload::updateOrCreate(['date' => $date], ['downloads' => $downloads]);
            $saved++;
            $this->line("{$date}: {$downloads}");
        }

        $this->info("Saved: {$saved}. No report: {$unavailable}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function stop(string $message): int
    {
        $this->error($message);
        Log::error('App downloads: the import stopped.', ['error' => $message]);

        return self::FAILURE;
    }
}
