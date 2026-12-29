<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeRecord;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** The HR Manager's dashboard: who is at work, what needs a decision, and what is coming up. */
class HrOverview
{
    private const AREAS = ['hr', 'payroll', 'attendance', 'leave', 'overtime', 'contracts', 'discipline', 'training', 'welfare', 'employee-medical', 'advances', 'staff-performance'];

    public function build(User $user): array
    {
        $staff = Employee::with(['department', 'role'])->where('status', 'active')->orderBy('first_name')->get();
        $ids = $staff->pluck('id');
        $today = today();

        $present = EmployeeRecord::attended()->whereIn('employee_id', $ids)->whereDate('recorded_on', $today)->distinct()->count('employee_id');
        $marked = EmployeeRecord::where('type', 'attendance')->whereIn('employee_id', $ids)->whereDate('recorded_on', $today)->distinct()->count('employee_id');
        $leave = EmployeeRecord::with('employee')->onLeaveOn($today->toDateString())->whereIn('employee_id', $ids)
            ->orderBy('ends_on')->get()->unique('employee_id')->values();
        $contracts = $this->contracts($staff);
        $ending = $contracts->where('days', '>=', 0);
        $overdue = $contracts->where('days', '<', 0);
        $penalties = EmployeeRecord::where('is_payroll_deduction', true)->where('payroll_deduction_status', 'pending')->count();
        $incomplete = $staff->filter(fn (Employee $person) => ! $person->phone || ! $person->department_id || ! $person->hire_date || ! $person->national_id);
        $seesPay = $user->canAccess('payroll');
        $waiting = $seesPay ? PayrollRun::whereIn('status', ['submitted', 'finance_reviewed', 'ceo_reviewed'])->count() : 0;
        $netPay = $seesPay ? (float) PayrollRun::whereBetween('period_end', [now()->startOfMonth(), now()->endOfMonth()])->sum('net_total') : 0;
        $types = $staff->countBy('employment_type')->sortDesc();
        $records = fn (string $module) => route('hr.records.index', ['module' => $module]);

        return [
            'cards' => array_values(array_filter([
                ['label' => 'Active staff', 'value' => number_format($staff->count()), 'note' => $types->map(fn ($count, $type) => $count.' '.str_replace('_', ' ', $type ?: 'not set'))->take(2)->join(' · ') ?: 'Nobody registered yet', 'tone' => 'info', 'icon' => 'users', 'url' => route('employees.index')],
                ['label' => 'Present today', 'value' => number_format($present), 'note' => $staff->isEmpty() ? 'No staff yet' : ($staff->count() - $marked).' not recorded yet', 'tone' => $present ? 'ok' : 'warn', 'icon' => 'check-circle', 'url' => $records('attendance')],
                ['label' => 'On leave today', 'value' => number_format($leave->count()), 'note' => $leave->isEmpty() ? 'Nobody is away' : 'See who is back when, below', 'tone' => 'info', 'icon' => 'calendar', 'url' => $records('leave')],
                ['label' => 'Contracts ending', 'value' => number_format($ending->count()), 'note' => $overdue->isNotEmpty() ? $overdue->count().' already past the end date' : 'Within the next 30 days', 'tone' => $overdue->isNotEmpty() ? 'danger' : ($ending->isNotEmpty() ? 'warn' : 'ok'), 'icon' => 'file', 'url' => $records('contracts')],
                $seesPay ? ['label' => 'Net payroll this month', 'value' => 'UGX '.$this->short($netPay), 'note' => $netPay ? 'UGX '.number_format($netPay) : 'No payroll for this month yet', 'tone' => 'info', 'icon' => 'cash', 'url' => route('payroll.index')] : null,
                $seesPay ? ['label' => 'Payroll awaiting approval', 'value' => number_format($waiting), 'note' => $waiting ? 'With Finance, the CEO or the Director' : 'Nothing is waiting', 'tone' => $waiting ? 'warn' : 'ok', 'icon' => 'clipboard', 'url' => route('payroll.index')] : null,
                ['label' => 'Penalties to decide', 'value' => number_format($penalties), 'note' => $penalties ? 'Not deducted until approved' : 'None waiting', 'tone' => $penalties ? 'warn' : 'ok', 'icon' => 'alert', 'url' => $records('discipline')],
                ['label' => 'Incomplete staff files', 'value' => number_format($incomplete->count()), 'note' => 'Phone, department, start date or ID missing', 'tone' => $incomplete->isEmpty() ? 'ok' : 'warn', 'icon' => 'badge', 'url' => route('employees.index')],
            ])),
            'contracts' => $contracts,
            'leave' => $leave,
            'incomplete' => $incomplete->map(fn (Employee $person) => ['person' => $person, 'missing' => collect(['phone' => 'phone', 'department_id' => 'department', 'hire_date' => 'start date', 'national_id' => 'national ID'])->filter(fn ($label, $field) => ! $person->$field)->join(', ')])->values(),
            'attendance' => $this->attendance($ids, 14),
            'departments' => $staff->countBy(fn (Employee $person) => $person->department?->name ?? 'No department')->sortDesc(),
            'recent' => $staff->sortByDesc('created_at')->take(6)->values(),
            'payroll' => $seesPay ? PayrollRun::latest('period_end')->first() : null,
            'seesPay' => $seesPay,
            'activity' => AuditLog::with('user')->whereIn('module_key', self::AREAS)->latest('created_at')->latest('id')->limit(6)->get(),
        ];
    }

    /** Active staff whose contract has ended or ends within 30 days, soonest first. */
    private function contracts(Collection $staff): Collection
    {
        $latest = EmployeeRecord::where('type', 'contracts')->whereIn('employee_id', $staff->pluck('id'))->orderBy('recorded_on')->orderBy('id')->get()->keyBy('employee_id');

        return $staff->map(function (Employee $person) use ($latest) {
            // The newest contract on file decides; without one, the expected end date on the staff file.
            $contract = $latest->get($person->id);
            $ends = $contract ? $contract->ends_on : $person->expected_end_date;
            if (! $ends) return null;
            $ends = Carbon::parse($ends)->startOfDay();
            $days = (int) today()->diffInDays($ends, false);

            return $days <= 30 ? ['person' => $person, 'ends' => $ends, 'days' => $days] : null;
        })->filter()->sortBy('days')->values();
    }

    /** @return Collection<int, array{label: string, count: int}> */
    private function attendance(Collection $ids, int $days): Collection
    {
        $from = today()->subDays($days - 1);
        $counts = EmployeeRecord::attended()->whereIn('employee_id', $ids)->whereDate('recorded_on', '>=', $from)
            ->get(['employee_id', 'recorded_on'])->groupBy(fn ($row) => $row->recorded_on->toDateString())
            ->map(fn ($rows) => $rows->unique('employee_id')->count());

        return collect(range(0, $days - 1))->map(fn (int $i) => [
            'label' => $from->copy()->addDays($i)->format('j M'),
            'count' => (int) ($counts[$from->copy()->addDays($i)->toDateString()] ?? 0),
        ]);
    }

    private function short(float $amount): string
    {
        return match (true) {
            $amount >= 1e9 => number_format($amount / 1e9, 1).'B',
            $amount >= 1e6 => number_format($amount / 1e6, 1).'M',
            default => number_format($amount),
        };
    }
}
