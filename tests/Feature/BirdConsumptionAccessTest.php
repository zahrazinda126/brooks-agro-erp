<?php

namespace Tests\Feature;

use App\Models\{AnimalGroup, BirdConsumption, Communication, Department, PoultryHouse, Role, User};
use Database\Seeders\BirdConsumptionAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BirdConsumptionAccessTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role, string $department): User
    {
        return User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'department_id' => Department::where('code', $department)->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    public function test_the_supervisor_records_and_the_production_manager_confirms(): void
    {
        $this->seed(); // the project's own roles and permissions, nothing granted here
        $supervisor = $this->person('daily-supervisor', 'poultry');
        $manager = $this->person('production-manager', 'production');
        $worker = $this->person('casual-worker', 'poultry');
        $batch = AnimalGroup::create(['code' => 'T-001', 'department_id' => Department::where('code', 'poultry')->value('id'), 'purpose' => 'layer', 'received_date' => today()->subDays(300)->toDateString(), 'quantity_received' => 50, 'current_quantity' => 50, 'status' => 'active']);
        $house = PoultryHouse::create(['house_number' => 'Test house', 'animal_group_id' => $batch->id, 'bird_quantity' => 50, 'is_active' => true]);
        $data = ['animal_group_id' => $batch->id, 'poultry_house_id' => $house->id, 'consumed_on' => today()->toDateString(), 'quantity' => 5, 'purpose' => 'staff_meals', 'authorised_name' => 'Manager'];

        $this->actingAs($worker)->get(route('consumption.index'))->assertForbidden();
        $this->actingAs($worker)->post(route('consumption.store'), $data)->assertForbidden();
        $this->actingAs($manager)->post(route('consumption.store'), $data)->assertForbidden();

        $this->actingAs($supervisor)->get(route('consumption.create'))->assertOk()->assertSee('T-001')->assertSee('Birds Used on the Farm');
        $this->actingAs($supervisor)->post(route('consumption.store'), $data)->assertRedirect(route('consumption.index'))->assertSessionHasNoErrors();
        $record = BirdConsumption::firstOrFail();
        $this->assertSame(45, $house->fresh()->bird_quantity);
        $this->actingAs($supervisor)->post(route('consumption.confirm', $record))->assertForbidden();

        $this->assertTrue(Communication::where('recipient_id', $manager->id)->where('subject', 'Bird consumption awaiting confirmation')->exists());
        $this->actingAs($manager)->get(route('consumption.index'))->assertOk()->assertSee('T-001')->assertSee(route('consumption.confirm', $record), false)
            ->assertSee('href="'.route('consumption.index').'"', false);
        $this->actingAs($manager)->post(route('consumption.confirm', $record))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('confirmed', $record->fresh()->status);
    }

    public function test_running_it_again_keeps_extra_permissions(): void
    {
        $this->seed();
        $row = fn () => DB::table('module_role')->where('module_id', DB::table('modules')->where('key', 'bird-consumption')->value('id'))->where('role_id', Role::where('code', 'production-manager')->value('id'));
        $row()->update(['can_create' => true]);
        (new BirdConsumptionAccessSeeder)->run();
        $this->assertSame(1, $row()->count());
        $this->assertTrue((bool) $row()->value('can_create') && (bool) $row()->value('can_approve'));
        $this->assertSame(1, DB::table('modules')->where('key', 'bird-consumption')->count());
    }
}
