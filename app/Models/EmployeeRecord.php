<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class EmployeeRecord extends Model
{
    protected $fillable = [
        'employee_id', 'type', 'category', 'title', 'provider', 'recorded_on', 'ends_on', 'probation_ends_on',
        'notice_period_days', 'signed_on', 'status', 'amount', 'score',
        'is_payroll_deduction', 'payroll_deduction_status', 'details',
        'created_by', 'approved_by', 'approved_at', 'payroll_run_id',
    ];

    protected function casts(): array
    {
        return [
            'recorded_on' => 'date',
            'ends_on' => 'date',
            'probation_ends_on' => 'date',
            'signed_on' => 'date',
            'amount' => 'decimal:2',
            'score' => 'decimal:2',
            'is_payroll_deduction' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    /** The marks on the daily attendance sheet, kept in `category`. An attendance record with no mark means the person came. */
    public const ATTENDANCE_MARKS = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'off' => 'Day off'];

    /** Attendance of people who came to work. Those marked absent, on leave or off are recorded but did not attend. */
    public function scopeAttended($query)
    {
        return $query->where('type', 'attendance')
            ->where(fn ($mark) => $mark->whereNull('category')->orWhereIn('category', ['present', 'late']));
    }

    /** Leave that covers a day. No end date means the leave was for that one day. */
    public function scopeOnLeaveOn($query, string $day)
    {
        return $query->where('type', 'leave')->where('status', '!=', 'rejected')->whereDate('recorded_on', '<=', $day)
            ->where(fn ($q) => $q->whereDate('ends_on', '>=', $day)->orWhere(fn ($one) => $one->whereNull('ends_on')->whereDate('recorded_on', $day)));
    }

    public function attendanceMark(): string
    {
        return isset(self::ATTENDANCE_MARKS[$this->category]) ? $this->category : 'present';
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payrollDeductions(): HasMany
    {
        return $this->hasMany(PayrollLineDeduction::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
