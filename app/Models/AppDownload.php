<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** First-time iOS downloads for one Apple report date. */
class AppDownload extends Model
{
    protected $fillable = ['date', 'downloads'];

    // "date" stays a plain Y-m-d string, so updateOrCreate() matches the stored day exactly.
    protected $casts = [
        'downloads' => 'decimal:2',
    ];

    /**
     * Figures for the admin dashboard, read from this table only (never from Apple).
     *
     * A null figure means there is no data for it, which is different from zero downloads.
     * "Last 7 days" is the seven Pacific Time days before today, the same days the daily import reads.
     *
     * @return array{total: ?float, lastSevenDays: ?float, latestDate: ?string, from: string, to: string}
     */
    public static function dashboardSummary(): array
    {
        $today = now('America/Los_Angeles')->startOfDay();
        $summary = [
            'total' => null,
            'lastSevenDays' => null,
            'latestDate' => null,
            'from' => $today->copy()->subDays(7)->toDateString(),
            'to' => $today->copy()->subDay()->toDateString(),
        ];

        // Keeps the dashboard working if this code is deployed before the migration has run.
        if (! Schema::hasTable((new static)->getTable())) {
            return $summary;
        }

        $summary['latestDate'] = static::max('date');

        if ($summary['latestDate'] === null) {
            return $summary;
        }

        $summary['total'] = (float) static::sum('downloads');
        $recent = static::whereBetween('date', [$summary['from'], $summary['to']]);

        if ($recent->exists()) {
            $summary['lastSevenDays'] = (float) $recent->sum('downloads');
        }

        return $summary;
    }
}
