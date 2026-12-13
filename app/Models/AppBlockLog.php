<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class AppBlockLog extends Model
{
    use HasFactory;

    protected $table = 'app_block_logs';

    protected $fillable = [
        'user_id',
        'event_type',
        'app_name',
        'package_name',
        'blocked_at',
        'released_at',
        'attempted',
        'success',
        'time_saved_minutes',
    ];

    protected $casts = [
        'blocked_at' => 'datetime',
        'released_at' => 'datetime',
        'attempted' => 'boolean',
        'success' => 'boolean',
        'time_saved_minutes' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Total app-block saved minutes for the given query, counted once per blocking event.
     *
     * AppBlockLogService::storeBatch() writes one row per app in a blocking event but repeats
     * the event-level time_saved_minutes on every one of those rows, so summing the column
     * multiplies an event's minutes by the number of apps that event blocked. The table carries
     * no event identifier, so an event is identified by the composite key the reports already
     * use: user_id, blocked_at, event_type and released_at. Taking MAX() per group and summing
     * the groups is the SQL form of the "maximum saved minutes per event" rule in
     * UserUsageReportService::timeReclaimedReport() and OrganizationMetricsAggregator, and
     * grouping on user_id keeps different users' events from ever being merged.
     *
     * @param  Builder<AppBlockLog>  $query  Any app-block-log query; its filters are preserved.
     */
    public static function reclaimedMinutesFor(Builder $query): int
    {
        $events = $query->toBase()
            ->select([])
            ->selectRaw('MAX(time_saved_minutes) AS event_minutes')
            ->groupBy('user_id', 'blocked_at', 'event_type', 'released_at');

        return (int) DB::query()->fromSub($events, 'block_events')->sum('event_minutes');
    }
}
