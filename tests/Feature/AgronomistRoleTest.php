<?php

namespace Tests\Feature;

use App\Models\{Department, InventoryRequest, Role, User};
use Database\Seeders\AgronomistRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AgronomistRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_agronomist_runs_the_garden_and_asks_the_production_manager_for_stock(): void
    {
        $this->seed();
        // No department: what is checked here comes from the role alone.
        $user = User::create(['username' => 'agro', 'name' => 'Agro', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'agronomist')->value('id'), 'is_active' => true, 'must_change_password' => false]);

        $this->actingAs($user)->get(route('operations.units.index', 'garden'))->assertOk();
        $this->get(route('operations.units.report', 'garden'))->assertOk();
        $this->post(route('operations.units.store', 'garden'), ['record_type' => 'irrigation', 'record_date' => now()->toDateString(), 'subject' => 'Tomato plot',
            'garden_location_id' => DB::table('garden_locations')->value('id'), 'status' => 'recorded'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('farm_unit_records', ['unit_code' => 'garden', 'subject' => 'Tomato plot', 'recorded_by' => $user->id]);

        foreach (['finance', 'hr', 'payroll', 'poultry'] as $module) $this->assertFalse($user->canAccess($module), $module);
        $this->assertSame('production-manager', InventoryRequest::approverRoleFor($user));
    }

    public function test_hr_can_give_out_both_the_vet_and_agronomist_logins(): void
    {
        $this->seed();
        $hr = Role::where('code', 'hr-manager')->first();
        foreach (['veterinary-officer', 'agronomist'] as $code) {
            $role = Role::where('code', $code)->first();
            $this->assertTrue((bool) $role->is_active);
            $this->assertGreaterThan($hr->rank, $role->rank);
        }
        $this->assertTrue(Department::where('code', 'garden')->where('name', 'Garden')->where('is_active', true)->exists());
    }

    public function test_running_it_again_keeps_changed_permissions(): void
    {
        $this->seed();
        $grants = fn () => DB::table('module_role')->where('role_id', Role::where('code', 'agronomist')->value('id'));
        $count = $grants()->count();
        $grants()->update(['can_edit' => false]);

        (new AgronomistRoleSeeder)->run();

        $this->assertSame($count, $grants()->count());
        $this->assertSame(0, $grants()->where('can_edit', true)->count());
    }

    public function test_the_garden_department_opens_only_garden_and_shared_pages(): void
    {
        $this->seed();
        $garden = Department::where('code', 'garden')->first();
        $pages = fn () => DB::table('department_module')->join('modules', 'modules.id', '=', 'department_module.module_id')
            ->where('department_id', $garden->id)->orderBy('key')->pluck('key')->all();
        $this->assertSame(['dashboard', 'garden', 'messages', 'notifications'], $pages());
        $this->assertSame('div-production', $garden->parent?->code);

        $person = fn (string $role) => User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'),
            'department_id' => $garden->id, 'is_active' => true, 'must_change_password' => false]);
        $agronomist = $person('agronomist');
        foreach (['poultry', 'goats', 'rabbits', 'dogs', 'reports', 'production'] as $module) $this->assertFalse($agronomist->canAccess($module), $module);
        $this->actingAs($agronomist)->get(route('operations.units.index', 'goats'))->assertForbidden();

        // A garden worker can still open their own page and record garden work.
        $worker = $person('casual-worker');
        $this->actingAs($worker)->get(route($worker->homeRoute()))->assertOk();
        $this->post(route('operations.units.store', 'garden'), ['record_type' => 'irrigation', 'record_date' => now()->toDateString(), 'subject' => 'Worker plot',
            'garden_location_id' => DB::table('garden_locations')->value('id'), 'status' => 'recorded'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('farm_unit_records', ['subject' => 'Worker plot', 'recorded_by' => $worker->id]);

        // Seeding again must not bring the other pages back.
        $this->seed(\Database\Seeders\GovernanceSeeder::class);
        $this->assertCount(4, $pages());
    }
}
