<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('app_categories_configured')->default(false);
            $table->boolean('focus_categories_configured')->default(false);
        });

        Schema::create('organization_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('hobby_id')->constrained('hobbies')->cascadeOnDelete();
            $table->string('scope', 32)->default('app');
            $table->timestamps();

            $table->unique(['organization_id', 'hobby_id', 'scope'], 'org_categories_org_hobby_scope_unique');
            $table->index(['organization_id', 'scope'], 'org_categories_org_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_categories');

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['app_categories_configured', 'focus_categories_configured']);
        });
    }
};
