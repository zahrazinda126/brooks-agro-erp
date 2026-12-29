<?php

use App\Services\StoreAccessDefaults;
use Illuminate\Database\Migrations\Migration;

/* Roles added after the stores never received their planned store rights (HR met a 403 on the consumables register). */
return new class extends Migration
{
    public function up(): void
    {
        StoreAccessDefaults::fill();
    }

    public function down(): void
    {
        // The rights stay: they cannot be told apart from ones the Director has confirmed since.
    }
};
