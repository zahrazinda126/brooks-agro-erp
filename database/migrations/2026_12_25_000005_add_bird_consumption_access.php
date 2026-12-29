<?php

use Database\Seeders\BirdConsumptionAccessSeeder;
use Illuminate\Database\Migrations\Migration;

/** The screen existed, but its module was never created, so nobody could open it. */
return new class extends Migration
{
    public function up(): void
    {
        (new BirdConsumptionAccessSeeder)->run();
    }

    public function down(): void
    {
        // Preserve any permissions that predated this additive grant.
    }
};
