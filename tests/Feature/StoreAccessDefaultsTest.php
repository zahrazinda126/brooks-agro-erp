<?php

namespace Tests\Feature;

use App\Http\Controllers\InventoryController;
use App\Models\{Department, Role, User};
use App\Services\StoreAccessDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StoreAccessDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role, string $department): User
    {
        return User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'),
            'department_id' => Department::where('code', $department)->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    public function test_a_new_install_gives_each_role_its_planned_stores(): void
    {
        $this->seed();
        $hr = $this->person('hr-manager', 'hr');
        $this->assertEqualsCanonicalizing(['welfare', 'kitchen', 'office'], InventoryController::storesFor($hr)->pluck('code')->all());
        $this->actingAs($hr)->get(route('hr.consumables.index'))->assertOk()->assertSee('Staff consumables issue register');
        $this->assertCount(7, InventoryController::storesFor($this->person('store-keeper', 'inventory')));
        $this->actingAs($this->person('sales-manager', 'sales'))->get(route('hr.consumables.index'))->assertForbidden();
    }

    public function test_it_never_changes_a_role_the_director_has_set(): void
    {
        $this->seed();
        $hr = Role::where('code', 'hr-manager')->value('id');
        $keeper = Role::where('code', 'store-keeper')->value('id');
        DB::table('inventory_store_role')->where('role_id', $keeper)->delete();
        DB::table('inventory_store_role')->where('role_id', $hr)->update(['can_view' => false, 'can_issue' => false]);

        $this->assertSame(['store-keeper'], StoreAccessDefaults::fill());
        $this->assertSame(0, DB::table('inventory_store_role')->where('role_id', $hr)->where('can_view', true)->count());
        $this->assertSame([], StoreAccessDefaults::fill());
    }
}
