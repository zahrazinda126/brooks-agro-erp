<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The department covers every garden (Kituntu, Mpaffe, Ssemukombe, Farm Garden), not only Kituntu. */
return new class extends Migration
{
    public function up(): void
    {
        // A name someone has already chosen is kept.
        DB::table('departments')->where('code', 'garden')->where('name', 'Kituntu Garden')
            ->update(['name' => 'Garden', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('departments')->where('code', 'garden')->where('name', 'Garden')
            ->update(['name' => 'Kituntu Garden', 'updated_at' => now()]);
    }
};
