<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_team_focus_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('urgent_contact_user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('organization_team_focus_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('urgent_contact_user_id')->nullable(false)->change();
        });
    }
};
