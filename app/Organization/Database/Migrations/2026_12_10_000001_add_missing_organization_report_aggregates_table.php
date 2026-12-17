<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_daily_metrics', function (Blueprint $table) {
            $table->unsignedInteger('challenges_completed')->nullable();
            $table->unsignedInteger('challenge_participants')->nullable();
            $table->unsignedInteger('blocking_members')->nullable();
            $table->unsignedInteger('mood_responders')->nullable();
            $table->jsonb('mood_distribution')->nullable();
            $table->unsignedInteger('goals_total')->nullable();
            $table->unsignedInteger('goals_completed')->nullable();
            $table->unsignedBigInteger('screen_time_minutes')->nullable();
            $table->unsignedInteger('group_sessions')->nullable();
            $table->unsignedInteger('group_participants')->nullable();
            $table->unsignedInteger('articles_assigned')->nullable();
            $table->unsignedInteger('articles_saved')->nullable();
        });

        Schema::create('organization_weekly_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->date('week_start');
            $table->unsignedInteger('active_members')->default(0);
            $table->unsignedInteger('distinct_participants')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'week_start'], 'org_weekly_metrics_org_week_unique');
            $table->index('week_start');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_weekly_metrics');

        Schema::table('organization_daily_metrics', function (Blueprint $table) {
            $table->dropColumn([
                'challenges_completed',
                'challenge_participants',
                'blocking_members',
                'mood_responders',
                'mood_distribution',
                'goals_total',
                'goals_completed',
                'screen_time_minutes',
                'group_sessions',
                'group_participants',
                'articles_assigned',
                'articles_saved',
            ]);
        });
    }
};
