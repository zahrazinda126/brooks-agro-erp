<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | Changing a login's role or department used to leave the previous one in
 | role_user / department_user, still marked primary and still granting access.
 | Remove those leftovers. Additional (non-primary) roles are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['role_user' => 'role_id', 'department_user' => 'department_id'] as $table => $column) {
            $stale = DB::table($table)->join('users', 'users.id', '=', "$table.user_id")
                ->where("$table.is_primary", true)->whereNotNull("users.$column")
                ->whereColumn("$table.$column", '!=', "users.$column")
                ->get(["$table.id", "$table.user_id", "$table.$column as old_id", "users.$column as current_id", 'users.username']);

            foreach ($stale as $row) {
                DB::table($table)->where('id', $row->id)->delete();
                AuditLog::create([
                    'username' => 'system', 'event' => 'replaced_access_removed', 'auditable_type' => User::class, 'auditable_id' => $row->user_id,
                    'old_values' => [$column => $row->old_id], 'new_values' => [$column => $row->current_id], 'module_key' => 'hr',
                    'description' => "Removed access left over from an earlier role or department change on login '{$row->username}'.", 'created_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // The removed access was never meant to remain; each removal is in the audit log.
    }
};
