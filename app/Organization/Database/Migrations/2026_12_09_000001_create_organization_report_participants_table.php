<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_report_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('metric_key', 64);
            $table->char('fingerprint_key_id', 64);
            $table->char('member_fingerprint', 64);
            $table->date('metric_date');
            $table->uuid('report_version');

            $table->unique(
                ['organization_id', 'metric_key', 'fingerprint_key_id', 'member_fingerprint', 'metric_date', 'report_version'],
                'org_report_participants_member_day_unique',
            );
            $table->index(
                ['organization_id', 'metric_date', 'report_version', 'fingerprint_key_id', 'metric_key'],
                'org_report_participants_range_index',
            );
        });

        Schema::table('organization_daily_metrics', function (Blueprint $table) {
            $table->uuid('report_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_report_participants');

        Schema::table('organization_daily_metrics', function (Blueprint $table) {
            $table->dropColumn('report_version');
        });
    }
};
