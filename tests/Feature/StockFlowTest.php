<?php

namespace Tests\Feature;

use App\Models\{AnimalGroup, AuditLog, BirdConsumption, Department, EggCollection, EggGrade, Employee, FeedConsumption, FeedType, FinancialTransaction, Module, PoultryHouse, PoultryHouseAssignment, Role, Sale, SaleProduct, User};
use App\Services\SellableStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private User $approver;
    private Department $poultry;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['sales', 'returns', 'approvals', 'batches', 'bird-consumption', 'feed-consumption', 'livestock', 'goats', 'hr'] as $i => $key) {
            Module::firstOrCreate(['key' => $key], ['name' => ucfirst($key), 'group' => 'Admin', 'sort_order' => $i, 'is_worker_module' => false, 'is_active' => true]);
        }
        $this->poultry = Department::firstOrCreate(['code' => 'poultry'], ['name' => 'Poultry', 'is_active' => true]);
        $role = Role::create(['code' => 'test-admin', 'name' => 'Admin', 'is_superuser' => true, 'rank' => 1, 'is_active' => true]);
        [$this->user, $this->approver] = array_map(fn ($name) => User::create(['username' => $name, 'name' => $name, 'password' => 'secret-pass', 'role_id' => $role->id, 'is_active' => true, 'must_change_password' => false]), ['entry', 'approver']);
        $finance = Role::firstOrCreate(['code' => 'finance-manager'], ['name' => 'Finance Manager', 'rank' => 3, 'is_active' => true]);
        $this->approver->update(['role_id' => $finance->id]);
        $finance->forceFill(['is_superuser' => true])->save();
        $this->actingAs($this->user);
    }

    private function batch(string $code, int $birds): AnimalGroup
    {
        return AnimalGroup::create(['code' => $code, 'department_id' => $this->poultry->id, 'purpose' => 'layer', 'received_date' => today()->subDays(300)->toDateString(), 'quantity_received' => $birds, 'current_quantity' => $birds, 'status' => 'active']);
    }

    private function house(string $number, ?AnimalGroup $batch, int $birds): PoultryHouse
    {
        return PoultryHouse::create(['house_number' => $number, 'animal_group_id' => $batch?->id, 'bird_quantity' => $birds, 'is_active' => true]);
    }

    private function sell(array $lines, bool $internal = false)
    {
        return $this->post(route('sales.store'), ['sale_date' => today()->toDateString(), 'payment_type' => 'cash', 'lines' => $lines]
            + ($internal ? ['staff_consumption' => 1, 'consumed_by' => 'Kitchen'] : ['walk_in_customer' => 'Jane Buyer', 'payment_method' => 'cash']));
    }

    private function reject(Sale $sale): void
    {
        $this->actingAs($this->approver)->post(route('approvals.decide', $sale->approvals()->firstOrFail()), ['decision' => 'rejected', 'decision_note' => 'Not agreed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->user);
    }

    public function test_rejected_internal_use_puts_stock_back_and_reverses_the_expense(): void
    {
        $honey = SaleProduct::create(['code' => 'HON', 'name' => 'Honey', 'category' => 'other', 'unit' => 'kg', 'unit_price' => 1000, 'stock_quantity' => 10, 'is_active' => true]);
        $this->sell([['product_id' => $honey->id, 'quantity' => 4, 'unit_price' => 1000]], true)->assertSessionHasNoErrors();
        $this->assertEquals(6, $honey->fresh()->stock_quantity);

        $sale = Sale::firstOrFail();
        $line = $sale->lines()->firstOrFail();
        DB::table('sales_returns')->insert(['sale_id' => $sale->id, 'sale_line_id' => $line->id, 'returned_on' => today(), 'quantity' => 1, 'refund_amount' => 0, 'reason' => 'Unused', 'recorded_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
        $honey->increment('stock_quantity', 1);
        $this->reject($sale);

        $this->assertEquals(10, $honey->fresh()->stock_quantity, 'what was already returned is not added twice');
        $this->assertSame(['void', 'rejected'], [$sale->fresh()->status, $sale->fresh()->approval_status]);
        $this->assertEquals(0, FinancialTransaction::where('transaction_category', 'internal_product_use')->sum('amount'));
        $this->assertSame(2, FinancialTransaction::where('transaction_category', 'internal_product_use')->count());
        $this->post(route('sales.returns.store', $sale), ['sale_line_id' => $line->id, 'quantity' => 1, 'refund_amount' => 0, 'returned_on' => today()->toDateString(), 'reason' => 'Again'])->assertSessionHasErrors('sale');
        $this->assertEquals(10, $honey->fresh()->stock_quantity);
        $this->get(route('sales.show', $sale))->assertOk()->assertSee('Its stock was put back');
    }

    public function test_rejected_internal_use_returns_birds_to_their_house(): void
    {
        $batch = $this->batch('B-001', 50);
        $house = $this->house('Test house 1', $batch, 50);
        $line = [['category' => 'poultry', 'description' => 'Off layer', 'unit' => 'bird', 'quantity' => 50, 'unit_price' => 100, 'poultry_house_id' => $house->id]];
        $this->sell($line, true)->assertSessionHasNoErrors();
        $this->assertSame([null, 0, 0], [$house->fresh()->animal_group_id, $house->fresh()->bird_quantity, $batch->fresh()->current_quantity]);

        $this->reject(Sale::firstOrFail());
        $this->assertSame([$batch->id, 50, 50, 0], [$house->fresh()->animal_group_id, $house->fresh()->bird_quantity, $batch->fresh()->current_quantity, (int) $batch->fresh()->total_sold]);

        // If another flock moved in meanwhile, its house count is left alone.
        $this->sell($line, true)->assertSessionHasNoErrors();
        $other = $this->batch('B-002', 20);
        $house->refresh()->update(['animal_group_id' => $other->id, 'bird_quantity' => 20]);
        $this->reject(Sale::latest('id')->firstOrFail());
        $this->assertSame([$other->id, 20, 50], [$house->fresh()->animal_group_id, $house->fresh()->bird_quantity, $batch->fresh()->current_quantity]);
        $this->assertTrue(AuditLog::where('event', 'birds_need_a_house')->exists());
    }

    public function test_one_sale_cannot_take_the_same_stock_twice(): void
    {
        $grade = EggGrade::firstOrCreate(['code' => 'test-large'], ['name' => 'Large', 'eggs_per_tray' => 30, 'is_defect' => false, 'is_active' => true]);
        $batch = $this->batch('B-001', 100);
        $collection = EggCollection::create(['animal_group_id' => $batch->id, 'department_id' => $this->poultry->id, 'collected_on' => today(), 'session' => 'morning', 'total_eggs' => 300, 'recorded_by' => $this->user->id, 'recorded_at' => now(), 'status' => 'approved']);
        DB::table('egg_collection_lines')->insert(['egg_collection_id' => $collection->id, 'egg_grade_id' => $grade->id, 'trays' => 10, 'total_eggs' => 300, 'created_at' => now(), 'updated_at' => now()]);
        $eggs = SaleProduct::create(['code' => 'EGG', 'name' => 'Large eggs', 'category' => 'eggs', 'unit' => 'tray', 'unit_price' => 100, 'egg_grade_id' => $grade->id, 'is_active' => true]);
        $honey = SaleProduct::create(['code' => 'HON', 'name' => 'Honey', 'category' => 'other', 'unit' => 'kg', 'unit_price' => 100, 'stock_quantity' => 10, 'is_active' => true]);
        $twice = fn ($product, $a, $b) => array_map(fn ($q) => ['product_id' => $product->id, 'quantity' => $q, 'unit_price' => 100], [$a, $b]);

        $this->sell($twice($eggs, 6, 6))->assertSessionHasErrors('sale');
        $this->sell($twice($honey, 6, 6))->assertSessionHasErrors('sale');
        $this->assertSame(0, Sale::count());
        $this->sell($twice($eggs, 6, 4))->assertSessionHasNoErrors();
        $this->sell($twice($honey, 6, 4))->assertSessionHasNoErrors();
        $this->assertEquals(0, $honey->fresh()->stock_quantity);
    }

    public function test_closing_a_batch_frees_its_houses(): void
    {
        $batch = $this->batch('B-001', 50);
        $house = $this->house('Test house 1', $batch, 50);
        $worker = Employee::create(['staff_no' => 'W-1', 'first_name' => 'W', 'last_name' => 'One', 'status' => 'active']);
        PoultryHouseAssignment::create(['poultry_house_id' => $house->id, 'employee_id' => $worker->id, 'assigned_from' => today()->subDays(9), 'assigned_by' => $this->user->id]);

        $this->post(route('batches.close', $batch), ['reason' => 'End of cycle'])->assertSessionHasNoErrors();
        $this->assertSame('closed', $batch->fresh()->status);
        $this->assertSame([null, 0], [$house->fresh()->animal_group_id, $house->fresh()->bird_quantity]);
        $this->assertSame(0, $house->activeAssignments()->count());
    }

    public function test_migration_frees_only_houses_of_closed_batches(): void
    {
        [$closed, $active] = [$this->batch('B-001', 10), $this->batch('B-002', 20)];
        $closed->update(['status' => 'closed', 'closed_date' => today()->subDays(3)]);
        [$stuck, $used] = [$this->house('Test house 1', $closed, 10), $this->house('Test house 2', $active, 20)];

        $migration = require database_path('migrations/2026_12_25_000003_track_house_of_consumed_birds_and_free_closed_batches.php');
        $migration->down();
        $migration->up();
        $this->assertSame([null, 0], [$stuck->fresh()->animal_group_id, $stuck->fresh()->bird_quantity]);
        $this->assertSame([$active->id, 20], [$used->fresh()->animal_group_id, $used->fresh()->bird_quantity]);
        $this->assertSame(1, AuditLog::where('event', 'house_freed')->count());
    }

    public function test_birds_used_on_the_farm_leave_their_house(): void
    {
        $batch = $this->batch('B-001', 52);
        [$one, $two] = [$this->house('Test house 1', $batch, 30), $this->house('Test house 2', $batch, 20)]; // 2 are in the sick bay
        $use = fn (int $quantity, ?PoultryHouse $house = null) => $this->post(route('consumption.store'), ['animal_group_id' => $batch->id, 'poultry_house_id' => $house?->id, 'consumed_on' => today()->toDateString(), 'quantity' => $quantity, 'purpose' => 'staff_meals', 'authorised_name' => 'Manager']);

        $this->get(route('consumption.create'))->assertOk()->assertSee('Test house 1');
        $use(5)->assertSessionHasErrors('poultry_house_id');
        $use(21, $two)->assertSessionHasErrors('quantity');
        $use(5, $this->house('Test house 3', $this->batch('B-002', 9), 9))->assertSessionHasErrors('poultry_house_id');
        $this->assertSame(0, BirdConsumption::count());

        $use(5, $one)->assertSessionHasNoErrors();
        $this->assertSame([47, 25, 20], [$batch->fresh()->current_quantity, $one->fresh()->bird_quantity, $two->fresh()->bird_quantity]);
        $use(2)->assertSessionHasNoErrors(); // the sick bay birds
        $this->assertSame([45, 25, 20], [$batch->fresh()->current_quantity, $one->fresh()->bird_quantity, $two->fresh()->bird_quantity]);
        $use(20, $two)->assertSessionHasNoErrors();
        $this->assertNull($two->fresh()->animal_group_id);
        $use(5)->assertSessionHasNoErrors(); // only one house left
        $this->assertSame([20, 20], [$batch->fresh()->current_quantity, $one->fresh()->bird_quantity]);
        $this->get(route('consumption.index'))->assertOk()->assertSee('Test house 1');
    }

    public function test_animals_sold_reduce_the_group(): void
    {
        $group = DB::table('livestock_groups')->insertGetId(['unit_code' => 'goats', 'group_code' => 'G-01', 'source' => 'purchased', 'acquired_on' => today()->subDays(20)->toDateString(), 'initial_quantity' => 10, 'current_quantity' => 10, 'recorded_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
        $record = fn (string $type, $quantity, ?string $unit = null) => $this->post(route('operations.livestock.store', ['goats', 'production']), ['livestock_group_id' => $group, 'recorded_on' => today()->toDateString(), 'production_type' => $type, 'quantity' => $quantity, 'measure_unit' => $unit]);
        $count = fn () => (int) DB::table('livestock_groups')->where('id', $group)->value('current_quantity');

        $record('animal_sale', 11)->assertSessionHasErrors('quantity');
        $record('animal_sale', 1.5)->assertSessionHasErrors('quantity');
        $record('sale', 2, 'goats')->assertSessionHasErrors('production_type');
        $this->assertSame(10, $count());
        $record('animal_sale', 3)->assertSessionHasNoErrors();
        $record('sale', 5, 'litres')->assertSessionHasNoErrors();
        $this->assertSame(7, $count());
        $this->assertSame(7.0, (new SellableStock)->onHand(today())->firstWhere('item', 'G-01')['quantity']);
        $this->get(route('operations.livestock.section', ['goats', 'production']))->assertOk()->assertSee('Animals sold');
    }

    public function test_approved_feed_is_kept_and_only_the_extra_is_added(): void
    {
        $batch = $this->batch('B-001', 50);
        $house = $this->house('Test house 1', $batch, 50);
        $mixed = FeedType::firstOrCreate(['code' => 'mixed-feed'], ['name' => 'Mixed feed', 'is_active' => true]);
        $maize = FeedType::create(['code' => 'test-maize', 'name' => 'Test maize', 'is_active' => true]);
        $soya = FeedType::create(['code' => 'test-soya', 'name' => 'Test soya', 'is_active' => true]);
        foreach ([$maize, $soya] as $feed) DB::table('feed_stock_movements')->insert(['unit_code' => 'poultry', 'movement_date' => today()->toDateString(), 'movement_type' => 'received', 'feed_name' => $feed->name, 'quantity_kg' => 500, 'recorded_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
        $give = fn ($kg) => $this->post(route('daily.feed-given.store', $batch), ['poultry_house_id' => $house->id, 'quantity_kg' => $kg]);
        $take = fn (FeedType $feed, $kg) => $this->post(route('daily.feed.store', $batch), ['poultry_house_id' => $house->id, 'use' => [$feed->id => 1], 'loose' => [$feed->id => 1], 'loose_kg' => [$feed->id => $kg]]);
        $rows = fn (FeedType $feed) => FeedConsumption::where('feed_type_id', $feed->id)->orderBy('id')->get()->map(fn ($r) => [$r->status, (float) $r->quantity_kg])->all();
        $taken = fn (FeedType $feed) => (float) DB::table('feed_stock_movements')->where('feed_name', $feed->name)->where('movement_type', 'consumed')->sum('quantity_kg');

        // Mixed feed given to the birds.
        $give(40)->assertSessionHasNoErrors();
        $give(50)->assertSessionHasNoErrors();
        $this->assertSame([['submitted', 50.0]], $rows($mixed), 'an unapproved figure is corrected, not added to');
        FeedConsumption::query()->update(['status' => 'approved']);
        $give(65)->assertSessionHasNoErrors();
        $give(70)->assertSessionHasNoErrors();
        $this->assertSame([['approved', 50.0], ['submitted', 20.0]], $rows($mixed));
        $give(45)->assertSessionHasErrors('quantity_kg');
        $this->assertSame([['approved', 50.0], ['submitted', 20.0]], $rows($mixed));

        // Ingredients taken for mixing.
        $take($maize, 100)->assertSessionHasNoErrors();
        FeedConsumption::where('feed_type_id', $maize->id)->update(['status' => 'approved']);
        $take($soya, 30)->assertSessionHasNoErrors();
        $this->assertSame([['approved', 100.0]], $rows($maize), 'approved feed survives saving another feed');
        $this->assertSame([['approved', 50.0], ['submitted', 20.0]], $rows($mixed), 'mixed feed is not touched');
        $this->assertSame([100.0, 30.0], [$taken($maize), $taken($soya)]);
        $take($maize, 120.5)->assertSessionHasNoErrors();
        $this->assertSame([['approved', 100.0], ['submitted', 20.5]], $rows($maize));
        $this->assertSame(120.5, $taken($maize));
        $this->get(route('daily.feed', ['batch' => $batch, 'house' => $house->id]))->assertOk()->assertSee('value="120.5"', false);
        $take($maize, 90)->assertSessionHasErrors('use');
        $this->assertSame(120.5, $taken($maize));
        $take($mixed, 5)->assertSessionHasErrors('use');
    }
}
