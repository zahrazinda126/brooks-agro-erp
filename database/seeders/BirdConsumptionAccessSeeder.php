<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The "Birds Used on the Farm" screen: Daily Supervisors record, the Production Manager confirms.
 * Taking a live bird is a decision, so farm workers are not given it. Runs from a migration for
 * existing systems and from DatabaseSeeder for new ones; permissions already given are kept.
 */
class BirdConsumptionAccessSeeder extends Seeder
{
    public function run(): void
    {
        $module = DB::table('modules')->where('key', 'bird-consumption')->value('id')
            ?? DB::table('modules')->insertGetId([
                'key' => 'bird-consumption', 'name' => 'Birds Used on the Farm', 'group' => 'Livestock', 'route' => 'consumption.index',
                'sort_order' => 40, 'is_worker_module' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);

        foreach (['daily-supervisor' => 'can_create', 'production-manager' => 'can_approve'] as $code => $ability) {
            $role = DB::table('roles')->where('code', $code)->value('id');
            if (! $role) continue;
            $key = ['module_id' => $module, 'role_id' => $role];
            $grant = ['can_view' => true, $ability => true, 'updated_at' => now()];
            if (! DB::table('module_role')->where($key)->update($grant)) {
                DB::table('module_role')->insert($key + $grant + ['can_create' => false, 'can_edit' => false, 'can_delete' => false, 'can_approve' => false, 'created_at' => now()]);
            }
        }
    }
}
