<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per dashboard account: a new code replaces the old one, and a used, locked or expired
        // code is deleted. Only a keyed hash is stored, never the code. Index and constraint names are
        // spelled out because the generated ones would be too long for PostgreSQL.
        Schema::create('organization_dashboard_reset_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')
                ->unique('org_dash_reset_codes_account_unique')
                ->constrained('organization_dashboard_accounts', 'id', 'org_dash_reset_codes_account_fk')
                ->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_dashboard_reset_codes');
    }
};
