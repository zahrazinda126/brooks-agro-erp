<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of one advance or penalty a payroll line recovers. settled_at is set once it has really been taken. */
class PayrollLineDeduction extends Model
{
    protected $fillable = ['payroll_line_id', 'employee_record_id', 'amount', 'settled_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'settled_at' => 'datetime'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class, 'payroll_line_id');
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(EmployeeRecord::class, 'employee_record_id');
    }
}
