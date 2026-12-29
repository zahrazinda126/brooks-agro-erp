<?php

namespace Tests\Feature;

use App\Models\{Department, Employee, EmployeeRecord, Receivable, Role, Sale, User};
use App\Services\AttendanceRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The same page is not listed twice, and the same fact is not recorded twice. */
class NoDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function person(string $role, array $extra = []): User
    {
        return User::create($extra + ['username' => 'u-'.$role, 'name' => 'Tester', 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    public function test_no_role_has_the_same_page_twice_in_its_menu(): void
    {
        foreach (Role::pluck('code') as $role) {
            $user = $this->person($role);
            $this->actingAs($user);
            $page = new \DOMDocument();
            @$page->loadHTML('<?xml encoding="utf-8"?>'.view('partials.sidebar', ['user' => $user])->render());
            $links = [];
            foreach ((new \DOMXPath($page))->query('//a[contains(@class, "nav-link")]') as $link) {
                $links[] = $link->getAttribute('href');
            }
            $this->assertNotEmpty($links, $role);
            $this->assertSame([], array_keys(array_filter(array_count_values($links), fn ($times) => $times > 1)), $role);
        }
    }

    public function test_a_person_has_one_attendance_record_a_day(): void
    {
        $employee = Employee::create(['staff_no' => 'BAF 951', 'first_name' => 'Amina', 'last_name' => 'Tester', 'status' => 'active', 'employment_type' => 'permanent']);
        $worker = $this->person('casual-worker', ['employee_id' => $employee->id]);
        AttendanceRecorder::markPresent($worker, 'sign-in');
        AttendanceRecorder::markPresent($worker, 'saved system activity');
        $record = EmployeeRecord::where('employee_id', $employee->id)->sole();
        $this->assertSame('Automatically marked present from sign-in.', $record->details);

        $this->actingAs($this->person('hr-manager'));
        foreach (['Came at 9:30', 'Left early'] as $note) {
            $this->post(route('hr.records.store', 'attendance'), ['employee_id' => $employee->id, 'recorded_on' => today()->toDateString(), 'details' => $note])->assertSessionHasNoErrors();
        }
        $this->assertSame("Came at 9:30\nLeft early", EmployeeRecord::where('employee_id', $employee->id)->sole()->details);

        $this->post(route('hr.records.store', 'attendance'), ['employee_id' => $employee->id, 'recorded_on' => today()->subDay()->toDateString(), 'details' => 'On duty'])->assertSessionHasNoErrors();
        $this->assertSame(2, EmployeeRecord::where('employee_id', $employee->id)->count());
    }

    public function test_a_customer_debt_is_not_collected_by_both_finance_and_sales(): void
    {
        $finance = $this->person('finance-manager');
        $sale = Sale::create(['invoice_number' => 'INV-T1', 'sale_date' => today(), 'customer_name' => 'Kato', 'payment_type' => 'credit', 'subtotal' => 100000, 'discount' => 0, 'total' => 100000, 'amount_paid' => 0, 'balance' => 100000, 'status' => 'credit', 'sold_by' => $finance->id]);
        $due = Receivable::create(['customer_name' => 'Kato', 'invoice_number' => 'INV-T1', 'invoice_date' => today(), 'description' => 'Farm sale', 'amount' => 100000, 'amount_paid' => 0, 'status' => 'open', 'recorded_by' => $finance->id]);
        $receive = fn (int $amount) => $this->actingAs($finance)->post(route('finance.transactions.store'), [
            'transaction_date' => today()->toDateString(), 'transaction_category' => 'revenue', 'receipt_kind' => 'customer_payment', 'receivable_id' => $due->id,
            'account_group' => 'Other Income', 'entry_account' => 'Other Income', 'department_id' => Department::where('code', 'finance')->value('id'), 'cost_centre' => 'Payroll',
            'account' => 'Cash on Hand', 'counterparty' => 'Kato', 'amount' => $amount, 'payment_method' => 'cash', 'reference' => 'R-'.$amount, 'description' => 'Invoice paid',
        ]);

        $receive(40000)->assertSessionHasNoErrors();
        $this->assertSame(['60000.00', '40000.00', 'partly_paid'], array_values($sale->fresh()->only(['balance', 'amount_paid', 'status'])));
        $receive(60000)->assertSessionHasNoErrors();
        $this->assertSame(['0.00', 'paid'], array_values($sale->fresh()->only(['balance', 'status'])));

        // A sale left owing by the old behaviour: Sales is told the invoice is already settled.
        $sale->fresh()->update(['balance' => 100000, 'amount_paid' => 0, 'status' => 'credit']);
        $collect = fn (int $amount) => $this->actingAs($finance)->post(route('sales.payments.store', $sale), ['paid_on' => today()->toDateString(), 'amount' => $amount, 'payment_method' => 'cash', 'farm_account' => 'Cash on Hand', 'reference' => 'S-1']);
        $collect(100000)->assertRedirect()->assertSessionHasErrors('amount');
        $this->assertSame('100000.00', $due->fresh()->amount_paid);

        // With money still owed, Sales receives it as usual.
        $due->fresh()->update(['amount_paid' => 70000, 'status' => 'open']);
        $sale->fresh()->update(['amount_paid' => 70000, 'balance' => 30000, 'status' => 'partly_paid']);
        $collect(30000)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['paid', 'paid'], [$sale->fresh()->status, $due->fresh()->status]);
    }
}
