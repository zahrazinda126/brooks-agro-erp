<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Department, Role, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function person(string $role): User
    {
        return User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'department_id' => Department::where('code', 'all')->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    private function config(array $change = []): array
    {
        return $change + ['security_max_login_attempts' => 5, 'security_lockout_minutes' => 15, 'security_password_min_length' => 8, 'security_password_expiry_days' => 90, 'security_password_history' => 3, 'reason' => 'Test'];
    }

    public function test_every_tab_opens_for_the_administrator(): void
    {
        $this->actingAs($this->person('system-admin'));
        foreach (['identity' => 'Farm name', 'switches' => 'System switches', 'configuration' => 'Not connected yet', 'numbering' => 'SAL-0001/'] as $tab => $text) {
            $this->get(route('executive.index', ['screen' => 'settings', 'tab' => $tab]))->assertOk()->assertSee($text)->assertSee('Users &amp; roles', false);
        }
        $this->get(route('executive.index', ['screen' => 'security']))->assertOk()->assertSee('Staff without an account');
    }

    public function test_farm_details_reach_the_menu_the_sign_in_page_and_the_excel_files(): void
    {
        $admin = $this->person('system-admin');
        $this->actingAs($admin)->put(route('system.settings.identity'), ['name' => 'Green Hill Farm', 'phone' => '+256 700 000 000', 'address' => 'Mpigi', 'email' => '', 'reason' => 'New name'])->assertSessionHasNoErrors();
        $this->get(route('dashboard'))->assertSee('Green Hill Farm');
        $this->assertSame('+256 700 000 000', config('farm.phone'));
        $this->assertStringContainsString('New name', AuditLog::where('event', 'setting_updated')->value('description'));
        auth()->logout();
        $this->get(route('login'))->assertSee('Green Hill Farm');
    }

    public function test_the_sign_in_rules_are_obeyed_and_bad_values_refused(): void
    {
        $admin = $this->person('system-admin');
        $this->actingAs($admin)->put(route('system.settings.configuration'), $this->config(['security_password_min_length' => 4]))->assertSessionHasErrors('security_password_min_length');
        $this->put(route('system.settings.configuration'), $this->config(['reason' => '']))->assertSessionHasErrors('reason');
        $this->assertSame(5, Setting::get('security.max_login_attempts', 5));
        $this->put(route('system.settings.configuration'), $this->config(['security_max_login_attempts' => 3]))->assertSessionHasNoErrors();

        $worker = $this->person('cashier');
        auth()->logout();
        foreach (range(1, 3) as $try) $this->post(route('login.store'), ['username' => 'cashier', 'password' => 'wrong']);
        $this->assertTrue($worker->fresh()->isLocked());
    }

    public function test_only_the_administrator_may_change_settings(): void
    {
        $this->actingAs($this->person('director'))->put(route('system.settings.identity'), ['name' => 'X', 'reason' => 'x'])->assertForbidden();
        $this->put(route('system.settings.configuration'), $this->config())->assertForbidden();
    }
}
