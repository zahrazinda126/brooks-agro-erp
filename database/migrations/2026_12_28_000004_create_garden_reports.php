<?php

use Database\Seeders\AgronomistRoleSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The agronomist's daily, monthly and quarterly reports to the Production Manager. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('garden_reports', function (Blueprint $table) {
            $table->id();
            $table->string('period_type', 12);                 // daily, monthly, quarterly
            $table->date('period_start');
            $table->date('period_end');
            $table->text('summary');
            $table->text('activities')->nullable();
            $table->text('challenges')->nullable();
            $table->text('recommendations')->nullable();
            $table->string('status', 12)->default('draft');    // draft, submitted, returned, accepted
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->unique(['period_type', 'period_start']);   // one report for each day, month or quarter
            $table->index(['period_start', 'period_end']);
        });

        // Also gives the Production Manager the garden pages where they were missed.
        (new AgronomistRoleSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('garden_reports');
    }
};
