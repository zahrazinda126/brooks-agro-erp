<?php

use Database\Seeders\GardenDepartmentSeeder;
use Illuminate\Database\Migrations\Migration;

/** Garden staff could open poultry, livestock and report pages, and the department had no division. */
return new class extends Migration
{
    public function up(): void
    {
        (new GardenDepartmentSeeder)->run();
    }

    public function down(): void
    {
        // The removed pages were never meant for the garden; they are not given back.
    }
};
