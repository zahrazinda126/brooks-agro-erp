<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | New litter (husks or wood shavings), followed from the order to the house floor. The purchase, the
 | receipt and the issue stay ordinary finance and store records; only the order itself is new.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('litter_orders', function (Blueprint $table) {
            $table->id();
            $table->string('litter_type', 20);         // husks | shavings
            $table->unsignedInteger('bags');
            $table->date('needed_on')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('waiting')->index(); // waiting | approved | rejected | cancelled
            $table->foreignId('ordered_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
        });
        Schema::table('inventory_movements', fn (Blueprint $table) => $table->foreignId('litter_order_id')->nullable()->constrained()->nullOnDelete());
        // 'laid' marks the task whose bags are new litter put down in a house.
        Schema::table('farm_task_types', fn (Blueprint $table) => $table->string('litter_step', 20)->nullable());
        DB::table('farm_task_types')->insertOrIgnore(['name' => 'Laying new litter', 'measure' => 'bags', 'is_active' => true, 'litter_step' => 'laid', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('farm_task_types', fn (Blueprint $table) => $table->dropColumn('litter_step'));
        Schema::table('inventory_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('litter_order_id'));
        Schema::dropIfExists('litter_orders');
    }
};
