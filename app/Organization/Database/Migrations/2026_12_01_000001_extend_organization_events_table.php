<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds five columns to the Organization Hub's organization_events table (2026_11_29_000001). It never creates the
 * table and does not change any existing column, index, foreign key or the RSVP table. New columns have defaults,
 * so rows already in the table, and any writer that does not know the new columns, keep working:
 *
 *   category  other
 *   format    in_person, then derived below from the row's location and meeting link
 *   capacity  null
 *   image_path  null
 *   status    published  (visibility is still controlled by is_active, exactly as before)
 *
 * After the columns exist, only the new format column is filled in for existing rows, from their location and link.
 * No existing Hub column or value is changed: a NULL ends_at stays NULL.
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
    }

    public function down(): void
    {
        Schema::table('organization_events', function (Blueprint $table) {
            $table->dropColumn(['category', 'format', 'capacity', 'image_path', 'status']);
        });
    }
};
