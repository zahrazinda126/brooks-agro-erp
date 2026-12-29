<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | Poultry litter, counted in bags in one stock. Attendants record it for their house; the Production
 | Manager can also give the job to someone else as a farm task. Sales records what is sold (a normal
 | sale) and what the farm uses, which a second person confirms.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sale_products')->insertOrIgnore([
            'code' => 'MANURE-POULTRY-BAG', 'name' => 'Poultry litter / manure', 'category' => 'manure', 'unit' => 'bag',
            'unit_price' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('farm_task_types')->insertOrIgnore([
            'name' => 'Poultry litter collection', 'measure' => 'bags', 'is_active' => true,
            'sale_product_id' => DB::table('sale_products')->where('code', 'MANURE-POULTRY-BAG')->value('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Schema::table('poultry_house_reports', fn (Blueprint $table) => $table->decimal('weight_kg', 12, 2)->nullable());
        Schema::table('farm_task_entries', fn (Blueprint $table) => $table->foreignId('poultry_house_id')->nullable()->constrained()->nullOnDelete());

        Schema::create('litter_farm_uses', function (Blueprint $table) {
            $table->id();
            $table->date('used_on')->index();
            $table->unsignedInteger('bags');
            $table->foreignId('garden_location_id')->nullable()->constrained()->nullOnDelete(); // empty: used somewhere else
            $table->string('place', 160);              // the garden's name, or where else it went
            $table->string('taken_by', 160);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('waiting')->index(); // waiting | confirmed | returned | cancelled
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // The product and the task stay: sales and entries may already refer to them.
        Schema::dropIfExists('litter_farm_uses');
        Schema::table('farm_task_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('poultry_house_id'));
        Schema::table('poultry_house_reports', fn (Blueprint $table) => $table->dropColumn('weight_kg'));
    }
};
