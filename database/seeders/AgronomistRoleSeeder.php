<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The Agronomist looks after the garden, as the Veterinary Officer looks after the animals.
 * Not given the general "reports" permission: it opens other departments' reports, and the
 * garden report already comes with the garden itself. Runs from a migration for existing
 * systems and from DatabaseSeeder for new ones; a role or permission already there is kept.
 */
class AgronomistRoleSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('roles')->insertOrIgnore([
            'code' => 'agronomist', 'name' => 'Agronomist', 'is_superuser' => false, 'rank' => 30,
            'description' => 'Garden crops: planting, inputs, irrigation, harvest and crop losses.',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->grant('agronomist', ['dashboard', 'garden', 'messages', 'notifications']);
        // The Production Manager oversees the garden like the other units; the first garden
        // migration gave this only where the role already existed.
        $this->grant('production-manager', ['garden']);
    }

    private function grant(string $code, array $pages): void
    {
        $role = DB::table('roles')->where('code', $code)->value('id');
        if (! $role) return;

        foreach (DB::table('modules')->whereIn('key', $pages)->pluck('id') as $module) {
            DB::table('module_role')->insertOrIgnore([
                'role_id' => $role, 'module_id' => $module,
                'can_view' => true, 'can_create' => true, 'can_edit' => true, 'can_delete' => false, 'can_approve' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
