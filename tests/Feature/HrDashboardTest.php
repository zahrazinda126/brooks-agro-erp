<?php

namespace Tests\Feature;

use App\Models\{Department, Employee, EmployeeRecord, Role, User};
use App\Services\HrOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->hr = User::create(['username' => 'hr', 'name' => 'Hanna', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'hr-manager')->value('id'), 'department_id' => Department::where('code', 'hr')->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    private function staff(string $number, string $name, array $extra = []): Employee
    {
        return Employee::create($extra + ['staff_no' => $number, 'first_name' => $name, 'last_name' => 'Tester', 'status' => 'active', 'employment_type' => 'permanent']);
    }

    private function record(Employee $person, string $type, string $from, ?string $to = null, array $extra = []): void
    {
        EmployeeRecord::create($extra + ['employee_id' => $person->id, 'type' => $type, 'recorded_on' => $from, 'ends_on' => $to, 'status' => 'recorded', 'details' => 'x', 'created_by' => $this->hr->id]);
    }

    private function day(int $offset): string
    {
        return today()->addDays($offset)->toDateString();
    }

    public function test_contracts_use_the_newest_one_on_file(): void
    {
        $renewed = $this->staff('BAF 951', 'Renewed', ['expected_end_date' => $this->day(-5)]);
        $this->record($renewed, 'contracts', $this->day(-400), $this->day(-10));
        $this->record($renewed, 'contracts', $this->day(-9), $this->day(300));
        $this->record($this->staff('BAF 952', 'Soon'), 'contracts', $this->day(-90), $this->day(10));
        $this->staff('BAF 953', 'Over', ['expected_end_date' => $this->day(-3)]);
        $this->staff('BAF 954', 'Gone', ['expected_end_date' => $this->day(-3), 'status' => 'terminated']);

        $rows = app(HrOverview::class)->build($this->hr)['contracts'];
        $this->assertSame(['Over', 'Soon'], $rows->pluck('person.first_name')->all());
        $this->assertSame([-3, 10], $rows->pluck('days')->all());
    }

    public function test_leave_and_attendance_count_each_person_once_and_only_today(): void
    {
        $away = $this->staff('BAF 951', 'Away');
        $back = $this->staff('BAF 952', 'Back');
        $this->record($away, 'leave', $this->day(-2), $this->day(3));
        $this->record($back, 'leave', $this->day(-9), $this->day(-1));
        $this->record($back, 'leave', $this->day(-20)); // one old day, no end date
        $this->record($back, 'attendance', $this->day(0));
        $this->record($back, 'attendance', $this->day(0));

        $data = app(HrOverview::class)->build($this->hr);
        $this->assertSame(['Away'], $data['leave']->pluck('employee.first_name')->all());
        $this->assertSame(1, $data['attendance']->last()['count']);
        $this->assertSame('1', collect($data['cards'])->firstWhere('label', 'Present today')['value']);
    }

    public function test_the_dashboard_opens_empty_and_with_staff_and_keeps_the_trends(): void
    {
        $this->actingAs($this->hr)->get(route('dashboard'))->assertOk()->assertSee('Human resources')->assertSee('No contract ends in the next 30 days');
        $this->record($this->staff('BAF 951', 'Soon'), 'contracts', $this->day(-90), $this->day(1));
        $this->get(route('dashboard'))->assertOk()->assertSee('1 day left')->assertSee('Missing: phone, department, start date, national ID')->assertSee('Trends and comparison with last year');
        $this->get(route('dashboard', ['dash_year' => now()->year]))->assertOk();
    }
}
