<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\{BelongsTo,HasMany};
class PayrollLine extends Model { protected $fillable=['payroll_run_id','employee_id','basic_pay','allowances','overtime_pay','gross_pay','nssf_employee','paye','sacco','salary_advance','performance_adjustment','penalties','arrears','other_deductions','total_deductions','net_pay','wallet_credited','wallet_withdrawn','nssf_employer','payment_method','payment_account','payment_status','notes']; protected function casts():array{return ['basic_pay'=>'decimal:2','allowances'=>'decimal:2','overtime_pay'=>'decimal:2','gross_pay'=>'decimal:2','nssf_employee'=>'decimal:2','paye'=>'decimal:2','sacco'=>'decimal:2','salary_advance'=>'decimal:2','performance_adjustment'=>'decimal:2','penalties'=>'decimal:2','arrears'=>'decimal:2','other_deductions'=>'decimal:2','total_deductions'=>'decimal:2','net_pay'=>'decimal:2','wallet_credited'=>'decimal:2','wallet_withdrawn'=>'decimal:2','nssf_employer'=>'decimal:2'];} public function employee():BelongsTo{return $this->belongsTo(Employee::class)->withTrashed();} public function run():BelongsTo{return $this->belongsTo(PayrollRun::class,'payroll_run_id');}
 public function deductions():HasMany{return $this->hasMany(PayrollLineDeduction::class);}
 /** Net pay not yet moved into the staff balance. Employees with no net pay have nothing to fund. */
 public function scopeWaitingForFunding(Builder $query):void{$query->where('wallet_credited',0)->where('net_pay','>',0);}
 public function isWaitingForFunding():bool{return (float)$this->wallet_credited===0.0&&(float)$this->net_pay>0;}
}
