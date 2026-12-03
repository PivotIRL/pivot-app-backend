<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Extends the Organization Hub's organization_events table (2026_11_29_000001) instead of creating a second one.
 * Existing rows, their RSVPs and the is_active flag are kept. New columns have defaults, so rows already in the
 * table, and any writer that does not know the new columns, keep working:
 *
 *   status    published  (visibility is still controlled by is_active, exactly as before)
 *   format    derived from the row's location and meeting link
 *   category  other
 *   ends_at   starts_at + 1 hour when it was empty
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_events', function (Blueprint $table) {
            $table->string('category', 20)->default('other')->after('description');
            $table->string('format', 20)->default('in_person')->after('category');
            $table->unsignedInteger('capacity')->nullable()->after('ends_at');
            $table->string('image_path')->nullable()->after('capacity');
            $table->string('status', 20)->default('published')->after('image_path');
            $table->string('meeting_url', 2048)->nullable()->change();
            $table->index(['organization_id', 'status', 'starts_at'], 'org_events_org_status_starts_idx');
            $table->index(['organization_id', 'ends_at'], 'org_events_org_ends_idx');
        });

        $filled = fn ($query, string $column) => $query->whereNotNull($column)->where($column, '!=', '');
        $empty = fn ($query, string $column) => $query->where(fn ($q) => $q->whereNull($column)->orWhere($column, ''));

        DB::table('organization_events')
            ->where(fn ($q) => $filled($q, 'location'))
            ->where(fn ($q) => $filled($q, 'meeting_url'))
            ->update(['format' => 'hybrid']);

        DB::table('organization_events')
            ->where(fn ($q) => $empty($q, 'location'))
            ->where(fn ($q) => $filled($q, 'meeting_url'))
            ->update(['format' => 'online']);

        DB::table('organization_events')
            ->whereNull('ends_at')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('organization_events')->where('id', $row->id)->update([
                        'ends_at' => CarbonImmutable::parse($row->starts_at, 'UTC')->addHour(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('organization_events', function (Blueprint $table) {
            $table->dropIndex('org_events_org_status_starts_idx');
            $table->dropIndex('org_events_org_ends_idx');
            $table->dropColumn(['category', 'format', 'capacity', 'image_path', 'status']);
        });
    }
};
