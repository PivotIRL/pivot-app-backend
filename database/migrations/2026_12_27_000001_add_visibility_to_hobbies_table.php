<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hobbies', function (Blueprint $table) {
            $table->string('visibility', 32)->default('public')->after('active');
            $table->index(['active', 'visibility'], 'hobbies_active_visibility_idx');
        });
    }

    public function down(): void
    {
        Schema::table('hobbies', function (Blueprint $table) {
            $table->dropIndex('hobbies_active_visibility_idx');
            $table->dropColumn('visibility');
        });
    }
};
