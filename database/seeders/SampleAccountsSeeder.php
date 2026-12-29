<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Role;
use App\Models\SupervisorAssignment;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * One made-up person with a login for each role, for testing on this computer only.
 * Run by hand: php artisan db:seed --class=SampleAccountsSeeder
 * It is not part of DatabaseSeeder and stops unless APP_ENV is "local", so it never reaches the live site.
 */
class SampleAccountsSeeder extends Seeder
{
    /** The password of every account this file makes. Nothing real uses it. */
    public const PASSWORD = 'Farm-9472-yfgmu';

    /** staff number => [role, department] */
    private const PEOPLE = [
        'BAF 905' => ['director', 'administration'],
        'BAF 906' => ['ceo', 'administration'],
        'BAF 907' => ['pa', 'administration'],
        'BAF 908' => ['production-manager', 'production'],
        'BAF 909' => ['finance-manager', 'finance'],
        'BAF 910' => ['sales-manager', 'sales'],
        'BAF 911' => ['cashier', 'sales'],
        'BAF 912' => ['inventory-officer', 'inventory'],
        'BAF 913' => ['store-keeper', 'inventory'],
        'BAF 914' => ['veterinary-officer', 'veterinary'],
        'BAF 915' => ['agronomist', 'garden'],
        'BAF 916' => ['daily-supervisor', 'supervision'],
        'BAF 917' => ['department-manager', 'goats'],
        'BAF 918' => ['casual-worker', 'goats'],
        'BAF 919' => ['read-only', 'administration'],
    ];

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->error('Sample accounts are only for a local copy. Nothing was created.');

            return;
        }
        foreach (self::PEOPLE as $number => [$code, $department]) {
            $role = Role::where('code', $code)->first();
            // Never touches a person or login that is already there.
            if (! $role || User::where('username', $number)->exists() || Employee::withTrashed()->where('staff_no', $number)->exists()) {
                $this->command?->warn("{$number} ({$code}) skipped: the role is missing or the number is already used.");
                continue;
            }
            $departmentId = Department::where('code', $department)->value('id');
            $employee = Employee::create(['staff_no' => $number, 'first_name' => 'Sample', 'last_name' => $role->name, 'phone' => '0700000000', 'status' => 'active',
                'department_id' => $departmentId, 'role_id' => $role->id, 'employment_type' => 'permanent', 'hire_date' => today()->toDateString()]);
            $user = User::create(['username' => $number, 'name' => $employee->fullName(), 'email' => $code.'@sample.test', 'password' => self::PASSWORD, 'employee_id' => $employee->id,
                'role_id' => $role->id, 'department_id' => $departmentId, 'is_active' => true, 'must_change_password' => false]);
            AuditLog::record('account_created', $user, "Sample login {$number} created for testing as {$role->name}.", null, ['username' => $number, 'role_id' => $role->id], 'hr');
        }

        // A supervisor can only approve for a unit they are appointed to.
        $supervisor = User::where('username', 'BAF 916')->first();
        $manager = User::where('username', 'BAF 908')->first();
        if ($supervisor && $manager && ! SupervisorAssignment::where('unit_code', 'poultry')->where('is_active', true)->exists()) {
            SupervisorAssignment::create(['supervisor_id' => $supervisor->id, 'unit_code' => 'poultry', 'starts_on' => today(), 'shift' => 'all_day', 'is_active' => true, 'assigned_by' => $manager->id]);
        }
    }
}
