<?php

use Database\Seeders\AgronomistRoleSeeder;
use Illuminate\Database\Migrations\Migration;

/** The garden had records and workers, but no role for the person in charge of the crops. */
return new class extends Migration
{
    public function up(): void
    {
        (new AgronomistRoleSeeder)->run();
    }

    public function down(): void
    {
        // Preserve the role: people may already hold it.
    }
};
