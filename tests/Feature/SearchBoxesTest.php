<?php

namespace Tests\Feature;

use App\Models\{Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every search box must work on each database the system runs on. */
class SearchBoxesTest extends TestCase
{
    use RefreshDatabase;

    public function test_searching_does_not_crash(): void
    {
        $this->seed();
        $admin = User::create(['username' => 'boss', 'name' => 'boss', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'system-admin')->value('id'), 'is_active' => true, 'must_change_password' => false]);
        $finance = User::create(['username' => 'fin', 'name' => 'fin', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'finance-manager')->value('id'), 'is_active' => true, 'must_change_password' => false]);
        foreach ([[$finance, route('owner.customers', ['q' => 'a', 'search' => 'a'])], [$admin, route('batches.index', ['q' => 'a', 'search' => 'a'])],
            [$finance, route('finance.transactions.index', ['q' => 'a', 'search' => 'a', 'view' => 'register'])], [$finance, route('finance.accounts.index', ['q' => 'a', 'search' => 'a', 'view' => 'staff'])],
            [$finance, route('finance.posting.index', ['q' => 'a'])], [$finance, route('dashboard', ['tq' => 'a'])]] as [$user, $url]) {
            $this->assertSame(200, $this->actingAs($user)->get($url)->getStatusCode(), $url);
        }
    }
}
