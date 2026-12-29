<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The store rights each role starts with, as planned when the stores were created. Where the roles were
 * added after the stores, the first setup skipped them and those people met a 403 page.
 * A role that has any store row is left alone: the Director may have chosen it (Inventory, Store access).
 */
class StoreAccessDefaults
{
    /** role => store => [view, receive, issue, adjust, see value]; '*' = every other store. */
    private const RIGHTS = [
        'director' => ['*' => [1, 1, 1, 1, 1]],
        'ceo' => ['*' => [1, 1, 1, 1, 1]],
        'inventory-officer' => ['*' => [1, 1, 1, 1, 1]],
        'store-keeper' => ['*' => [1, 1, 1, 0, 0]],
        'finance-manager' => ['*' => [1, 0, 0, 0, 1]],
        'personal-assistant' => ['building' => [1, 0, 0, 0, 1]],
        'pa' => ['building' => [1, 0, 0, 0, 1]],
        'production-manager' => ['feed' => [1, 1, 1, 1, 1], 'farm' => [1, 1, 1, 0, 1], 'veterinary' => [1, 1, 1, 1, 1]],
        'hr-manager' => ['welfare' => [1, 1, 1, 1, 1], 'kitchen' => [1, 1, 1, 1, 1], 'office' => [1, 1, 1, 0, 1]],
    ];

    /** The stores the plan covers; stores added later get their own rights when they are made. */
    private const STORES = ['feed', 'farm', 'veterinary', 'welfare', 'kitchen', 'office', 'building'];

    /** Gives the planned rights to roles that have none. Returns the role codes that were filled. */
    public static function fill(): array
    {
        $stores = DB::table('inventory_stores')->whereIn('code', self::STORES)->pluck('id', 'code');
        $filled = [];
        foreach (DB::table('roles')->whereIn('code', array_keys(self::RIGHTS))->pluck('id', 'code') as $code => $roleId) {
            if (DB::table('inventory_store_role')->where('role_id', $roleId)->exists()) continue;
            foreach ($stores as $store => $storeId) {
                $rights = self::RIGHTS[$code][$store] ?? self::RIGHTS[$code]['*'] ?? null;
                if (! $rights) continue;
                DB::table('inventory_store_role')->insert(['inventory_store_id' => $storeId, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]
                    + array_combine(['can_view', 'can_receive', 'can_issue', 'can_adjust', 'can_view_value'], array_map('boolval', $rights)));
                $filled[$code] = $code;
            }
        }

        return array_values($filled);
    }
}
