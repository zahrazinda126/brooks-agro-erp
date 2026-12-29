<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['hr', 'payroll', 'inventory', 'sales', 'poultry'] as $i => $key) {
            Module::firstOrCreate(['key' => $key], ['name' => ucfirst($key), 'group' => 'Admin', 'sort_order' => $i, 'is_worker_module' => false, 'is_active' => true]);
        }
        $this->admin = $this->login($this->role('test-admin', 1, null, true));
    }

    private function role(string $code, int $rank, ?string $module = null, bool $superuser = false): Role
    {
        $role = Role::create(['code' => $code, 'name' => 'Role '.$code, 'is_superuser' => $superuser, 'rank' => $rank, 'is_active' => true]);
        if ($module) $this->grant('module_role', ['role_id' => $role->id], $module);

        return $role;
    }

    private function grant(string $table, array $owner, string $module): void
    {
        DB::table($table)->insert($owner + ['module_id' => Module::where('key', $module)->value('id'), 'can_view' => true, 'can_create' => true, 'can_edit' => true, 'can_delete' => false, 'can_approve' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function login(Role $role, ?Department $department = null): User
    {
        $employee = Employee::create(['staff_no' => 'A-'.$role->code, 'first_name' => 'Staff', 'last_name' => $role->code, 'status' => 'active', 'department_id' => $department?->id]);

        return User::create(['username' => $employee->staff_no, 'name' => $employee->fullName(), 'password' => 'secret-pass', 'employee_id' => $employee->id, 'role_id' => $role->id, 'department_id' => $department?->id, 'is_active' => true, 'must_change_password' => false]);
    }

    private function hold(User $user, Role $role, bool $primary): void
    {
        $user->roles()->attach($role->id, ['is_primary' => $primary]);
    }

    private function change(User $user, Role $role, array $extra = [], ?User $by = null)
    {
        return $this->actingAs(($by ?? $this->admin)->fresh())->put(route('employees.account.update', $user->employee_id), $extra + ['email' => 'staff@example.test', 'department_id' => null, 'role_id' => $role->id]);
    }

    public function test_a_disabled_account_is_signed_out_on_its_next_click(): void
    {
        $user = $this->login($this->role('clerk', 50, 'sales'));
        $this->post('/login', ['username' => $user->username, 'password' => 'secret-pass', 'remember' => 1])->assertRedirect();
        $this->assertAuthenticatedAs($user);

        $user->forceFill(['is_active' => false])->save();
        app('auth')->forgetGuards();

        $this->get(route('sales.index'))->assertRedirect(route('login'))->assertSessionHasErrors(['username' => 'This account has been disabled. Contact HR.']);
        $this->assertGuest();
    }

    public function test_hr_disabling_a_login_ends_it_for_background_requests_too(): void
    {
        $user = $this->login($this->role('clerk', 50, 'sales'));
        $this->actingAs($this->admin)->post(route('employees.account.toggle', $user->employee_id))->assertRedirect();
        $this->assertFalse($user->fresh()->is_active);
        $this->actingAs($user->fresh())->getJson(route('sales.index'))->assertUnauthorized();
        $this->assertGuest();
        $this->actingAs($this->admin->fresh())->get(route('employees.show', $user->employee_id))->assertOk();
    }

    public function test_changing_role_and_department_removes_the_old_access(): void
    {
        [$old, $new] = [$this->role('old', 50, 'payroll'), $this->role('new', 60, 'inventory')];
        $from = Department::create(['code' => 'dep-from', 'name' => 'From', 'level' => 'department', 'is_active' => true]);
        $to = Department::create(['code' => 'dep-to', 'name' => 'To', 'level' => 'department', 'is_active' => true]);
        $this->grant('department_module', ['department_id' => $from->id], 'poultry');
        $user = $this->login($old, $from);
        $this->hold($user, $old, true);
        $user->departments()->attach($from->id, ['is_primary' => true]);
        $this->assertTrue($user->fresh()->canAccess('payroll') && $user->fresh()->canAccess('poultry'));

        $this->change($user, $new, ['department_id' => $to->id])->assertSessionHasNoErrors()->assertRedirect();

        $user = $user->fresh();
        $this->assertFalse($user->canAccess('payroll'));
        $this->assertFalse($user->canAccess('poultry'));
        $this->assertTrue($user->canAccess('inventory'));
        $this->assertSame([[$new->id], [$to->id]], [$user->roleIds(), $user->departmentIds()]);
        $this->assertSame([$new->id], AuditLog::where('event', 'worker_account_updated')->sole()->new_values['roles_held']);
    }

    public function test_additional_roles_are_shown_and_kept_until_hr_removes_them(): void
    {
        [$old, $new, $extra] = [$this->role('old', 50, 'payroll'), $this->role('new', 60, 'inventory'), $this->role('extra', 70, 'sales')];
        $user = $this->login($old);
        $this->hold($user, $old, true);
        $this->hold($user, $extra, false);

        $this->change($user, $new)->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->canAccess('sales'));
        $this->assertFalse($user->fresh()->canAccess('payroll'));
        $this->actingAs($this->admin->fresh())->get(route('employees.account.edit', $user->employee_id))->assertOk()->assertSee('Remove additional access')->assertSee('Role extra');

        $this->change($user, $new, ['remove_additional' => 1])->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->canAccess('sales'));
        $this->assertTrue($user->fresh()->canAccess('inventory'));
    }

    public function test_an_account_with_a_senior_additional_role_is_protected(): void
    {
        [$manager, $junior, $senior] = [$this->role('mid', 20, 'hr'), $this->role('junior', 80), $this->role('senior', 5)];
        $actor = $this->login($manager);
        $user = $this->login($junior);
        $this->change($user, $junior, [], $actor)->assertSessionHasNoErrors()->assertRedirect();
        $this->hold($user, $senior, false);
        $this->change($user, $junior, ['remove_additional' => 1], $actor)->assertForbidden();
    }

    public function test_the_migration_clears_leftovers_from_earlier_changes_only(): void
    {
        [$old, $new, $extra] = [$this->role('old', 50, 'payroll'), $this->role('new', 60), $this->role('extra', 70, 'sales')];
        $changed = $this->login($new);
        $this->hold($changed, $old, true);
        $this->hold($changed, $extra, false);
        $untouched = $this->login($extra);
        $this->hold($untouched, $extra, true);

        (require database_path('migrations/2026_12_25_000002_remove_replaced_roles_and_departments.php'))->up();

        $this->assertFalse($changed->fresh()->canAccess('payroll'));
        $this->assertTrue($changed->fresh()->canAccess('sales'));
        $this->assertSame([$extra->id], $untouched->fresh()->roles->pluck('id')->all());
        $this->assertSame([$changed->id], AuditLog::where('event', 'replaced_access_removed')->pluck('auditable_id')->all());
    }

    private function setStatus(User $user, string $status, ?User $by = null)
    {
        return $this->actingAs(($by ?? $this->admin)->fresh())->put(route('employees.update', $user->employee_id), ['first_name' => 'Staff', 'last_name' => 'Member', 'status' => $status] + $this->employeeForm() + ['staff_no' => 'BAF '.(900 + $user->employee_id)]);
    }

    private function employeeForm(): array
    {
        return ['employment_type' => 'permanent', 'date_hired' => today()->subYear()->toDateString(), 'basic_salary' => 1000, 'phone' => '0700000000', 'pay_frequency' => 'monthly'];
    }

    public function test_suspending_or_leaving_disables_the_login(): void
    {
        foreach (['suspended', 'terminated'] as $i => $status) {
            $user = $this->login($this->role('clerk-'.$status, 50 + $i, 'sales'));
            $this->setStatus($user, $status)->assertSessionHasNoErrors()->assertSessionHas('status', 'Changes saved. Their login has been disabled.');
            $this->assertSame([$status, false], [$user->employee->fresh()->status, $user->fresh()->is_active]);

            // The login stays off while the worker is suspended or gone, and HR turns it on again on purpose.
            $this->post(route('employees.account.toggle', $user->employee_id))->assertSessionHasErrors('status');
            $this->assertFalse($user->fresh()->is_active);
            $this->setStatus($user, 'active')->assertSessionHasNoErrors();
            $this->assertFalse($user->fresh()->is_active);
            $this->post(route('employees.account.toggle', $user->employee_id))->assertSessionHasNoErrors();
            $this->assertTrue($user->fresh()->is_active);
        }
    }

    public function test_status_cannot_be_used_to_lock_out_yourself_or_a_senior(): void
    {
        $this->setStatus($this->admin, 'suspended')->assertSessionHasErrors('status');
        $senior = $this->login($this->role('senior', 5, 'sales'));
        $hr = $this->login($this->role('hr-clerk', 40, 'hr'));
        $this->setStatus($senior, 'suspended', $hr)->assertSessionHasErrors('status');
        $this->assertTrue($senior->fresh()->is_active && $this->admin->fresh()->is_active);
        $this->assertSame('active', $senior->employee->fresh()->status);
    }
}
