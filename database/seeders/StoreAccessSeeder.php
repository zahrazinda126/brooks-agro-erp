<?php

namespace Database\Seeders;

use App\Services\StoreAccessDefaults;
use Illuminate\Database\Seeder;

/** On a new install the stores exist before the roles, so the roles get their store rights here. */
class StoreAccessSeeder extends Seeder
{
    public function run(): void
    {
        StoreAccessDefaults::fill();
    }
}
