<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_downloads', function (Blueprint $table) {
            $table->id();

            // The report date in Pacific Time, as Apple defines it. One row per day.
            $table->date('date')->unique();

            // Same format as Apple's Units field, DECIMAL(18,2). Signed, because refunds are negative.
            $table->decimal('downloads', 18, 2);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_downloads');
    }
};
