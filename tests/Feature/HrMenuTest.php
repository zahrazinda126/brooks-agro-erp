<?php

namespace Tests\Feature;

use App\Models\{Department, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Every HR job has one place in the menu, and old addresses still lead to it. */
class HrMenuTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->hr = User::create(['username' => 'hr', 'name' => 'Hanna', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'hr-manager')->value('id'), 'department_id' => Department::where('code', 'hr')->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    /** @return array{links: array<string>} */
    private function menu(): array
    {
        $html = $this->actingAs($this->hr)->get(route('dashboard'))->assertOk()->getContent();
        $page = new \DOMDocument();
        @$page->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $find = new \DOMXPath($page);
        foreach ($find->query('//nav[@id="drawer"]//details') as $group) {
            $this->assertGreaterThan(0, $find->query('.//a', $group)->length, 'Empty menu heading: '.trim($group->textContent));
        }

        return [
            'links' => collect(iterator_to_array($find->query('//nav[@id="drawer"]//a[contains(@class, "nav-link")]')))->map(fn ($a) => $a->getAttribute('href'))->all(),
        ];
    }

    public function test_the_menu_lists_each_job_once_and_keeps_them_all(): void
    {
        $menu = $this->menu();
        $this->assertSame($menu['links'], array_values(array_unique($menu['links'])));
        $jobs = [route('employees.index'), route('hr.temporary.index'), route('hr.accommodation.index'), route('hr.consumables.index'),
            route('hr.vehicles.index'), route('hr.fleet.index'), route('payroll.index'), route('poultry.performance.index'), route('communications.index')];
        foreach (['attendance', 'leave', 'overtime', 'contracts', 'advances', 'welfare', 'employee-medical', 'discipline', 'training'] as $module) {
            $jobs[] = route('hr.records.index', ['module' => $module]);
        }
        $this->assertSame([], array_values(array_diff($jobs, $menu['links'])));
        $this->assertNotContains(route('hr.on-farm'), $menu['links']);
    }

    public function test_budget_and_assets_appear_once_when_hr_is_given_them(): void
    {
        foreach (['budget', 'assets'] as $key) {
            DB::table('module_role')->updateOrInsert(['module_id' => DB::table('modules')->where('key', $key)->value('id'), 'role_id' => $this->hr->role_id], ['can_view' => true]);
        }
        $links = array_count_values($this->menu()['links']);
        $this->assertSame(1, $links[route('department-budget.index')] ?? 0);
        $this->assertSame(1, $links[route('finance.assets.index')] ?? 0);
    }

    public function test_old_addresses_lead_to_the_page_that_is_kept(): void
    {
        $this->actingAs($this->hr);
        $this->get('/hr/data-entry')->assertRedirect('/hr/employees');
        $this->get('/hr/performance')->assertRedirect('/poultry/performance');
        $this->get('/hr/staff-welfare-budget?week=2026-12-21')->assertRedirect(route('department-budget.index', ['week' => '2026-12-21']));
        $this->get(route('hr.on-farm'))->assertOk()->assertSee('Room Register')->assertSee('Hostel Items');
    }
}
