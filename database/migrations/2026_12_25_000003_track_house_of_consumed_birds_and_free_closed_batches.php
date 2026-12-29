<?php

use App\Models\AuditLog;
use App\Models\PoultryHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bird_consumptions', function (Blueprint $table) {
            $table->foreignId('poultry_house_id')->nullable()->constrained()->nullOnDelete();
        });

        // Closing a batch used to leave its houses occupied, so no new batch could use them.
        PoultryHouse::with('batch')->whereHas('batch', fn ($batch) => $batch->where('status', 'closed'))->get()
            ->each(function (PoultryHouse $house) {
                $batch = $house->batch;
                AuditLog::create([
                    'username' => 'system', 'event' => 'house_freed', 'auditable_type' => PoultryHouse::class, 'auditable_id' => $house->id,
                    'old_values' => ['animal_group_id' => $batch->id, 'bird_quantity' => $house->bird_quantity], 'module_key' => 'batches',
                    'description' => "{$house->house_number} freed: its batch {$batch->code} was already closed.", 'created_at' => now(),
                ]);
                $house->release(($batch->closed_date ?? now())->toDateString(), 'Freed: batch '.$batch->code.' was already closed.');
            });
    }

    public function down(): void
    {
        Schema::table('bird_consumptions', fn (Blueprint $table) => $table->dropConstrainedForeignId('poultry_house_id'));
    }
};
