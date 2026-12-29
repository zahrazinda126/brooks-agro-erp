<?php

namespace Tests\Feature;

use App\Models\{Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordEyeTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_password_pages_load_the_eye(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('js/password-eye.js');
        $role = Role::create(['code' => 'cashier', 'name' => 'Cashier', 'rank' => 40, 'is_active' => true]);
        $user = User::create(['username' => 'amina', 'name' => 'Amina', 'password' => 'secret-pass', 'role_id' => $role->id, 'is_active' => true, 'must_change_password' => true]);
        $this->actingAs($user)->get(route('password.change'))->assertOk()->assertSee('js/password-eye.js');
    }
}
