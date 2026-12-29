<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Farm areas the System Administrator has switched off. No row means the area is on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('switched_off_areas', function (Blueprint $table) {
            $table->string('code', 40)->primary();
            $table->foreignId('switched_off_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('switched_off_areas');
    }
};
