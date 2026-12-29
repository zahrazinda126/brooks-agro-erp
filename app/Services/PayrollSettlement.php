<?php

namespace App\Services;

use App\Models\EmployeeRecord;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\StaffSalaryWalletTransaction;
use Illuminate\Support\Collection;

/**
 * Shared payroll money rules: which advances and penalties a payroll line really recovers,
 * how salary leaves a staff balance, and what status a payroll run is in.
 */
class PayrollSettlement
{
    /** Funding moves net pay into this account; every salary withdrawal leaves from it. */
    public const HOLDING_ACCOUNT = 'Staff Salary Holding Account';

    /**
     * Advances or approved penalties dated up to the period end that no payroll has taken yet.
     * Each record carries `remaining`: its amount less what payroll lines have already taken.
     */
    public function outstanding(int $employeeId, string $kind, $periodEnd): Collection
    {
        return EmployeeRecord::where('employee_id', $employeeId)
            ->whereNull('payroll_run_id')
            ->whereDate('recorded_on', '<=', $periodEnd)
            ->when($kind === 'advances',
                fn ($query) => $query->where('type', 'advances'),
                fn ($query) => $query->where('is_payroll_deduction', true)->where('payroll_deduction_status', 'approved'))
            ->withSum('payrollDeductions as taken', 'amount')
            ->orderBy('recorded_on')->orderBy('id')->get()
            ->each(fn (EmployeeRecord $record) => $record->remaining = round((float) $record->amount - (float) $record->taken, 2))
            ->filter(fn (EmployeeRecord $record) => $record->remaining > 0)->values();
    }

    /**
     * Tie the line's advance and penalty deductions to the records they recover, oldest first.
     * Only what the pay can cover is tied, so an unrecovered remainder stays due on a later payroll.
     */
    public function allocate(PayrollLine $line): void
    {
        $line->deductions()->whereNull('settled_at')->delete();

        $cover = max(0, round((float) $line->gross_pay - (float) $line->nssf_employee - (float) $line->paye - (float) $line->sacco
            - (float) $line->performance_adjustment - (float) $line->other_deductions, 2));
        foreach (['advances' => (float) $line->salary_advance, 'penalties' => (float) $line->penalties] as $kind => $deducted) {
            $left = min($deducted, $cover);
            if ($left <= 0) continue;
            $cover = round($cover - $left, 2);
            foreach ($this->outstanding($line->employee_id, $kind, $line->run->period_end) as $record) {
                if ($left <= 0) break;
                $amount = min($left, $record->remaining);
                $line->deductions()->create(['employee_record_id' => $record->id, 'amount' => $amount]);
                $left = round($left - $amount, 2);
            }
        }
    }

    /** The line's deductions have really been taken: close each record that is now fully recovered. */
    public function settle(PayrollLine $line): void
    {
        // Lines approved before deductions were tied to records.
        if (! $line->deductions()->exists()) $this->allocate($line);

        foreach ($line->deductions()->whereNull('settled_at')->with('record')->get() as $deduction) {
            $deduction->update(['settled_at' => now()]);
            $record = $deduction->record;
            $recovered = (float) $record->payrollDeductions()->whereNotNull('settled_at')->sum('amount');
            if (round($recovered, 2) < (float) $record->amount) continue;
            $record->update(['payroll_run_id' => $line->payroll_run_id]
                + ($record->is_payroll_deduction ? ['payroll_deduction_status' => 'processed'] : []));
        }
    }

    /** Employees whose deductions use up all their pay have nothing to fund, so they are finished on approval. */
    public function closeZeroPayLines(PayrollRun $run): void
    {
        foreach ($run->lines()->where('net_pay', '<=', 0)->get() as $line) {
            $this->settle($line);
            $line->update(['payment_status' => 'cleared']);
        }
    }

    /** Take money out of one payroll line's staff balance. Lock the line before calling. */
    public function withdraw(PayrollLine $line, float $amount, array $details): void
    {
        StaffSalaryWalletTransaction::create($details + [
            'employee_id' => $line->employee_id, 'payroll_run_id' => $line->payroll_run_id, 'payroll_line_id' => $line->id,
            'type' => 'withdrawal', 'amount' => $amount, 'company_account' => self::HOLDING_ACCOUNT,
        ]);
        $withdrawn = round((float) $line->wallet_withdrawn + $amount, 2);
        $line->update(['wallet_withdrawn' => $withdrawn,
            'payment_status' => $withdrawn >= (float) $line->wallet_credited ? 'cleared' : 'partly_withdrawn']);
    }

    /** Set an approved run's status from its balances. */
    public function refreshStatus(PayrollRun $run, int $userId): void
    {
        $credited = round((float) $run->lines()->sum('wallet_credited'), 2);
        $withdrawn = round((float) $run->lines()->sum('wallet_withdrawn'), 2);
        $status = match (true) {
            $run->lines()->waitingForFunding()->exists() => $credited > 0 ? 'partly_funded' : 'approved',
            $withdrawn >= $credited => 'paid',
            $withdrawn > 0 => 'partly_paid',
            default => 'funded',
        };
        $paid = $status === 'paid';
        $run->update(['status' => $status, 'paid_at' => $paid ? now() : null, 'paid_by' => $paid ? $userId : null]);
    }
}
