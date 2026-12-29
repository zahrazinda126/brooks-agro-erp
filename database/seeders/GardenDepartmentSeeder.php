<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The Garden department sits under Production and opens the garden and the shared pages only.
 * Anything else its people need comes from their role. Runs from a migration for existing
 * systems and from DatabaseSeeder for new ones, where the modules do not exist until seeding.
 */
class GardenDepartmentSeeder extends Seeder
{
    private const PAGES = ['garden', 'dashboard', 'messages', 'notifications'];

    public function run(): void
    {
        $garden = DB::table('departments')->where('code', 'garden')->value('id');
        if (! $garden) return;

        $division = DB::table('departments')->where('code', 'div-production')->value('id');
        if ($division) DB::table('departments')->where('id', $garden)->whereNull('parent_id')->update(['parent_id' => $division, 'updated_at' => now()]);

        $pages = DB::table('modules')->whereIn('key', self::PAGES)->pluck('id');
        DB::table('department_module')->where('department_id', $garden)->whereNotIn('module_id', $pages)->delete();
        foreach ($pages as $module) {
            DB::table('department_module')->insertOrIgnore([
                'department_id' => $garden, 'module_id' => $module,
                'can_view' => true, 'can_create' => true, 'can_edit' => false, 'can_delete' => false, 'can_approve' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
