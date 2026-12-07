<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_workshops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('title', 120);
            $table->text('description');
            $table->string('facilitator_name', 120);
            $table->string('format', 20);
            $table->string('location')->nullable();
            $table->string('meeting_url', 2048)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedInteger('capacity');
            $table->string('image_path')->nullable();
            $table->string('status', 20);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'status', 'starts_at']);
            $table->index(['organization_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_workshops');
    }
};
