<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'archived_at'], 'org_teams_org_archived_idx');
        });

        Schema::create('organization_team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_team_id')->constrained('organization_teams')->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 24)->default('member');
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamps();

            $table->unique(['organization_team_id', 'user_id'], 'org_team_members_team_user_unique');
            $table->index(['organization_id', 'user_id'], 'org_team_members_org_user_idx');
        });

        Schema::create('organization_team_focus_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('organization_team_id')->constrained('organization_teams')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('urgent_contact_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('activity_id')->constrained('activities')->restrictOnDelete();
            $table->string('title', 120)->nullable();
            $table->string('status', 20)->default('active');
            $table->string('phase', 20)->default('focus');
            $table->unsignedSmallInteger('focus_duration_minutes')->default(45);
            $table->unsignedSmallInteger('activity_duration_minutes')->default(15);
            $table->timestamp('started_at');
            $table->timestamp('focus_ends_at');
            $table->timestamp('activity_started_at')->nullable();
            $table->timestamp('activity_ends_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'org_team_focus_org_status_idx');
            $table->index(['organization_team_id', 'status'], 'org_team_focus_team_status_idx');
            $table->index(['status', 'phase', 'focus_ends_at'], 'org_team_focus_phase_focus_ends_idx');
            $table->index(['status', 'phase', 'activity_ends_at'], 'org_team_focus_phase_act_ends_idx');
        });

        Schema::create('organization_team_focus_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('focus_session_id')
                ->constrained('organization_team_focus_sessions')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 24)->default('participant');
            $table->string('status', 24)->default('notified');
            $table->boolean('notifications_silenced')->default(false);
            $table->string('dnd_mode', 24)->default('pending');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['focus_session_id', 'user_id'], 'org_team_focus_part_session_user_unique');
            $table->index(['user_id', 'status'], 'org_team_focus_part_user_status_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX org_teams_org_name_active_unique ON organization_teams (organization_id, LOWER(name)) WHERE deleted_at IS NULL");
            DB::statement("ALTER TABLE organization_team_members ADD CONSTRAINT org_team_members_role_check CHECK (role IN ('leader', 'member'))");
            DB::statement("ALTER TABLE organization_team_focus_sessions ADD CONSTRAINT org_team_focus_status_check CHECK (status IN ('active', 'completed', 'cancelled'))");
            DB::statement("ALTER TABLE organization_team_focus_sessions ADD CONSTRAINT org_team_focus_phase_check CHECK (phase IN ('focus', 'activity', 'completed', 'cancelled'))");
            DB::statement("CREATE UNIQUE INDEX org_team_focus_one_active_per_team ON organization_team_focus_sessions (organization_team_id) WHERE status = 'active'");
            DB::statement("ALTER TABLE organization_team_focus_participants ADD CONSTRAINT org_team_focus_part_role_check CHECK (role IN ('participant', 'urgent_contact'))");
            DB::statement("ALTER TABLE organization_team_focus_participants ADD CONSTRAINT org_team_focus_part_status_check CHECK (status IN ('notified', 'active', 'disconnected', 'left', 'completed'))");
            DB::statement("ALTER TABLE organization_team_focus_participants ADD CONSTRAINT org_team_focus_part_dnd_check CHECK (dnd_mode IN ('pending', 'auto_mobile', 'manual_acknowledged', 'exempt_urgent_contact'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_team_focus_participants');
        Schema::dropIfExists('organization_team_focus_sessions');
        Schema::dropIfExists('organization_team_members');
        Schema::dropIfExists('organization_teams');
    }
};
