<?php

namespace Tests\Feature;

use App\Models\{AnimalGroup, Department, Employee, FinancialTransaction, PoultryHouse, PoultryHouseAssignment, Role, User};
use App\Services\{LitterStock, NewLitter, SellableStock};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Litter in bags: collected by house, approved, sold, used by the farm and confirmed by someone else. */
class LitterTest extends TestCase
{
    use RefreshDatabase;

    private AnimalGroup $batch;
    private PoultryHouse $house;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->batch = AnimalGroup::create(['code' => 'T-001', 'department_id' => Department::where('code', 'poultry')->value('id'), 'purpose' => 'layer', 'received_date' => today(), 'quantity_received' => 100, 'current_quantity' => 100, 'status' => 'active']);
        $this->house = PoultryHouse::create(['house_number' => 'Test House 81', 'house_type' => 'standard', 'animal_group_id' => $this->batch->id, 'bird_quantity' => 100, 'is_active' => true]);
    }

    private function person(string $role, string $department): User
    {
        $departmentId = Department::where('code', $department)->value('id');
        $employee = Employee::create(['staff_no' => 'T-'.$role, 'first_name' => 'Test', 'last_name' => $role, 'status' => 'active', 'department_id' => $departmentId]);

        return User::create(['username' => $role, 'name' => 'Test '.$role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'),
            'department_id' => $departmentId, 'employee_id' => $employee->id, 'is_active' => true, 'must_change_password' => false]);
    }

    /** Bags already in stock, without going through the forms. */
    private function stock(int $bags, User $by): void
    {
        DB::table('poultry_house_reports')->insert(['poultry_house_id' => $this->house->id, 'unit_code' => 'poultry', 'report_type' => 'litter', 'reported_on' => today(), 'quantity' => $bags,
            'recorded_by' => $by->id, 'verification_status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function use(array $with = []): array
    {
        return $with + ['used_on' => today()->toDateString(), 'bags' => 10, 'garden' => (string) DB::table('garden_locations')->where('code', 'kituntu')->value('id'), 'taken_by' => 'Sample driver'];
    }

    public function test_an_attendant_records_bags_and_they_count_once_approved(): void
    {
        $attendant = $this->person('poultry-attendant', 'poultry');
        PoultryHouseAssignment::create(['poultry_house_id' => $this->house->id, 'employee_id' => $attendant->employee_id, 'assigned_from' => today(), 'assigned_by' => $attendant->id]);
        $manager = $this->person('production-manager', 'production');

        $this->actingAs($attendant)->get(route('daily.index'))->assertOk()->assertSee('Kasasiro')->assertSee(route('daily.litter', ['batch' => $this->batch, 'house' => $this->house->id]));
        $this->get(route('daily.litter', ['batch' => $this->batch, 'house' => $this->house->id]))->assertOk()->assertSee('Old litter taken out')->assertSee('New litter put in')->assertSee('work=removed')->assertSee('work=laid')->assertDontSee('name="quantity"', false);
        foreach (['removed' => ['How many bags of old litter', 'laid'], 'laid' => ['How many bags of new litter', 'removed']] as $work => [$question, $other]) {
            $this->get(route('daily.litter', ['batch' => $this->batch, 'house' => $this->house->id, 'work' => $work]))->assertOk()->assertSee($question)
                ->assertSee('name="litter_work" value="'.$work.'"', false)->assertDontSee('value="'.$other.'"', false);
        }

        $save = fn ($bags, $work = 'removed') => $this->actingAs($attendant)->post(route('daily.litter.store', $this->batch), ['poultry_house_id' => $this->house->id, 'quantity' => $bags, 'litter_work' => $work]);
        $save(5, null)->assertSessionHasErrors('litter_work');
        $save(0)->assertSessionHasErrors('quantity');
        $save(1.5)->assertSessionHasErrors('quantity');
        $save(12)->assertSessionHasNoErrors();
        $save(3)->assertSessionHasNoErrors(); // a second collection adds to the first
        $this->get(route('daily.index'))->assertSee('15 bags removed');
        $this->get(route('litter.index'))->assertForbidden();
        $this->assertSame(0.0, LitterStock::balance());

        $this->actingAs($manager)->get(route('supervision.index'))->assertOk()->assertSee('Litter: 12 bags from Test House 81');
        $first = DB::table('poultry_house_reports')->where('quantity', 12)->value('id');
        $this->post(route('supervision.records.review', ['house_report', $first]), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(12.0, LitterStock::balance());
        $row = LitterStock::byHouse(today()->toDateString(), today()->toDateString())->sole();
        $this->assertSame(['Test House 81', 12.0, 3.0], [$row['house'], $row['bags'], $row['waiting']]);
    }

    public function test_the_production_manager_can_give_the_collection_to_someone_else(): void
    {
        $manager = $this->person('production-manager', 'production');
        $worker = $this->person('casual-worker', 'goats');
        $empty = PoultryHouse::create(['house_number' => 'Test House 90', 'house_type' => 'standard', 'bird_quantity' => 0, 'is_active' => true]);
        $type = DB::table('farm_task_types')->where('name', 'Poultry litter collection')->value('id');

        $this->actingAs($manager)->get(route('litter.index'))->assertOk()->assertSee('Give collection to someone')->assertDontSee('Save bags used');
        $this->post(route('farm-tasks.assign'), ['farm_task_type_id' => $type, 'user_id' => $worker->id, 'unit_code' => 'poultry', 'starts_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $task = DB::table('farm_task_assignments')->value('id');
        $this->actingAs($worker)->get(route('my-tasks.record', $task))->assertOk()->assertSee('House the litter came from')->assertSee('Test House 90');
        $this->post(route('my-tasks.store', $task), ['done_on' => today()->toDateString(), 'quantity' => 20])->assertSessionHasErrors('poultry_house_id');
        $this->post(route('my-tasks.store', $task), ['done_on' => today()->toDateString(), 'quantity' => 20, 'poultry_house_id' => $empty->id])->assertSessionHasNoErrors();

        $this->actingAs($manager)->get(route('supervision.index'))->assertSee(', Test House 90');
        $this->post(route('supervision.records.review', ['task', DB::table('farm_task_entries')->value('id')]), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(20.0, LitterStock::balance());
        $this->assertSame('Test House 90', LitterStock::byHouse(today()->toDateString(), today()->toDateString())->sole()['house']);
    }

    public function test_farm_use_leaves_stock_at_once_and_someone_else_confirms_it(): void
    {
        $sales = $this->person('sales-manager', 'sales');
        $agronomist = $this->person('agronomist', 'garden');
        $manager = $this->person('production-manager', 'production');
        $this->stock(30, $manager);
        $record = fn () => DB::table('litter_farm_uses')->latest('id')->first();

        $this->actingAs($agronomist)->post(route('litter.store'), $this->use())->assertForbidden();
        $this->actingAs($sales)->get(route('litter.index'))->assertOk()->assertSee('Save bags used');
        $this->post(route('litter.store'), $this->use(['bags' => 31]))->assertSessionHasErrors('bags');
        $this->post(route('litter.store'), $this->use(['garden' => 'other']))->assertSessionHasErrors('other_place');
        $this->post(route('litter.store'), $this->use())->assertSessionHasNoErrors();
        $this->assertSame(20.0, LitterStock::balance());
        $id = $record()->id;

        // Sales cannot confirm its own record; the agronomist sends it back with a reason.
        $this->post(route('litter.decide', $id), ['decision' => 'confirmed'])->assertForbidden();
        $this->actingAs($agronomist)->get(route('litter.index'))->assertOk()->assertSee('Confirm 10 bags arrived');
        $this->post(route('litter.decide', $id), ['decision' => 'returned'])->assertSessionHasErrors('decision_note');
        $this->post(route('litter.decide', $id), ['decision' => 'returned', 'decision_note' => 'Only 8 arrived'])->assertSessionHasNoErrors();
        $this->assertSame(20.0, LitterStock::balance());
        $this->assertDatabaseHas('executive_communications', ['recipient_id' => $sales->id, 'subject' => 'Litter record sent back']);

        $this->actingAs($sales)->get(route('litter.index'))->assertSee('Only 8 arrived')->assertSee('Correct or cancel');
        $this->put(route('litter.update', $id), $this->use(['bags' => 8]))->assertSessionHasNoErrors();
        $this->assertSame(22.0, LitterStock::balance());
        $this->post(route('litter.cancel', $id))->assertSessionHasErrors('litter'); // only a record sent back can be cancelled
        $this->actingAs($agronomist)->post(route('litter.decide', $id), ['decision' => 'confirmed'])->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $record()->status);

        // Somewhere other than a garden is for the Production Manager, and a cancelled record puts the bags back.
        $this->actingAs($sales)->post(route('litter.store'), $this->use(['bags' => 5, 'garden' => 'other', 'other_place' => 'Tree nursery']))->assertSessionHasNoErrors();
        $id = $record()->id;
        $this->actingAs($agronomist)->post(route('litter.decide', $id), ['decision' => 'confirmed'])->assertForbidden();
        $this->actingAs($manager)->post(route('litter.decide', $id), ['decision' => 'returned', 'decision_note' => 'Never came'])->assertSessionHasNoErrors();
        $this->actingAs($sales)->post(route('litter.cancel', $id))->assertSessionHasNoErrors();
        $this->assertSame(22.0, LitterStock::balance());
        $this->assertSame(22.0, (new SellableStock)->onHand(today())->firstWhere('item', 'Poultry litter / manure')['quantity']);
    }

    public function test_new_litter_is_followed_from_the_order_to_the_house(): void
    {
        $manager = $this->person('production-manager', 'production');
        $finance = $this->person('finance-manager', 'finance');
        $keeper = $this->person('store-keeper', 'inventory');
        $attendant = $this->person('poultry-attendant', 'poultry');
        $worker = $this->person('casual-worker', 'goats');
        PoultryHouseAssignment::create(['poultry_house_id' => $this->house->id, 'employee_id' => $attendant->employee_id, 'assigned_from' => today(), 'assigned_by' => $manager->id]);
        DB::table('inventory_store_role')->updateOrInsert(['inventory_store_id' => NewLitter::storeId(), 'role_id' => $keeper->role_id], ['can_view' => true, 'can_receive' => true, 'can_issue' => true]);
        $order = fn () => NewLitter::orders()->first();

        // Ordered and approved by different people.
        $this->actingAs($attendant)->get(route('litter.new'))->assertForbidden();
        $this->actingAs($finance)->post(route('litter.orders.store'), ['litter_type' => 'husks', 'bags' => 100])->assertForbidden();
        $this->actingAs($manager)->post(route('litter.orders.store'), ['litter_type' => 'husks', 'bags' => 100])->assertSessionHasNoErrors();
        $id = $order()->id;
        $this->post(route('litter.orders.decide', $id), ['decision' => 'approved'])->assertForbidden();
        $buy = fn ($bags) => $this->actingAs($finance)->post(route('finance.transactions.store'), ['litter_order_id' => $id, 'transaction_date' => today()->toDateString(), 'transaction_category' => 'purchase', 'account_group' => 'Cost of Sales', 'entry_account' => 'Husks',
            'department_id' => Department::where('code', 'production')->value('id'), 'cost_centre' => 'Poultry', 'account' => 'Cash', 'counterparty' => 'Sample supplier', 'quantity' => $bags, 'amount' => 300000, 'payment_method' => 'cash', 'reference' => 'R-1', 'description' => 'New litter']);
        $buy(100)->assertSessionHasErrors('quantity'); // not approved yet
        $this->post(route('litter.orders.decide', $id), ['decision' => 'rejected'])->assertSessionHasErrors('decision_note');
        $this->get(route('litter.new'))->assertOk()->assertSee('Approve 100 bags');
        $this->post(route('litter.orders.decide', $id), ['decision' => 'approved'])->assertSessionHasNoErrors();

        // Bought through the normal finance form, which opens filled in.
        $this->get(route('finance.transactions.create', ['litter_order' => $id]))->assertOk()->assertSee('Buying new litter for order LO-0001')->assertSee('value="100"', false);
        $buy(101)->assertSessionHasErrors('quantity');
        $buy(100)->assertSessionHasNoErrors();
        $buy(1)->assertSessionHasErrors('quantity');
        $this->assertSame(0.0, NewLitter::inStore()['husks']);
        $this->actingAs($manager)->post(route('litter.orders.cancel', $id))->assertSessionHasErrors('order');

        // Four bags never arrived.
        $this->actingAs($keeper)->get(route('litter.new'))->assertOk()->assertSee('Confirm arrival');
        $this->post(route('inventory.receipts.confirm', $order()->receipts->first()->id), ['quantity_received' => 96, 'received_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame([96.0, 4.0, 96.0], [$order()->received, $order()->short, NewLitter::inStore()['husks']]);

        $send = fn ($bags) => $this->actingAs($keeper)->post(route('litter.send'), ['litter_type' => 'husks', 'poultry_house_id' => $this->house->id, 'bags' => $bags, 'sent_on' => today()->toDateString()]);
        $send(97)->assertSessionHasErrors('bags');
        $send(60)->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('litter.send'), [])->assertForbidden();
        $this->assertSame([60.0, 36.0], [$order()->sent, $order()->left]);

        // The attendant and a worker with the task lay it; it counts once approved and never joins the old litter.
        $this->actingAs($attendant)->post(route('daily.litter.store', $this->batch), ['poultry_house_id' => $this->house->id, 'quantity' => 50, 'litter_work' => 'laid'])->assertSessionHasNoErrors();
        $this->get(route('daily.index'))->assertSee('50 bags laid')->assertDontSee('bags removed');
        $this->actingAs($manager)->post(route('farm-tasks.assign'), ['farm_task_type_id' => DB::table('farm_task_types')->where('litter_step', 'laid')->value('id'), 'user_id' => $worker->id, 'unit_code' => 'poultry', 'starts_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $task = DB::table('farm_task_assignments')->value('id');
        $this->actingAs($worker)->get(route('my-tasks.record', $task))->assertOk()->assertSee('House the new litter was laid in');
        $this->post(route('my-tasks.store', $task), ['done_on' => today()->toDateString(), 'quantity' => 8, 'poultry_house_id' => $this->house->id])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $order()->laid);
        $this->actingAs($manager)->get(route('supervision.index'))->assertSee('New litter laid: 50 bags in Test House 81');
        $this->post(route('supervision.records.review', ['house_report', DB::table('poultry_house_reports')->value('id')]), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->post(route('supervision.records.review', ['task', DB::table('farm_task_entries')->value('id')]), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame([58.0, 0.0], [$order()->laid, LitterStock::balance()]);
        $house = NewLitter::houses()->firstWhere('house', 'Test House 81');
        $this->assertSame([58.0, 2.0, 0], [$house->bags, $house->unlaid, $house->days]);
        $this->get(route('litter.new'))->assertOk()->assertSee('36 bags in the store')->assertSee('4 missing');
    }

    public function test_bags_are_matched_to_the_oldest_order_and_old_litter_ends_the_count(): void
    {
        $user = $this->person('production-manager', 'production');
        $item = NewLitter::item('husks', $user->id);
        $ids = [];
        $move = fn ($type, $bags, $ago, $order = null, $house = null) => DB::table('inventory_movements')->insert(['inventory_item_id' => $item->id, 'inventory_store_id' => $item->inventory_store_id, 'movement_type' => $type, 'receipt_status' => 'confirmed', 'location' => 'Main Store',
            'quantity' => $bags, 'movement_date' => today()->subDays($ago)->toDateString(), 'litter_order_id' => $order, 'poultry_house_id' => $house, 'recorded_by' => $user->id,
            'financial_transaction_id' => $order ? FinancialTransaction::create(['transaction_date' => today(), 'type' => 'money_paid', 'transaction_category' => 'purchase', 'account_group' => 'Cost of Sales', 'account' => 'Cash', 'entry_account' => 'Husks', 'counterparty' => 'Sample', 'amount' => 1, 'quantity' => $bags, 'description' => 'x', 'recorded_by' => $user->id])->id : null]);
        foreach ([20, 10] as $ago) {
            $ids[] = $id = DB::table('litter_orders')->insertGetId(['litter_type' => 'husks', 'bags' => 10, 'status' => 'approved', 'ordered_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
            $move('received', 10, $ago, $id);
        }
        $move('issued', 15, 9, null, $this->house->id);
        $move('return', 2, 8, null, $this->house->id);
        $move('wastage', 1, 7);
        $report = fn ($type, $bags, $ago) => DB::table('poultry_house_reports')->insert(['poultry_house_id' => $this->house->id, 'unit_code' => 'poultry', 'report_type' => $type, 'reported_on' => today()->subDays($ago)->toDateString(), 'quantity' => $bags, 'recorded_by' => $user->id, 'verification_status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $report('litter_laid', 12, 9);

        $orders = NewLitter::orders()->keyBy('id');
        $this->assertSame([10.0, 10.0, 0.0], [$orders[$ids[0]]->sent, $orders[$ids[0]]->laid, $orders[$ids[0]]->left]);
        $this->assertSame([3.0, 2.0, 1.0, 6.0], [$orders[$ids[1]]->sent, $orders[$ids[1]]->laid, $orders[$ids[1]]->lost, $orders[$ids[1]]->left]);
        $this->assertSame('Finished', $orders[$ids[0]]->step[1]);
        $house = fn () => NewLitter::houses()->firstWhere('house', 'Test House 81');
        $this->assertSame(9, $house()->days);
        $report('litter', 12, 3);
        $this->assertNull($house()->since);
        $report('litter_laid', 1, 2);
        $this->assertSame([2, 1.0], [$house()->days, $house()->bags]);
    }

    public function test_sales_come_from_the_same_stock_and_farm_use_is_not_recorded_as_a_sale(): void
    {
        $sales = $this->person('sales-manager', 'sales');
        $this->stock(10, $sales);
        $sell = fn (array $with, int $bags, string $unit = 'bag') => $this->actingAs($sales)->post(route('sales.store'), $with + ['sale_date' => today()->toDateString(), 'walk_in_customer' => 'Sample customer', 'payment_type' => 'cash', 'payment_method' => 'cash',
            'lines' => [['product_id' => LitterStock::productId(), 'quantity' => $bags, 'unit_price' => 5000, 'unit' => $unit]]]);

        $sell([], 11)->assertSessionHasErrors('sale');
        $sell([], 1, 'kg')->assertSessionHasErrors('sale');
        $sell(['payment_method' => 'farm_consumption', 'staff_consumption' => 1, 'consumed_by' => 'Garden'], 2)->assertSessionHasErrors('sale');
        $this->assertSame(10.0, LitterStock::balance());
        $sell([], 4)->assertSessionHasNoErrors();
        $this->assertSame(6.0, LitterStock::balance());
        $this->post(route('litter.store'), $this->use(['bags' => 7]))->assertSessionHasErrors('bags');
        $this->assertSame(4.0, LitterStock::totals(today()->toDateString(), today()->toDateString())['sold']);
    }
}
