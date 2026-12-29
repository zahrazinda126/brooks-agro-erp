<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            FoundationSeeder::class,
            OrgChartSeeder::class,
            SpecSeeder::class,
            PoultrySeeder::class,
            SpeciesScopeSeeder::class,
            DailyRecordsSeeder::class,
            WorkerHomeSeeder::class,
            FeedTypeSeeder::class,
            GovernanceSeeder::class,
            HealthSeeder::class,
            EggGradeSimplificationSeeder::class,
            FinanceStructureSeeder::class,
            OperationalProtocolSeeder::class,
            BirdConsumptionAccessSeeder::class, // after the protocol seeder, which clears these roles' approvals
            AgronomistRoleSeeder::class,
            GardenDepartmentSeeder::class,
            StoreAccessSeeder::class, // needs the roles
        ]);
    }
}
