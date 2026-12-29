<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeRecord;
use App\Models\FinancialTransaction;
use App\Models\Module;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\StaffSalaryWalletTransaction;
use App\Models\User;
use App\Services\LedgerPosting;
use App\Services\PayrollSettlement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollFlowTest extends TestCase
{
    use RefreshDatabase;

    private const HOLDING = PayrollSettlement::HOLDING_ACCOUNT;

    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['payroll', 'transactions', 'approvals', 'cash-book', 'bank-book'] as $i => $key) {
            Module::firstOrCreate(['key' => $key], ['name' => ucfirst($key), 'group' => 'Finance', 'sort_order' => $i, 'is_worker_module' => false, 'is_active' => true]);
        }
        foreach (['hr-manager', 'finance-manager', 'ceo', 'director'] as $i => $code) {
            $role = Role::updateOrCreate(['code' => $code], ['name' => $code, 'is_superuser' => true, 'rank' => $i + 1, 'is_active' => true]);
            $this->users[$code] = User::create(['username' => 'test-'.$code, 'name' => $code, 'password' => 'password', 'role_id' => $role->id, 'is_active' => true, 'must_change_password' => false]);
        }
    }

    private function employee(string $name, float $salary = 200000): Employee
    {
        $employee = Employee::create(['staff_no' => 'T-'.$name, 'first_name' => $name, 'last_name' => 'Tester', 'status' => 'active', 'base_salary' => $salary, 'pay_frequency' => 'monthly', 'payment_method' => 'cash']);
        $employee->forceFill(['on_payroll' => true])->save();

        return $employee;
    }

    private function advance(Employee $employee, float $amount, string $date = '2026-09-10'): EmployeeRecord
    {
        return EmployeeRecord::create(['employee_id' => $employee->id, 'type' => 'advances', 'recorded_on' => $date, 'status' => 'recorded', 'amount' => $amount, 'details' => 'Advance', 'created_by' => $this->users['hr-manager']->id]);
    }

    private function penalty(Employee $employee, float $amount, string $date = '2026-09-10'): EmployeeRecord
    {
        return EmployeeRecord::create(['employee_id' => $employee->id, 'type' => 'discipline', 'recorded_on' => $date, 'status' => 'approved', 'amount' => $amount, 'details' => 'Penalty', 'is_payroll_deduction' => true, 'payroll_deduction_status' => 'approved', 'created_by' => $this->users['hr-manager']->id]);
    }

    private function as(string $code): static
    {
        return $this->actingAs($this->users[$code]->fresh());
    }

    private function generate(string $from = '2026-09-01', string $to = '2026-09-30'): PayrollRun
    {
        $this->as('hr-manager')->post(route('payroll.generate'), ['frequency' => 'monthly', 'period_start' => $from, 'period_end' => $to])->assertSessionHasNoErrors()->assertRedirect();

        return PayrollRun::whereDate('period_start', $from)->firstOrFail();
    }

    private function decide(PayrollRun $run, string $role, string $decision): void
    {
        $approval = Approval::where('approvable_type', $run->getMorphClass())->where('approvable_id', $run->id)->latest('id')->firstOrFail();
        $this->as($role)->post(route('approvals.decide', $approval), ['decision' => $decision, 'decision_note' => 'Overtime is wrong'])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function approve(PayrollRun $run): PayrollRun
    {
        $this->as('hr-manager')->post(route('payroll.submit', $run))->assertRedirect();
        foreach (['finance-manager', 'ceo', 'director'] as $role) $this->decide($run, $role, 'approved');

        return $run->fresh();
    }

    private function fund(PayrollRun $run, Employee ...$employees): PayrollRun
    {
        $lines = $run->lines()->whereIn('employee_id', array_map(fn ($e) => $e->id, $employees))->pluck('id')->all();
        $this->as('finance-manager')->post(route('payroll.pay', $run), ['pay_date' => '2026-10-01', 'farm_account' => 'Cash on Hand', 'reference' => 'F-1', 'lines' => $lines])->assertSessionHasNoErrors()->assertRedirect();

        return $run->fresh();
    }

    private function line(PayrollRun $run, Employee $employee): PayrollLine
    {
        return $run->lines()->where('employee_id', $employee->id)->firstOrFail();
    }

    private function balance(string $account): float
    {
        return round(FinancialTransaction::all()->flatMap(fn ($t) => (new LedgerPosting)->lines($t))->where('account', $account)->sum(fn ($l) => $l['debit'] - $l['credit']), 2);
    }

    private function financeWithdrawal(Employee $employee, float $amount, array $overrides = [])
    {
        $department = Department::firstOrCreate(['code' => 'finance'], ['name' => 'Finance']);

        return $this->as('finance-manager')->post(route('finance.transactions.store'), $overrides + [
            'transaction_date' => '2026-10-02', 'transaction_category' => 'staff_payment', 'account_group' => 'Salary & Wages', 'entry_account' => 'Salary Withdrawal',
            'department_id' => $department->id, 'cost_centre' => 'Payroll', 'account' => 'Cash on Hand', 'counterparty' => $employee->fullName(),
            'amount' => $amount, 'payment_method' => 'cash', 'reference' => 'W-1', 'description' => 'Salary collected',
        ]);
    }

    // 1. Rejected payroll

    public function test_hr_can_reopen_correct_and_resubmit_a_rejected_payroll(): void
    {
        $employee = $this->employee('Amina');
        $run = $this->generate();
        $this->as('hr-manager')->post(route('payroll.submit', $run));
        $this->decide($run, 'finance-manager', 'rejected');
        $this->assertSame('rejected', $run->fresh()->status);

        $this->as('hr-manager')->get(route('payroll.show', $run))->assertOk()->assertSee('Reopen for correction')->assertSee('Overtime is wrong');
        $this->as('hr-manager')->post(route('payroll.reopen', $run))->assertRedirect(route('payroll.show', $run));
        $this->assertSame('draft', $run->fresh()->status);

        $run = $this->approve($run->fresh());
        $this->assertSame('approved', $run->status);
        $this->assertSame(2, $run->approvals()->count(), 'the rejected approval is kept as history');
        $this->assertSame('funded', $this->fund($run, $employee)->status);
    }

    public function test_only_hr_can_reopen_and_only_a_rejected_payroll(): void
    {
        $this->employee('Amina');
        $run = $this->generate();
        $this->as('hr-manager')->post(route('payroll.reopen', $run))->assertForbidden();
        $run->update(['status' => 'rejected']);
        $this->as('finance-manager')->post(route('payroll.reopen', $run))->assertForbidden();
        $this->assertSame('rejected', $run->fresh()->status);
    }

    // 2. Advances and penalties

    public function test_funding_one_employee_does_not_settle_another_employees_advance(): void
    {
        [$amina, $brian] = [$this->employee('Amina'), $this->employee('Brian')];
        [$first, $second] = [$this->advance($amina, 20000), $this->advance($brian, 30000)];
        $run = $this->fund($this->approve($this->generate()), $amina);

        $this->assertSame($run->id, $first->fresh()->payroll_run_id);
        $this->assertNull($second->fresh()->payroll_run_id);

        $run = $this->fund($run, $brian);
        $this->assertSame($run->id, $second->fresh()->payroll_run_id);
    }

    public function test_an_advance_and_penalty_recorded_after_generation_wait_for_the_next_payroll(): void
    {
        $employee = $this->employee('Amina');
        $run = $this->generate();
        $advance = $this->advance($employee, 25000, '2026-09-28');
        $penalty = $this->penalty($employee, 5000, '2026-09-28');
        $this->fund($this->approve($run), $employee);

        $this->assertNull($advance->fresh()->payroll_run_id);
        $this->assertSame('approved', $penalty->fresh()->payroll_deduction_status);

        $next = $this->generate('2026-10-01', '2026-10-31');
        $this->assertSame('25000.00', $this->line($next, $employee)->salary_advance);
        $this->assertSame('5000.00', $this->line($next, $employee)->penalties);
        $this->fund($this->approve($next), $employee);
        $this->assertSame($next->id, $advance->fresh()->payroll_run_id);
        $this->assertSame('processed', $penalty->fresh()->payroll_deduction_status);
    }

    public function test_an_advance_is_not_deducted_by_two_open_payrolls(): void
    {
        $employee = $this->employee('Amina');
        $this->advance($employee, 25000);
        $this->generate();
        $this->assertSame('0.00', $this->line($this->generate('2026-10-01', '2026-10-31'), $employee)->salary_advance);
    }

    public function test_an_advance_hr_reduces_to_an_instalment_stays_due_for_the_rest(): void
    {
        $employee = $this->employee('Amina');
        $advance = $this->advance($employee, 60000);
        $run = $this->generate();
        $line = $this->line($run, $employee);
        $this->as('hr-manager')->put(route('payroll.lines.update', [$run, $line]), ['salary_advance' => 20000] + $line->only(['basic_pay', 'allowances', 'overtime_pay', 'sacco', 'performance_adjustment', 'penalties', 'arrears', 'other_deductions', 'payment_status']) + ['notes' => null])->assertSessionHasNoErrors();
        $this->fund($this->approve($run), $employee);
        $this->assertNull($advance->fresh()->payroll_run_id, 'only part has been recovered');

        $next = $this->generate('2026-10-01', '2026-10-31');
        $this->assertSame('40000.00', $this->line($next, $employee)->salary_advance);
        $this->fund($this->approve($next), $employee);
        $this->assertSame($next->id, $advance->fresh()->payroll_run_id);
    }

    public function test_an_advance_larger_than_the_pay_carries_the_rest_forward(): void
    {
        $employee = $this->employee('Amina');
        $advance = $this->advance($employee, 250000);
        $line = $this->line($run = $this->generate(), $employee);
        $this->assertSame('0.00', $line->net_pay);
        $this->assertSame('190000.00', $line->salary_advance);
        $this->approve($run);
        $this->assertNull($advance->fresh()->payroll_run_id);
        $this->assertSame('60000.00', $this->line($this->generate('2026-10-01', '2026-10-31'), $employee)->salary_advance);
    }

    // 3. Withdrawals

    public function test_a_payroll_withdrawal_is_posted_from_the_holding_account(): void
    {
        $employee = $this->employee('Amina');
        $run = $this->fund($this->approve($this->generate()), $employee);
        $line = $this->line($run, $employee);
        $this->assertSame((float) $line->net_pay, $this->balance(self::HOLDING));

        $this->financeWithdrawal($employee, 50000)->assertSessionHasNoErrors();

        $entry = FinancialTransaction::where('entry_account', 'Salary Withdrawal')->sole();
        $this->assertSame([self::HOLDING, '50000.00', 'money_paid'], [$entry->account, $entry->amount, $entry->type]);
        $this->assertFalse($entry->isReversible());
        $this->assertSame((float) $line->net_pay - 50000, $this->balance(self::HOLDING));
        $this->assertSame('partly_paid', $run->fresh()->status);
    }

    public function test_a_finance_withdrawal_leaves_the_holding_account_and_finishes_the_payroll(): void
    {
        $employee = $this->employee('Amina');
        $run = $this->fund($this->approve($this->generate()), $employee);
        $net = (float) $this->line($run, $employee)->net_pay;

        $this->financeWithdrawal($employee, 50000)->assertSessionHasNoErrors();
        $this->assertSame('partly_paid', $run->fresh()->status);
        $this->financeWithdrawal($employee, $net - 50000, ['reference' => 'W-2'])->assertSessionHasNoErrors();

        $this->assertSame([self::HOLDING], FinancialTransaction::where('entry_account', 'Salary Withdrawal')->distinct()->pluck('account')->all());
        $this->assertSame([self::HOLDING], StaffSalaryWalletTransaction::where('type', 'withdrawal')->distinct()->pluck('company_account')->all());
        $this->assertSame(0.0, $this->balance(self::HOLDING));
        $this->assertSame('paid', $run->fresh()->status);
        $this->assertNotNull($run->fresh()->paid_at);

        $this->financeWithdrawal($employee, 1000, ['reference' => 'W-3'])->assertSessionHasErrors('amount');
    }

    public function test_cash_and_bank_books_count_funding_but_not_the_withdrawal_again(): void
    {
        $employee = $this->employee('Amina');
        $employee->update(['bank_account' => '001']);
        $run = $this->fund($this->approve($this->generate()), $employee);
        $net = (float) $this->line($run, $employee)->net_pay;
        $this->financeWithdrawal($employee, 50000);
        $this->financeWithdrawal($employee, 50000, ['payment_method' => 'bank', 'reference' => 'W-2'])->assertSessionHasNoErrors();

        $this->assertSame(-$net, (float) $this->as('finance-manager')->get(route('finance.cash-book.index'))->assertOk()->viewData('balance'));
        $this->assertSame(0.0, (float) $this->as('finance-manager')->get(route('finance.bank-book.index'))->assertOk()->viewData('balance'));
    }

    // 4. Employees with no net pay

    public function test_an_employee_with_no_net_pay_does_not_keep_the_payroll_open(): void
    {
        [$amina, $brian] = [$this->employee('Amina'), $this->employee('Brian')];
        $advance = $this->advance($brian, 190000);
        $run = $this->approve($this->generate());
        $this->assertSame('0.00', $this->line($run, $brian)->net_pay);
        $this->assertSame($run->id, $advance->fresh()->payroll_run_id, 'the advance was recovered in full');

        $this->as('finance-manager')->get(route('payroll.show', $run))->assertOk()->assertDontSee('Fund Brian Tester')->assertSee('Fund Amina Tester');
        $run = $this->fund($run, $amina);
        $this->assertSame('funded', $run->status);
        $this->as('finance-manager')->get(route('payroll.show', $run))->assertOk()->assertSee('No pay due');
        $this->financeWithdrawal($amina, (float) $this->line($run, $amina)->net_pay);
        $this->assertSame('paid', $run->fresh()->status);
    }

    public function test_a_payroll_where_nobody_has_net_pay_finishes_on_approval(): void
    {
        $this->advance($employee = $this->employee('Amina'), 190000);
        $this->assertSame('paid', $this->approve($this->generate())->status);
        $this->assertSame('0.00', $this->line(PayrollRun::sole(), $employee)->wallet_credited);
    }

    public function test_payroll_screens_open_after_funding(): void
    {
        $employee = $this->employee('Amina');
        $run = $this->fund($this->approve($this->generate()), $employee);
        $this->as('finance-manager')->get(route('payroll.lines.withdraw-form', [$run, $this->line($run, $employee)]))->assertOk()->assertSee('Open Transaction Centre');
        $this->as('finance-manager')->get(route('payroll.salary-accounts.show', $employee))->assertOk();
        $this->as('finance-manager')->get(route('finance.transactions.create'))->assertOk()->assertSee('salaryHoldingAccount', false);
    }

    // Payrolls that were already in progress when the deductions table is added

    public function test_the_migration_reserves_open_deductions_and_repairs_stuck_payrolls(): void
    {
        [$amina, $brian] = [$this->employee('Amina'), $this->employee('Brian')];
        $this->advance($brian, 190000);
        $stuck = $this->fund($this->approve($this->generate()), $amina);
        $this->financeWithdrawal($amina, (float) $this->line($stuck, $amina)->net_pay);
        $stuck->fresh()->update(['status' => 'partly_funded', 'paid_at' => null]);
        $later = $this->advance($amina, 25000, '2026-10-05');
        $open = $this->generate('2026-10-01', '2026-10-31');

        $migration = require database_path('migrations/2026_12_25_000001_create_payroll_line_deductions.php');
        $migration->down();
        $migration->up();

        $this->assertSame('paid', $stuck->fresh()->status);
        $this->assertNotNull($stuck->fresh()->paid_at);
        $this->assertSame([[$later->id, '25000.00']], $this->line($open, $amina)->deductions->map(fn ($d) => [$d->employee_record_id, $d->amount])->all());
    }
}
